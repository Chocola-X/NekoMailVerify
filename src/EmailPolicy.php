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

    public static function builtIn(): array
    {
        static $index;
        if ($index !== null) {
            return $index;
        }
        $contents = @file_get_contents(__DIR__ . '/../data/disposable_email_blocklist.conf', length: 524289);
        if ($contents === false || strlen($contents) > 524288) {
            throw new \RuntimeException('Disposable domain snapshot unavailable');
        }
        $parsed = self::parseIndex($contents);
        if ($parsed === []) {
            throw new \RuntimeException('Disposable domain snapshot is empty');
        }
        return $index = $parsed;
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
