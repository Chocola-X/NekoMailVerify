<?php

declare(strict_types=1);

namespace TypechoPlugin\NekoMailVerify;

use PDO;
use RuntimeException;
use Throwable;
use Typecho\Db;
use Typecho\Db\Adapter\Pdo\Mysql;

final class Storage
{
    public const PENDING_GRACE = 7 * 86400;
    private const SMTP_LEASE = 30;

    private string $prefix;
    private bool $mysql;

    public function __construct(private readonly PDO $pdo, string $prefix)
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $prefix)) {
            throw new RuntimeException('Invalid Typecho table prefix');
        }
        $this->prefix = $prefix . 'nmv_';
        $this->mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if ($this->mysql && stripos($pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 'MariaDB') === false) {
            throw new RuntimeException('Unsupported MySQL server; NekoMailVerify requires MariaDB');
        }
        if ($this->mysql && strlen($this->prefix . 'grant_browser_fk') > 64) {
            throw new RuntimeException('Typecho table prefix is too long for MariaDB');
        }
    }

    public static function open(): self
    {
        $db = Db::get();
        $adapter = $db->getAdapterName();
        $config = $db->getConfig(Db::WRITE);
        if (in_array($adapter, ['Pdo_Mysql', 'Mysqli'], true) && Mysql::isAvailable()) {
            // Use the write database even on sites with replicas. Keep plugin transactions
            // on a separate connection from Typecho's request and other plugins.
            $config = clone $config;
            $config->charset = 'utf8mb4';
            $pdo = (new Mysql())->connect($config);
            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            return new self($pdo, $db->getPrefix());
        }
        if ($adapter !== 'Pdo_SQLite') {
            throw new RuntimeException('NekoMailVerify requires Typecho PDO SQLite or MariaDB with pdo_mysql');
        }
        $file = $config->file;
        if (!is_string($file) || !is_file($file)) {
            throw new RuntimeException('SQLite database file is unavailable');
        }

        $pdo = new PDO('sqlite:' . $file, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 2,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        return new self($pdo, $db->getPrefix());
    }

    public function migrate(): void
    {
        if ($this->mysql) {
            $this->schemaLock(fn () => $this->migrateMariaDb());
            return;
        }
        $this->write(function (): void {
            $this->sql('CREATE TABLE IF NOT EXISTS {meta} (name TEXT PRIMARY KEY, value INTEGER NOT NULL)');
            $version = (int) $this->sql("SELECT value FROM {meta} WHERE name = 'schema'")->fetchColumn();
            if ($version === 5) {
                return;
            }
            if (!in_array($version, [0, 1, 2, 3, 4], true)) {
                throw new RuntimeException('Unsupported schema version');
            }

            if ($version === 0) {
                $this->sql('CREATE TABLE {emails} (
                    id INTEGER PRIMARY KEY,
                    email TEXT COLLATE BINARY NOT NULL UNIQUE,
                    banned INTEGER NOT NULL DEFAULT 0 CHECK (banned IN (0, 1)),
                    first_verified_at INTEGER,
                    last_verified_at INTEGER,
                    note TEXT NOT NULL DEFAULT \'\'
                )');
                $this->sql('CREATE TABLE {browsers} (
                    hash TEXT COLLATE BINARY PRIMARY KEY NOT NULL,
                    created_at INTEGER NOT NULL,
                    expires_at INTEGER NOT NULL
                )');
                $this->sql('CREATE TABLE {browser_grants} (
                    id INTEGER PRIMARY KEY,
                    email_id INTEGER NOT NULL REFERENCES {emails} (id),
                    browser_hash TEXT COLLATE BINARY NOT NULL REFERENCES {browsers} (hash),
                    granted_at INTEGER NOT NULL,
                    renewed_at INTEGER NOT NULL,
                    expires_at INTEGER NOT NULL,
                    revoked_at INTEGER,
                    UNIQUE (email_id, browser_hash)
                )');
                $this->sql('CREATE INDEX {grants_browser_expiry} ON {browser_grants} (browser_hash, expires_at)');
                $this->sql('CREATE TABLE {challenges} (
                    id INTEGER PRIMARY KEY,
                    token_hash TEXT COLLATE BINARY NOT NULL UNIQUE,
                    email_id INTEGER NOT NULL REFERENCES {emails} (id),
                    browser_hash TEXT COLLATE BINARY NOT NULL REFERENCES {browsers} (hash),
                    state TEXT NOT NULL CHECK (state IN (
                        \'reserved\', \'sending\', \'sent\', \'failed\', \'unknown\', \'confirmed\', \'expired\', \'cancelled\'
                    )),
                    created_at INTEGER NOT NULL,
                    expires_at INTEGER NOT NULL
                )');
                $this->sql('CREATE INDEX {challenges_email_browser} ON {challenges} (email_id, browser_hash, expires_at)');
            }
            if ($version < 2) {
                $this->sql('CREATE TABLE {send_events} (
                    id INTEGER PRIMARY KEY, email TEXT COLLATE BINARY NOT NULL,
                    network TEXT COLLATE BINARY NOT NULL, created_at INTEGER NOT NULL,
                    email_reset INTEGER NOT NULL DEFAULT 0, network_reset INTEGER NOT NULL DEFAULT 0
                )');
                $this->sql('CREATE INDEX {send_time} ON {send_events} (created_at)');
                $this->sql('CREATE INDEX {send_email_time} ON {send_events} (email, created_at)');
                $this->sql('CREATE INDEX {send_network_time} ON {send_events} (network, created_at)');
            }
            if ($version < 3) {
                $this->sql('CREATE TABLE {secrets} (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
                $this->sql('CREATE TABLE {logs} (
                    id INTEGER PRIMARY KEY, category TEXT NOT NULL, event TEXT NOT NULL,
                    created_at INTEGER NOT NULL, subject TEXT NOT NULL
                )');
                $this->sql('CREATE INDEX {logs_category_time} ON {logs} (category, created_at, id)');
                $this->sql('CREATE INDEX {challenges_expiry} ON {challenges} (expires_at)');
                $this->sql('CREATE INDEX {grants_expiry} ON {browser_grants} (expires_at)');
                $this->sql('CREATE INDEX {browsers_expiry} ON {browsers} (expires_at)');
                $this->sql('CREATE INDEX {challenges_browser} ON {challenges} (browser_hash, expires_at)');
            }
            if ($version < 4) {
                $this->sql('ALTER TABLE {emails} ADD COLUMN registered INTEGER NOT NULL DEFAULT 0');
            }
            $this->sql('ALTER TABLE {challenges} ADD COLUMN smtp_until INTEGER NOT NULL DEFAULT 0');
            $this->sql('CREATE INDEX {challenges_smtp} ON {challenges} (smtp_until)');
            $this->sql("REPLACE INTO {meta} (name, value) VALUES ('schema', 5)");
        });
    }

    public function uninstall(): void
    {
        $drop = function (): void {
            foreach (['challenges', 'browser_grants', 'browsers', 'emails', 'send_events', 'logs', 'secrets', 'meta'] as $table) {
                $this->sql("DROP TABLE IF EXISTS {{$table}}");
            }
        };
        if ($this->mysql) {
            $this->schemaLock($drop);
        } else {
            $this->write($drop);
        }
    }

    private function migrateMariaDb(): void
    {
        $this->createMariaDbTable('meta', 'name VARCHAR(32) PRIMARY KEY, value BIGINT NOT NULL');
        $version = $this->sql("SELECT value FROM {meta} WHERE name='schema'")->fetchColumn();
        if ((int) $version === 5) {
            return;
        }
        if ((int) $version === 4) {
            $this->addMariaSmtpLease();
            return;
        }
        if ($version !== false) {
            throw new RuntimeException('Unsupported schema version');
        }

        // MariaDB DDL commits implicitly. Each step can be replayed until the version is set.
        $this->createMariaDbTable('emails', "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(254) NOT NULL UNIQUE, banned TINYINT NOT NULL DEFAULT 0 CHECK (banned IN (0,1)),
            first_verified_at BIGINT, last_verified_at BIGINT, note VARCHAR(500) NOT NULL DEFAULT '',
            registered TINYINT NOT NULL DEFAULT 0");
        $this->createMariaDbTable('browsers', 'hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            created_at BIGINT NOT NULL, expires_at BIGINT NOT NULL, INDEX (expires_at)');
        $this->createMariaDbTable('browser_grants', 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            email_id BIGINT UNSIGNED NOT NULL, browser_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            granted_at BIGINT NOT NULL, renewed_at BIGINT NOT NULL, expires_at BIGINT NOT NULL, revoked_at BIGINT,
            UNIQUE (email_id,browser_hash), INDEX (browser_hash,expires_at), INDEX (expires_at),
            CONSTRAINT {grant_email_fk} FOREIGN KEY (email_id) REFERENCES {emails} (id),
            CONSTRAINT {grant_browser_fk} FOREIGN KEY (browser_hash) REFERENCES {browsers} (hash)');
        $this->createMariaDbTable('challenges', "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
            email_id BIGINT UNSIGNED NOT NULL, browser_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            state VARCHAR(12) NOT NULL CHECK (state IN ('reserved','sending','sent','failed','unknown','confirmed','expired','cancelled')),
            created_at BIGINT NOT NULL, expires_at BIGINT NOT NULL,
            INDEX (email_id,browser_hash,expires_at), INDEX (browser_hash,expires_at), INDEX (expires_at),
            CONSTRAINT {chal_email_fk} FOREIGN KEY (email_id) REFERENCES {emails} (id),
            CONSTRAINT {chal_browser_fk} FOREIGN KEY (browser_hash) REFERENCES {browsers} (hash)");
        $this->createMariaDbTable('send_events', 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(254) NOT NULL, network VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            created_at BIGINT NOT NULL, email_reset TINYINT NOT NULL DEFAULT 0, network_reset TINYINT NOT NULL DEFAULT 0,
            INDEX (created_at), INDEX (email,created_at), INDEX (network,created_at)');
        $this->createMariaDbTable('secrets', 'name VARCHAR(32) PRIMARY KEY, value MEDIUMTEXT NOT NULL');
        $this->createMariaDbTable('logs', 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            category VARCHAR(16) NOT NULL, event VARCHAR(32) NOT NULL, created_at BIGINT NOT NULL, subject TEXT NOT NULL,
            INDEX (category,created_at,id)');

        $this->sql("REPLACE INTO {meta} (name,value) VALUES ('writer',0), ('schema',4)");
        $this->addMariaSmtpLease();
    }

    private function addMariaSmtpLease(): void
    {
        $this->sql('ALTER TABLE {challenges} ADD COLUMN IF NOT EXISTS smtp_until BIGINT NOT NULL DEFAULT 0');
        $this->sql('CREATE INDEX IF NOT EXISTS smtp_until ON {challenges} (smtp_until)');
        $this->sql("UPDATE {meta} SET value=5 WHERE name='schema'");
    }

    private function createMariaDbTable(string $table, string $columns): void
    {
        $this->sql("CREATE TABLE IF NOT EXISTS {{$table}} ($columns) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
        $engine = $this->sql('SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$this->prefix . $table])->fetchColumn();
        if ($engine !== 'InnoDB') {
            throw new RuntimeException('NekoMailVerify tables require InnoDB');
        }
    }

    private function schemaLock(callable $operation): void
    {
        $name = $this->sql("SELECT SHA2(CONCAT(DATABASE(), ':', ?), 256)", [$this->prefix])->fetchColumn();
        if ((int) $this->sql('SELECT GET_LOCK(?, 5)', [$name])->fetchColumn() !== 1) {
            throw new RuntimeException('Cannot acquire NekoMailVerify schema lock');
        }
        try {
            $operation();
        } finally {
            $this->sql('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    public function lookup(string $email, ?string $browserHash, int $now): ?array
    {
        $state = $this->sql('SELECT e.banned, CASE WHEN b.hash IS NOT NULL THEN g.id END AS grant_id
            FROM {emails} AS e
            LEFT JOIN {browser_grants} AS g
                ON g.email_id = e.id AND g.browser_hash = ? AND g.expires_at > ? AND g.revoked_at IS NULL
            LEFT JOIN {browsers} AS b ON b.hash = g.browser_hash AND b.expires_at > ?
            WHERE e.email = ?',
            [$browserHash, $now, $now, $email]
        )->fetch();

        return $state === false ? null : $state;
    }

    public function setBan(string $email, bool $banned, int $now): void
    {
        $this->write(function () use ($email, $banned, $now): void {
            $id = $this->sql('SELECT id FROM {emails} WHERE email = ?', [$email])->fetchColumn();
            if ($id === false) {
                if ($banned) {
                    $this->sql('INSERT INTO {emails} (email, banned) VALUES (?, 1)', [$email]);
                }
                return;
            }
            if ($banned) {
                $this->revokeBindings((int) $id, $now);
            }
            $this->sql('UPDATE {emails} SET banned = ? WHERE id = ?', [(int) $banned, $id]);
        });
    }

    public function revoke(string $email, ?int $grantId, int $now): void
    {
        $this->write(function () use ($email, $grantId, $now): void {
            $id = $this->sql('SELECT id FROM {emails} WHERE email = ?', [$email])->fetchColumn();
            if ($id === false) {
                return;
            }
            if ($grantId === null) {
                $this->revokeBindings((int) $id, $now);
                return;
            }
            $browserHash = $this->sql('SELECT browser_hash FROM {browser_grants} WHERE id = ? AND email_id = ?',
                [$grantId, $id])->fetchColumn();
            if ($browserHash !== false) {
                $this->revokeBindings((int) $id, $now, $browserHash);
            }
        });
    }

    public function reserve(string $email, ?string $browser, string $network, Settings $settings): array
    {
        return $this->write(function () use ($email, $browser, $network, $settings): array {
            $now = time();
            $options = $settings->values;
            $row = $this->sql('SELECT id, banned FROM {emails} WHERE email = ?', [$email])->fetch();
            if (!empty($row['banned'])) {
                return ['state' => 'banned'];
            }
            $hash = Browser::hashCookie($browser);
            $expiry = $this->sql('SELECT expires_at FROM {browsers} WHERE hash = ? AND expires_at > ?', [$hash, $now])->fetchColumn();
            if ($row && $expiry !== false) {
                if (!empty($this->lookup($email, $hash, $now)['grant_id'])) {
                    return ['state' => 'authorized'];
                }
                $existing = $this->sql("SELECT state, created_at, expires_at FROM {challenges}
                    WHERE email_id = ? AND browser_hash = ? AND expires_at > ?
                    AND state IN ('reserved','sending','sent','unknown') ORDER BY id DESC LIMIT 1",
                    [$row['id'], $hash, $now])->fetch();
                if ($existing) {
                    $state = $existing['state'];
                    if ($state === 'sending' && $existing['created_at'] <= $now - self::SMTP_LEASE) {
                        $state = 'unknown';
                    }
                    $pending = ['state' => $state, 'deadline' => (int) $existing['expires_at']];
                    $grace = $pending['deadline'] + self::PENDING_GRACE;
                    if ($expiry < $grace) {
                        $this->extendBrowser($hash, $grace);
                        $pending += ['cookie' => $browser, 'expiry' => $grace];
                    }
                    return $pending;
                }
            }

            $limits = $this->rateLimits($email, $network, $settings, $now);
            if ($limits) {
                return ['state' => 'limited', 'limits' => $limits];
            }
            $slot = $this->sql('SELECT smtp_until FROM {challenges} WHERE smtp_until > ?
                ORDER BY smtp_until DESC LIMIT 1 OFFSET ' . ($options['smtpParallel'] - 1), [$now])->fetchColumn();
            if ($slot !== false) {
                return ['state' => 'busy'];
            }

            $deadline = $now + $options['tokenHours'] * 3600;
            $grace = $deadline + self::PENDING_GRACE;
            if ($expiry === false) {
                $browser = bin2hex(random_bytes(32));
                $hash = Browser::hashCookie($browser);
                $expiry = $grace;
                $this->sql('INSERT INTO {browsers} VALUES (?, ?, ?)', [$hash, $now, $expiry]);
            } elseif ($expiry < $grace) {
                $expiry = $grace;
                $this->extendBrowser($hash, $expiry);
            }
            if (!$row) {
                $this->sql('INSERT INTO {emails} (email) VALUES (?)', [$email]);
                $row = ['id' => (int) $this->pdo->lastInsertId()];
            }
            $token = bin2hex(random_bytes(32));
            $this->sql("INSERT INTO {challenges} (token_hash,email_id,browser_hash,state,created_at,expires_at,smtp_until)
                VALUES (?,?,?,'sending',?,?,?)", [hash('sha256', $token), $row['id'], $hash, $now, $deadline, $now + self::SMTP_LEASE]);
            $id = (int) $this->pdo->lastInsertId();
            $this->sql('INSERT INTO {send_events} (email,network,created_at) VALUES (?,?,?)', [$email, $network, $now]);
            return ['state' => 'new', 'token' => $token, 'id' => $id, 'cookie' => $browser, 'expiry' => (int) $expiry];
        });
    }

    public function delivery(int $id, string $state): void
    {
        $this->sql("UPDATE {challenges} SET state = CASE WHEN state='sending' THEN ? ELSE state END,
            smtp_until=0 WHERE id=?", [$state, $id]);
    }

    public function rateLimits(string $email, string $network, Settings $settings, int $now): array
    {
        $limits = [];
        foreach ([
            'email' => ['email = ? AND email_reset=0', [$email]],
            'ip' => ['network = ? AND network_reset=0', [$network]],
            'site' => ['1=1', []],
        ] as $key => [$filter, $params]) {
            $window = $settings->values[$key . 'Hours'] * 3600;
            $offset = $settings->values[$key . 'Count'] - 1;
            $edge = $this->sql("SELECT created_at FROM {send_events} WHERE $filter AND created_at > ?
                ORDER BY created_at DESC LIMIT 1 OFFSET $offset", [...$params, $now - $window])->fetchColumn();
            if ($edge !== false) {
                $limits[$key] = (int) $edge + $window;
            }
        }
        return $limits;
    }

    public function confirm(string $tokenHash, Settings $settings): ?string
    {
        return $this->write(function () use ($tokenHash, $settings): ?string {
            $now = time();
            $row = $this->sql("SELECT c.id,c.email_id,c.browser_hash,e.email FROM {challenges} c
                JOIN {emails} e ON e.id = c.email_id JOIN {browsers} b ON b.hash = c.browser_hash
                WHERE c.token_hash = ? AND c.expires_at > ? AND b.expires_at > ? AND e.banned = 0
                AND c.state IN ('sending','sent','unknown')", [$tokenHash, $now, $now])->fetch();
            if (!$row || !$settings->allows($row['email'])) {
                return null;
            }
            $expires = $now + $settings->values['grantDays'] * 86400;
            $this->sql("UPDATE {challenges} SET state = 'confirmed' WHERE id = ?", [$row['id']]);
            $this->sql("UPDATE {challenges} SET state = 'cancelled' WHERE email_id = ? AND browser_hash = ?
                AND state IN ('reserved','sending','sent','unknown')", [$row['email_id'], $row['browser_hash']]);
            $this->sql('UPDATE {emails} SET first_verified_at = coalesce(first_verified_at, ?), last_verified_at = ?
                WHERE id = ?', [$now, $now, $row['email_id']]);
            $this->extendBrowser($row['browser_hash'], $expires);
            $upsert = $this->mysql
                ? 'ON DUPLICATE KEY UPDATE granted_at=VALUES(granted_at), renewed_at=VALUES(renewed_at),
                    expires_at=VALUES(expires_at), revoked_at=NULL'
                : 'ON CONFLICT(email_id,browser_hash) DO UPDATE SET granted_at=excluded.granted_at,
                    renewed_at=excluded.renewed_at, expires_at=excluded.expires_at, revoked_at=NULL';
            $this->sql('INSERT INTO {browser_grants} (email_id,browser_hash,granted_at,renewed_at,expires_at,revoked_at)
                VALUES (?,?,?,?,?,NULL) ' . $upsert,
                [$row['email_id'], $row['browser_hash'], $now, $now, $expires]);
            return $row['email'];
        });
    }

    public function renew(string $hash, int $now, Settings $settings, int $interval): ?int
    {
        return $this->write(function () use ($hash, $now, $settings, $interval): ?int {
            $rows = $this->sql('SELECT g.id,g.renewed_at,g.expires_at,b.expires_at AS cookie_expiry,e.email FROM {browser_grants} g
                JOIN {browsers} b ON b.hash=g.browser_hash
                JOIN {emails} e ON e.id=g.email_id
                WHERE g.browser_hash=? AND g.revoked_at IS NULL AND g.expires_at>? AND b.expires_at>? AND e.banned=0',
                [$hash, $now, $now]);
            $target = $now + $settings->values['grantDays'] * 86400;
            $maxExpiry = null;
            $changed = false;
            while ($row = $rows->fetch()) {
                if (!$settings->allows($row['email'])) {
                    continue;
                }
                $expiry = (int) $row['expires_at'];
                if ((int) $row['renewed_at'] <= $now - $interval && $expiry < $target) {
                    $this->sql('UPDATE {browser_grants} SET renewed_at=?, expires_at=? WHERE id=?',
                        [$now, $target, $row['id']]);
                    $expiry = $target;
                    $changed = true;
                }
                $maxExpiry = max($maxExpiry ?? 0, $expiry, (int) $row['cookie_expiry']);
            }
            if ($changed) {
                $this->extendBrowser($hash, $maxExpiry);
            }

            return $maxExpiry;
        });
    }

    private function extendBrowser(string $hash, int $expires): void
    {
        $this->sql('UPDATE {browsers} SET expires_at=? WHERE hash=? AND expires_at<?', [$expires, $hash, $expires]);
    }

    public function secret(): string
    {
        if (defined('NMV_SMTP_PASSWORD')) {
            return (string) NMV_SMTP_PASSWORD;
        }
        return (string) $this->sql("SELECT value FROM {secrets} WHERE name='smtp'")->fetchColumn();
    }

    public function setSecret(string $secret): void
    {
        $this->sql("REPLACE INTO {secrets} (name,value) VALUES ('smtp',?)", [$secret]);
    }

    public function saveOptions(array $settings): void
    {
        $this->sql("REPLACE INTO {secrets} (name,value) VALUES ('settings',?)",
            [json_encode($settings, JSON_THROW_ON_ERROR)]);
    }

    public function savedOptions(): array
    {
        $settings = $this->sql("SELECT value FROM {secrets} WHERE name='settings'")->fetchColumn();
        return $settings === false ? [] : json_decode($settings, true, flags: JSON_THROW_ON_ERROR);
    }

    public function log(string $category, string $event, string $subject, Settings $settings): void
    {
        if ($category === 'blocked' && (int) $this->sql("SELECT value FROM {meta} WHERE name='sample_blocked'")->fetchColumn() > time() - 60) {
            return;
        }
        $this->write(function () use ($category, $event, $subject, $settings): void {
            $now = time();
            if ($category === 'blocked' && !$this->stamp('sample_blocked', $now, 60)) {
                return;
            }
            $this->appendLog($category, $event, $subject, $settings, $now);
        });
    }

    private function appendLog(string $category, string $event, string $subject, Settings $settings, int $now): void
    {
        $limit = $settings->values['logCount_' . $category];
        $cutoff = $now - 86400 * $settings->values['logDays_' . $category];
        $this->pruneLog($category, $cutoff, $limit - 1);
        if ($this->sql('SELECT count(*) FROM {logs} WHERE category=?', [$category])->fetchColumn() < $limit) {
            $this->sql('INSERT INTO {logs} (category,event,created_at,subject) VALUES (?,?,?,?)',
                [$category, $event, $now, $subject]);
        }
    }

    private function pruneLog(string $category, int $cutoff, int $keep): void
    {
        $this->deleteBatch('logs', 'id', 'SELECT id FROM {logs}
            WHERE category=? AND created_at<=? ORDER BY created_at,id LIMIT 200', [$category, $cutoff]);
        $this->deleteBatch('logs', 'id', 'SELECT id FROM {logs}
            WHERE category=? ORDER BY created_at DESC,id DESC LIMIT 200 OFFSET ' . max(0, $keep), [$category]);
    }

    public function cleanup(Settings $settings, bool $manual = false): void
    {
        $now = time();
        if (!$manual && (int) $this->sql("SELECT value FROM {meta} WHERE name='cleanup'")->fetchColumn() > $now - 3600) {
            return;
        }
        $this->write(function () use ($settings, $manual, $now): void {
            if (!$this->stamp('cleanup', $now, 3600) && !$manual) {
                return;
            }
            foreach (Settings::LOGS as $key => $_) {
                $this->pruneLog($key, $now - 86400 * $settings->values['logDays_' . $key], $settings->values['logCount_' . $key]);
            }
            $this->deleteBatch('send_events', 'id', 'SELECT id FROM {send_events}
                WHERE created_at <= ? ORDER BY created_at LIMIT 500', [$now - 720 * 3600]);
            $this->deleteBatch('challenges', 'id', 'SELECT id FROM {challenges}
                WHERE expires_at <= ? ORDER BY expires_at LIMIT 300', [$now - 86400]);
            $this->deleteBatch('browser_grants', 'id', 'SELECT id FROM {browser_grants}
                WHERE expires_at <= ? ORDER BY expires_at LIMIT 300', [$now]);
            $this->deleteBatch('browsers', 'hash', 'SELECT b.hash FROM {browsers} b WHERE b.expires_at <= ?
                AND NOT EXISTS(SELECT 1 FROM {browser_grants} g WHERE g.browser_hash=b.hash)
                AND NOT EXISTS(SELECT 1 FROM {challenges} c WHERE c.browser_hash=b.hash)
                ORDER BY b.expires_at LIMIT 300', [$now]);
            $this->deleteBatch('emails', 'id', "SELECT e.id FROM {emails} e
                WHERE e.banned=0 AND e.first_verified_at IS NULL AND e.registered=0 AND e.note=''
                AND NOT EXISTS(SELECT 1 FROM {browser_grants} g WHERE g.email_id=e.id)
                AND NOT EXISTS(SELECT 1 FROM {challenges} c WHERE c.email_id=e.id) LIMIT 300");
        });
    }

    private function deleteBatch(string $table, string $key, string $batch, array $params = []): void
    {
        if ($this->mysql) {
            // LIMIT cannot appear directly in a MariaDB IN subquery.
            $batch = "SELECT $key FROM ($batch) AS batch";
        }
        $this->sql("DELETE FROM {{$table}} WHERE $key IN ($batch)", $params);
    }

    public function testSlot(): bool
    {
        return $this->write(fn (): bool => $this->stamp('test_mail', time(), 3600));
    }

    private function stamp(string $name, int $now, int $interval): bool
    {
        if ($this->mysql) {
            // The caller already holds the writer lock across the read and write.
            $previous = $this->sql('SELECT value FROM {meta} WHERE name=?', [$name])->fetchColumn();
            if ($previous !== false && $previous > $now - $interval) {
                return false;
            }
            $this->sql('REPLACE INTO {meta} (name,value) VALUES (?,?)', [$name, $now]);
            return true;
        }
        return $this->sql('INSERT INTO {meta} (name,value) VALUES (?,?) ON CONFLICT(name)
            DO UPDATE SET value=excluded.value WHERE value <= ?', [$name, $now, $now - $interval])->rowCount() === 1;
    }

    public function resetRate(string $emailOrNetwork, bool $network, string $subject, Settings $settings): void
    {
        $this->write(function () use ($emailOrNetwork, $network, $subject, $settings): void {
            $field = $network ? 'network' : 'email';
            $now = time();
            $this->sql("UPDATE {send_events} SET {$field}_reset=1 WHERE $field=? AND created_at>?",
                [$emailOrNetwork, $now - 720 * 3600]);
            $this->appendLog('admin', 'reset_' . $field, $subject, $settings, $now);
        });
    }

    public function note(string $email, string $text): void
    {
        $this->write(function () use ($email, $text): void {
            $upsert = $this->mysql
                ? 'ON DUPLICATE KEY UPDATE note=VALUES(note),registered=1'
                : 'ON CONFLICT(email) DO UPDATE SET note=excluded.note,registered=1';
            $this->sql('INSERT INTO {emails} (email,note,registered) VALUES (?,?,1) ' . $upsert, [$email, $text]);
        });
    }

    public function overview(Settings $settings): array
    {
        $now = time();
        $active = $this->sql('SELECT count(*) FROM {browser_grants} g JOIN {browsers} b ON b.hash=g.browser_hash
            JOIN {emails} e ON e.id=g.email_id WHERE g.expires_at>? AND b.expires_at>? AND g.revoked_at IS NULL AND e.banned=0',
            [$now, $now])->fetchColumn();
        $values = [
            '曾验证邮箱' => $this->sql('SELECT count(*) FROM {emails} WHERE first_verified_at IS NOT NULL')->fetchColumn(),
            '授权记录（已排除撤销、过期与邮箱封禁，未检查域名）' => $active,
            '封禁邮箱' => $this->sql('SELECT count(*) FROM {emails} WHERE banned=1')->fetchColumn(),
            '待确认挑战' => $this->sql("SELECT count(*) FROM {challenges} WHERE expires_at>?
                AND state IN ('reserved','sending','sent','unknown')", [$now])->fetchColumn(),
            '24 小时发送预留' => $this->sql('SELECT count(*) FROM {send_events} WHERE created_at>?', [$now - 86400])->fetchColumn(),
        ];
        $used = (int) $this->sql('SELECT count(*) FROM {send_events} WHERE created_at>?',
            [$now - $settings->values['siteHours'] * 3600])->fetchColumn();
        $values['全站额度已用 / 剩余'] = $used . ' / ' . max(0, $settings->values['siteCount'] - $used);
        foreach ($this->sql("SELECT event,count(*) AS total FROM {logs} WHERE category='send' AND created_at>?
            GROUP BY event", [$now - 86400]) as $row) {
            $values['24 小时 SMTP 日志 · ' . $row['event']] = $row['total'];
        }
        $values['24 小时拦截样本'] = $this->sql("SELECT count(*) FROM {logs} WHERE category='blocked' AND created_at>?",
            [$now - 86400])->fetchColumn();
        return $values;
    }

    public function listRows(string $kind, string $search, string $filter, int $page): array
    {
        $offset = max(0, min(1000, $page - 1)) * 30;
        $search = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
        if ($kind === 'logs') {
            return $this->sql("SELECT category,event,created_at,subject FROM {logs}
                WHERE (?='' OR category=?) AND subject LIKE ? ESCAPE '!'
                ORDER BY id DESC LIMIT 31 OFFSET $offset", [$filter, $filter, $search])->fetchAll();
        }
        if ($kind === 'grants') {
            return $this->sql('SELECT g.id,g.granted_at,g.renewed_at,g.expires_at,g.revoked_at FROM {browser_grants} g
                JOIN {emails} e ON e.id=g.email_id WHERE e.email=?
                ORDER BY g.id DESC LIMIT 31 OFFSET ' . $offset, [$filter])->fetchAll();
        }
        return $this->sql("SELECT e.email,e.note,e.first_verified_at,e.last_verified_at,e.banned,
            (SELECT count(*) FROM {browser_grants} g WHERE g.email_id=e.id AND g.revoked_at IS NULL AND g.expires_at>?) AS grants
            FROM {emails} e WHERE LOWER(e.email) LIKE LOWER(?) ESCAPE '!' AND (
                ?='' OR (?='banned' AND e.banned=1) OR (?='verified' AND e.banned=0 AND e.first_verified_at IS NOT NULL)
                OR (?='unknown' AND e.banned=0 AND e.first_verified_at IS NULL))
            ORDER BY e.id DESC LIMIT 31 OFFSET $offset", [time(), $search, $filter, $filter, $filter, $filter])->fetchAll();
    }

    private function revokeBindings(int $emailId, int $now, ?string $browserHash = null): void
    {
        $where = 'email_id = ?';
        $params = [$emailId];
        if ($browserHash !== null) {
            $where .= ' AND browser_hash = ?';
            $params[] = $browserHash;
        }
        $this->sql("UPDATE {browser_grants} SET revoked_at = ? WHERE $where AND revoked_at IS NULL", [$now, ...$params]);
        $this->sql("UPDATE {challenges} SET state = 'cancelled' WHERE $where
            AND state IN ('reserved', 'sending', 'sent', 'unknown')", $params);
    }

    private function sql(string $sql, array $params = []): \PDOStatement
    {
        $quote = $this->mysql ? '`' : '"';
        $query = preg_replace('/\{([a-z_]+)\}/', $quote . $this->prefix . '$1' . $quote, $sql);
        $statement = $this->pdo->prepare($query);
        $statement->execute($params);
        return $statement;
    }

    private function write(callable $operation): mixed
    {
        if ($this->mysql) {
            $this->pdo->beginTransaction();
            try {
                // Acquire the stable row before any consistent read of business state.
                if ($this->sql("SELECT value FROM {meta} WHERE name='writer' FOR UPDATE WAIT 2")->fetchColumn() === false) {
                    throw new RuntimeException('NekoMailVerify writer lock is unavailable');
                }
                $result = $operation();
                $this->pdo->commit();
                return $result;
            } catch (Throwable $error) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $error;
            }
        }
        // SQLite takes the write reservation before any state read.
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $operation();
            $this->pdo->exec('COMMIT');
            return $result;
        } catch (Throwable $error) {
            $this->pdo->exec('ROLLBACK');
            throw $error;
        }
    }
}
