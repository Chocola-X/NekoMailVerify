<?php

declare(strict_types=1);

namespace TypechoPlugin\NekoMailVerify;

use PDO;
use RuntimeException;
use Throwable;
use Typecho\Db;

final class Storage
{
    private string $prefix;

    public function __construct(private readonly PDO $pdo, string $prefix)
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $prefix)) {
            throw new RuntimeException('Invalid Typecho table prefix');
        }
        $this->prefix = $prefix . 'nmv_';
    }

    public static function open(): self
    {
        $db = Db::get();
        if ($db->getAdapterName() !== 'Pdo_SQLite') {
            throw new RuntimeException('NekoMailVerify requires Typecho PDO SQLite');
        }
        $file = $db->getConfig(Db::WRITE)->file;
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
        $this->write(function (): void {
            $this->sql('CREATE TABLE IF NOT EXISTS {meta} (name TEXT PRIMARY KEY, value INTEGER NOT NULL)');
            $version = (int) $this->sql("SELECT value FROM {meta} WHERE name = 'schema'")->fetchColumn();
            if ($version === 2) {
                return;
            }
            if ($version !== 0 && $version !== 1) {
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
            $this->sql('CREATE TABLE {send_events} (
                id INTEGER PRIMARY KEY, email TEXT COLLATE BINARY NOT NULL,
                network TEXT COLLATE BINARY NOT NULL, created_at INTEGER NOT NULL,
                email_reset INTEGER NOT NULL DEFAULT 0, network_reset INTEGER NOT NULL DEFAULT 0
            )');
            $this->sql('CREATE INDEX {send_time} ON {send_events} (created_at)');
            $this->sql('CREATE INDEX {send_email_time} ON {send_events} (email, created_at)');
            $this->sql('CREATE INDEX {send_network_time} ON {send_events} (network, created_at)');
            $this->sql("REPLACE INTO {meta} (name, value) VALUES ('schema', 2)");
        });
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
                $existing = $this->sql("SELECT state, created_at FROM {challenges}
                    WHERE email_id = ? AND browser_hash = ? AND expires_at > ?
                    AND state IN ('reserved','sending','sent','unknown') ORDER BY id DESC LIMIT 1",
                    [$row['id'], $hash, $now])->fetch();
                if ($existing) {
                    $state = $existing['state'];
                    if ($state === 'sending' && $existing['created_at'] < $now - 30) {
                        $state = 'unknown';
                    }
                    return ['state' => $state];
                }
            }

            $siteCutoff = $now - $options['siteHours'] * 3600;
            $emailCutoff = $now - $options['emailHours'] * 3600;
            $ipCutoff = $now - $options['ipHours'] * 3600;
            if ($this->sql('SELECT count(*) FROM {send_events} WHERE created_at > ?', [$siteCutoff])->fetchColumn() >= $options['siteCount']
                || $this->sql('SELECT count(*) FROM {send_events} WHERE email = ? AND created_at > ? AND email_reset = 0',
                    [$email, $emailCutoff])->fetchColumn() >= $options['emailCount']
                || $this->sql('SELECT count(*) FROM {send_events} WHERE network = ? AND created_at > ? AND network_reset = 0',
                    [$network, $ipCutoff])->fetchColumn() >= $options['ipCount']) {
                return ['state' => 'limited'];
            }
            $deadline = $now + $options['tokenHours'] * 3600;
            if ($expiry === false) {
                $browser = bin2hex(random_bytes(32));
                $hash = Browser::hashCookie($browser);
                $expiry = $deadline + 60;
                $this->sql('INSERT INTO {browsers} VALUES (?, ?, ?)', [$hash, $now, $expiry]);
            } elseif ($expiry < $deadline + 60) {
                $expiry = $deadline + 60;
                $this->sql('UPDATE {browsers} SET expires_at = ? WHERE hash = ?', [$expiry, $hash]);
            }
            if (!$row) {
                $this->sql('INSERT INTO {emails} (email) VALUES (?)', [$email]);
                $row = ['id' => (int) $this->pdo->lastInsertId()];
            }
            $token = bin2hex(random_bytes(32));
            $this->sql("INSERT INTO {challenges} (token_hash,email_id,browser_hash,state,created_at,expires_at)
                VALUES (?,?,?,'sending',?,?)", [hash('sha256', $token), $row['id'], $hash, $now, $deadline]);
            $id = (int) $this->pdo->lastInsertId();
            $this->sql('INSERT INTO {send_events} (email,network,created_at) VALUES (?,?,?)', [$email, $network, $now]);
            return ['state' => 'new', 'token' => $token, 'id' => $id, 'cookie' => $browser, 'expiry' => (int) $expiry];
        });
    }

    public function delivery(int $id, string $state): void
    {
        $this->sql("UPDATE {challenges} SET state = ? WHERE id = ? AND state = 'sending'", [$state, $id]);
    }

    public function confirm(string $tokenHash, Settings $settings): bool
    {
        return $this->write(function () use ($tokenHash, $settings): bool {
            $now = time();
            $row = $this->sql("SELECT c.id,c.email_id,c.browser_hash,e.email FROM {challenges} c
                JOIN {emails} e ON e.id = c.email_id JOIN {browsers} b ON b.hash = c.browser_hash
                WHERE c.token_hash = ? AND c.expires_at > ? AND b.expires_at > ? AND e.banned = 0
                AND c.state IN ('sending','sent','unknown')", [$tokenHash, $now, $now])->fetch();
            if (!$row || !$settings->allows($row['email'])) {
                return false;
            }
            $expires = $now + $settings->values['grantDays'] * 86400;
            $this->sql("UPDATE {challenges} SET state = 'confirmed' WHERE id = ?", [$row['id']]);
            $this->sql("UPDATE {challenges} SET state = 'cancelled' WHERE email_id = ? AND browser_hash = ?
                AND state IN ('reserved','sending','sent','unknown')", [$row['email_id'], $row['browser_hash']]);
            $this->sql('UPDATE {emails} SET first_verified_at = coalesce(first_verified_at, ?), last_verified_at = ?
                WHERE id = ?', [$now, $now, $row['email_id']]);
            $this->sql('UPDATE {browsers} SET expires_at = max(expires_at, ?) WHERE hash = ?', [$expires, $row['browser_hash']]);
            $this->sql('INSERT INTO {browser_grants} (email_id,browser_hash,granted_at,renewed_at,expires_at,revoked_at)
                VALUES (?,?,?,?,?,NULL) ON CONFLICT(email_id,browser_hash) DO UPDATE SET
                granted_at=excluded.granted_at, renewed_at=excluded.renewed_at, expires_at=excluded.expires_at, revoked_at=NULL',
                [$row['email_id'], $row['browser_hash'], $now, $now, $expires]);
            return true;
        });
    }

    public function renew(string $hash, int $now, Settings $settings, int $interval): ?int
    {
        return $this->write(function () use ($hash, $now, $settings, $interval): ?int {
            $rows = $this->sql('SELECT g.id,g.renewed_at,g.expires_at,e.email FROM {browser_grants} g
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
                $maxExpiry = max($maxExpiry ?? 0, $expiry);
            }
            if ($changed) {
                $this->sql('UPDATE {browsers} SET expires_at=max(expires_at,?) WHERE hash=?', [$maxExpiry, $hash]);
            }

            return $maxExpiry;
        });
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
        $query = preg_replace('/\{([a-z_]+)\}/', '"' . $this->prefix . '$1"', $sql);
        $statement = $this->pdo->prepare($query);
        $statement->execute($params);
        return $statement;
    }

    private function write(callable $operation): mixed
    {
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
