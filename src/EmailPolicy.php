<?php

declare(strict_types=1);

namespace TypechoPlugin\NekoMailVerify;

use InvalidArgumentException;

final class EmailPolicy
{
    public static function normalize(mixed $email): string
    {
        if (!is_string($email) || strlen($email) > 512) {
            throw new InvalidArgumentException('Invalid email');
        }
        $email = trim($email, " \t");
        $split = strrpos($email, '@');
        if ($split === false) {
            throw new InvalidArgumentException('Invalid email');
        }
        $normalized = substr($email, 0, $split) . '@' . self::domain(substr($email, $split + 1));
        if (strlen($normalized) > 150 || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Invalid email');
        }
        return $normalized;
    }

    public static function domain(string $domain): string
    {
        if (preg_match('/[^\x00-\x7f]/', $domain)) {
            $domain = function_exists('idn_to_ascii')
                ? idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES, INTL_IDNA_VARIANT_UTS46)
                : false;
        }
        if ($domain === false || !str_contains($domain, '.')
            || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/[a-z0-9]$/iD', $domain)) {
            throw new InvalidArgumentException('Invalid email domain');
        }
        return strtolower($domain);
    }

    public static function index(string $domains): array
    {
        if (strlen($domains) > 65536) {
            throw new InvalidArgumentException('Domain configuration is too large');
        }
        return self::parseIndex($domains);
    }

    private const DATA_PREFIX = "<?php exit; __halt_compiler();\n";
    public const SOURCE = 'https://raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/main/disposable_email_blocklist.conf';

    public static function builtIn(): array
    {
        static $index;
        return $index ??= self::parseIndex(self::snapshot()['contents']);
    }

    public static function snapshot(): array
    {
        $updated = self::readSnapshot(__DIR__ . '/../data/disposable-updated.php');
        if ($updated !== null) {
            return $updated;
        }
        $bundled = self::readSnapshot(__DIR__ . '/../data/disposable-bundled.php');
        if ($bundled === null) {
            throw new \RuntimeException('Disposable domain snapshot unavailable');
        }
        return $bundled;
    }

    private static function readSnapshot(string $file): ?array
    {
        $contents = @file_get_contents($file, length: 600001);
        if ($contents === false || !str_starts_with($contents, self::DATA_PREFIX) || strlen($contents) > 600000) {
            return null;
        }
        $document = json_decode(substr($contents, strlen(self::DATA_PREFIX)), true);
        if (!is_array($document) || !is_string($document['contents'] ?? null)
            || !is_string($document['sha256'] ?? null)
            || !hash_equals($document['sha256'], hash('sha256', $document['contents']))) {
            return null;
        }
        return $document;
    }

    public static function update(): void
    {
        $directory = __DIR__ . '/../data';
        $lock = fopen($directory . '/disposable-update.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Domain update lock unavailable');
        }
        $temporary = null;
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException('Domain update is already running');
            }
            $contents = '';
            $download = curl_init(self::SOURCE);
            curl_setopt_array($download, [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS_STR => 'HTTPS',
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $bytes) use (&$contents): int {
                    if (strlen($bytes) + strlen($contents) > 524288) {
                        return 0;
                    }
                    $contents .= $bytes;
                    return strlen($bytes);
                },
            ]);
            if (!curl_exec($download) || curl_getinfo($download, CURLINFO_RESPONSE_CODE) !== 200) {
                throw new \RuntimeException('Domain update download failed');
            }
            $count = count(self::parseIndex($contents));
            if ($count < 1000 || $count > 30000) {
                throw new \RuntimeException('Invalid domain snapshot size');
            }
            $temporary = tempnam($directory, '.domains-');
            if ($temporary === false) {
                throw new \RuntimeException('Could not stage domain update');
            }
            $payload = self::DATA_PREFIX . json_encode([
                'contents' => $contents, 'sha256' => hash('sha256', $contents), 'updatedAt' => time(),
                'source' => self::SOURCE, 'count' => $count,
            ], JSON_THROW_ON_ERROR);
            if (file_put_contents($temporary, $payload) !== strlen($payload)
                || !rename($temporary, $directory . '/disposable-updated.php')) {
                throw new \RuntimeException('Could not replace domain snapshot');
            }
        } finally {
            if (is_string($temporary) && is_file($temporary)) {
                unlink($temporary);
            }
            fclose($lock);
        }
    }

    private static function parseIndex(string $domains): array
    {
        $index = [];
        foreach (preg_split('/[\s,]+/', trim($domains), -1, PREG_SPLIT_NO_EMPTY) as $domain) {
            $index[self::domain($domain)] = true;
        }
        return $index;
    }

    public static function allows(string $email, array $blocked, array $allowed, array $builtIn): bool
    {
        $domain = substr($email, strrpos($email, '@') + 1);
        return !self::matches($domain, $blocked)
            && (self::matches($domain, $allowed) || !self::matches($domain, $builtIn));
    }

    private static function matches(string $domain, array $index): bool
    {
        while (true) {
            if (isset($index[$domain])) {
                return true;
            }
            $dot = strpos($domain, '.');
            if ($dot === false) {
                return false;
            }
            $domain = substr($domain, $dot + 1);
        }
    }
}
