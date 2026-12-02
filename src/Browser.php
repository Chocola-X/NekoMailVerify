<?php

declare(strict_types=1);

namespace TypechoPlugin\NekoMailVerify;

use RuntimeException;
use Widget\Options;

final class Browser
{
    public const KEY = 'nmv_browser';
    private readonly string $origin;
    private readonly string $path;
    private readonly bool $secure;
    private readonly string $index;

    public function __construct(Options $options)
    {
        if (!defined('__TYPECHO_SITE_URL__') && defined('__TYPECHO_DYNAMIC_SITE_URL__') && __TYPECHO_DYNAMIC_SITE_URL__) {
            throw new RuntimeException('A static site URL is required');
        }
        $url = parse_url($options->originalSiteUrl);
        if (!is_array($url) || !isset($url['scheme'], $url['host'])
            || array_intersect_key($url, array_flip(['user', 'pass', 'query', 'fragment']))
            || !in_array($url['scheme'], ['https', 'http'], true)) {
            throw new RuntimeException('Invalid site URL');
        }
        $path = $url['path'] ?? '/';
        if (!preg_match('~^/(?:[A-Za-z0-9_.\~-]+/)*[A-Za-z0-9_.\~-]*$~D', $path)
            || preg_match('~/(?:\.|\.\.)(?:/|$)~', $path)) {
            throw new RuntimeException('Invalid site path');
        }
        $authority = $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
        if (strcasecmp($authority, $_SERVER['HTTP_HOST'] ?? '') !== 0) {
            throw new RuntimeException('Request does not use the canonical host');
        }
        $this->secure = $url['scheme'] === 'https';
        if ($this->secure) {
            if (!in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true)
                && (string) ($_SERVER['SERVER_PORT'] ?? '') !== '443') {
                throw new RuntimeException('HTTPS is required');
            }
        } elseif (!self::isLoopbackFixture() || !in_array($url['host'], ['127.0.0.1', 'localhost', '[::1]'], true)) {
            throw new RuntimeException('HTTPS is required');
        }
        $this->origin = $url['scheme'] . '://' . $authority;
        $this->path = rtrim($path, '/') . '/';
        $this->index = $this->path . (($options->rewrite || (defined('__TYPECHO_REWRITE__') && __TYPECHO_REWRITE__))
            ? '' : 'index.php/');
    }

    public static function isLoopbackFixture(): bool
    {
        return defined('NMV_ISOLATED_HTTP') && NMV_ISOLATED_HTTP === true
            && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    }

    public function url(string $route): string
    {
        return $this->origin . $this->index . ltrim($route, '/');
    }

    public function sameOrigin(?string $origin): bool
    {
        return $origin === null || hash_equals($this->origin, $origin)
            || ($origin === 'null' && ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'same-origin');
    }

    public static function hashCookie(mixed $cookie): ?string
    {
        return self::isToken($cookie) ? hash('sha256', $cookie) : null;
    }

    public static function isToken(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    public static function visitorIp(): ?string
    {
        $address = $_SERVER['REMOTE_ADDR'] ?? null;
        return is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false ? $address : null;
    }

    public static function network(string $address): string
    {
        $ip = @inet_pton($address);
        if ($ip === false) {
            throw new RuntimeException('Unknown client network');
        }
        if (strlen($ip) === 16 && substr($ip, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $ip = substr($ip, 12);
        }
        return strlen($ip) === 4 ? $ip : substr($ip, 0, 8);
    }

    public static function networkLabel(string $network): string
    {
        if (strlen($network) === 4) {
            return inet_ntop(substr($network, 0, 3) . "\0") . '/24';
        }
        return inet_ntop($network . str_repeat("\0", 8)) . '/64';
    }

    public function cookie(string $name, string $token, int $expiry): void
    {
        header('Cache-Control: private, no-store');
        if (!setcookie($name, $token, [
            'expires' => $expiry,
            'path' => $this->path,
            'secure' => $this->secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ])) {
            throw new RuntimeException('Unable to issue browser cookie');
        }
    }
}
