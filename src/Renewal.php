<?php

declare(strict_types=1);

namespace TypechoPlugin\NekoMailVerify;

use Typecho\Cookie;
use Widget\Options;

final class Renewal
{
    private const KEY = 'nmv_renew';

    public static function due(string $hash, int $now, int $interval, bool $requireLong): bool
    {
        $value = Cookie::get(self::KEY);
        if (!is_string($value) || !preg_match('/^([0-9]{1,12})\.([01])\.([a-f0-9]{64})$/D', $value, $parts)) {
            return true;
        }
        [, $stamp, $long, $signature] = $parts;
        $maxAge = $long === '1' ? $interval : 60;
        if ((int) $stamp > $now || (int) $stamp <= $now - $maxAge || ($requireLong && $long !== '1')) {
            return true;
        }

        return !hash_equals(self::sign($hash, $stamp, $long, $interval), $signature);
    }

    public static function run(Browser $browser, string $cookie, string $hash, Storage $store, Settings $settings, int $now): void
    {
        // Parse the index before reserving the SQLite writer, including on renewal.
        $settings->builtInDomains();
        $interval = $settings->values['renewDays'] * 86400;
        $expiry = $store->renew($hash, $now, $settings, $interval);
        $long = $expiry === null ? '0' : '1';
        if ($expiry !== null) {
            $browser->cookie(Cookie::getPrefix() . Browser::KEY, $cookie, $expiry);
        }
        $browser->cookie(Cookie::getPrefix() . self::KEY, "$now.$long." . self::sign($hash, (string) $now, $long, $interval),
            $now + ($expiry === null ? 60 : $interval));
    }

    private static function sign(string $hash, string $stamp, string $long, int $interval): string
    {
        return hash_hmac('sha256', "NekoMailVerify renewal:$hash:$stamp:$long:$interval", (string) Options::alloc()->secret);
    }
}
