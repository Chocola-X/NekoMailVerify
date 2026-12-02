<?php

declare(strict_types=1);

namespace TypechoPlugin\NekoMailVerify;

use Throwable;
use Typecho\Cookie;
use Typecho\Widget;
use Widget\ActionInterface;
use Widget\Options;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

final class Confirm extends Widget implements ActionInterface
{
    public const PATH = '/neko-mail-verify-confirm';

    public function action()
    {
        header('Cache-Control: private, no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if ($method === 'HEAD') {
            return;
        }
        if ($method !== 'GET' && $method !== 'POST') {
            header('Allow: GET, HEAD, POST');
            $this->response->setStatus(405);
            return;
        }

        require_once __DIR__ . '/src/Browser.php';
        require_once __DIR__ . '/src/Settings.php';
        $mode = 'error';
        $csrf = '';
        try {
            $browser = new Browser(Options::alloc());
            $nonce = Cookie::get('nmv_confirm');
            if ($method === 'GET') {
                if (!Browser::isToken($nonce)) {
                    $nonce = bin2hex(random_bytes(32));
                }
                $browser->cookie(Cookie::getPrefix() . 'nmv_confirm', $nonce, time() + 1800);
                $csrf = self::csrf($nonce);
                $mode = 'form';
            } elseif (Browser::isToken($nonce)
                && $browser->sameOrigin($_SERVER['HTTP_ORIGIN'] ?? null)
                && Browser::isToken($_POST['token'] ?? null)
                && is_string($_POST['_nmv'] ?? null)
                && hash_equals(self::csrf($nonce), $_POST['_nmv'])) {
                require_once __DIR__ . '/src/EmailPolicy.php';
                require_once __DIR__ . '/src/Storage.php';
                $settings = Settings::current();
                // Parse policy before acquiring the SQLite write reservation.
                $settings->builtInDomains();
                $store = Storage::open();
                $email = $store->confirm(hash('sha256', $_POST['token']), $settings);
                if ($email !== null) {
                    $mode = 'success';
                    Plugin::record($store, $settings, 'confirmed', 'verified', $email);
                } else {
                    Plugin::record($store, $settings, 'blocked', 'confirm_rejected', '');
                }
            }
        } catch (Throwable) {
            $mode = 'unavailable';
        }

        $background = '';
        try {
            $options = Options::alloc();
            $raw = $options->plugin(Plugin::NAME)->toArray();
            $background = Settings::confirmationBackground($raw['confirmationBackgroundUrl'] ?? '', $options->originalSiteUrl);
        } catch (Throwable) {
            // A missing or invalid image setting should not affect confirmation.
        }
        $scriptNonce = base64_encode(random_bytes(24));
        $imagePolicy = $background === '' ? '' : "img-src 'self' data:; ";
        header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$scriptNonce'; style-src 'unsafe-inline'; "
            . $imagePolicy . "form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
        if ($mode === 'error' || $mode === 'unavailable') {
            $this->response->setStatus($mode === 'error' ? 400 : 503);
        }
        require __DIR__ . '/templates/confirm.php';
    }

    private static function csrf(string $nonce): string
    {
        return hash_hmac('sha256', 'NekoMailVerify confirmation page', $nonce);
    }
}
