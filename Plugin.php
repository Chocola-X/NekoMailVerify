<?php

declare(strict_types=1);

namespace TypechoPlugin\NekoMailVerify;

use InvalidArgumentException;
use Throwable;
use Typecho\Common;
use Typecho\Cookie;
use Typecho\Plugin as Hooks;
use Typecho\Plugin\Exception as PluginException;
use Typecho\Plugin\PluginInterface;
use Typecho\Request;
use Typecho\Widget\Exception;
use Typecho\Widget\Helper\Form;
use Typecho\Widget\Helper\Form\Element\Hidden;
use Typecho\Widget\Helper\Form\Element\Select;
use Typecho\Widget\Helper\Form\Element\Text;
use Typecho\Widget\Helper\Layout;
use Utils\Helper;
use Widget\Feedback;
use Widget\Options;
use Widget\Plugins\Edit;
use Widget\User;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 评论浏览器邮箱验证
 *
 * @package NekoMailVerify
 * @author GTX690战术核显卡导弹
 * @link https://www.nekopara.uk
 * @version 0.9.6-preview
 * @dependence 1.3.0
 */
final class Plugin implements PluginInterface
{
    public const NAME = 'NekoMailVerify';
    public const PANEL = 'NekoMailVerify/panel.php';
    public const ADMIN_ROUTE = 'neko-mail-verify-admin';
    public const ADMIN_PATH = '/neko-mail-verify-admin';

    private const CALLBACK = self::class . '::beforeComment';

    public static function activate()
    {
        require_once __DIR__ . '/src/Storage.php';
        try {
            Storage::open()->migrate();
        } catch (Throwable) {
            throw new PluginException(_t('无法初始化 NekoMailVerify 数据表。请检查 PDO SQLite 或 MariaDB 的 pdo_mysql 扩展、InnoDB 和建表权限。'));
        }

        // NekoEcho adds its filter during archive initialization at the default weight.
        Feedback::pluginHandle()->comment_100 = self::CALLBACK;
        Hooks::factory('index.php')->begin = self::class . '::renewOnVisit';
        Helper::addRoute(self::ADMIN_ROUTE, self::ADMIN_PATH, Action::class, 'action');
        Helper::addRoute('neko-mail-verify-confirm', '/neko-mail-verify-confirm', Confirm::class, 'action');
        Helper::addPanel(1, self::PANEL, '评论邮箱准入', '评论邮箱准入', 'administrator');
        return _t('请配置 SMTP 和 HTTPS 后再开放评论。');
    }

    public static function deactivate()
    {
        require_once __DIR__ . '/src/Storage.php';
        try {
            Storage::open()->saveOptions(Options::alloc()->plugin(self::NAME)->toArray());
        } catch (Throwable) {
            throw new PluginException(_t('无法备份 NekoMailVerify 设置，停用前请检查数据库。'));
        }
        Helper::removeRoute(self::ADMIN_ROUTE);
        Helper::removeRoute('neko-mail-verify-confirm');
        Helper::removePanel(1, self::PANEL);
    }

    public static function config(Form $form)
    {
        require_once __DIR__ . '/src/Settings.php';
        $heading = static function (string $title) use ($form): void {
            $form->addItem((new Layout('h3'))->html($title));
        };
        $heading('邮箱确认页');
        $background = new Text('confirmationBackgroundUrl', null, '', '背景图 URL',
            '填写同站图片 URL 或以 / 开头的站内路径。留空使用默认渐变。');
        $background->input->setAttribute('maxlength', '2048');
        $background->addRule(static function ($value): bool {
            try {
                Settings::confirmationBackground($value ?? '', Options::alloc()->originalSiteUrl);
                return true;
            } catch (InvalidArgumentException) {
                return false;
            }
        }, '请输入同站图片 URL 或以 / 开头的站内路径。');
        $form->addInput($background);
        $heading('SMTP');
        foreach (Settings::STRINGS as $key => [$default, $label]) {
            $form->addInput(new Text($key, null, $default, $label));
        }
        $form->addInput(new Select('smtpSecurity', ['tls' => 'STARTTLS', 'ssl' => '隐式 TLS'], 'tls', 'SMTP 加密'));
        $numbers = Settings::numbers();
        foreach (['smtpPort', 'smtpTimeout'] as $key) {
            [$default, $min, $max, $label] = $numbers[$key];
            $form->addInput(new Text($key, null, (string) $default, $label, "{$min}–{$max}"));
            unset($numbers[$key]);
        }
        $sections = ['emailCount' => '发送额度', 'tokenHours' => '确认与续期', 'logCount_send' => '日志保留'];
        foreach ($numbers as $key => [$default, $min, $max, $label]) {
            if (isset($sections[$key])) {
                $heading($sections[$key]);
            }
            $form->addInput(new Text($key, null, (string) $default, $label, "{$min}–{$max}"));
        }
        $domains = Common::url('extending.php?' . http_build_query(['panel' => self::PANEL, 'tab' => 'domains']), Options::alloc()->adminUrl);
        $form->addItem((new Layout('p'))->html('<a href="' . htmlspecialchars($domains, ENT_QUOTES, 'UTF-8') . '">管理域名策略</a>'));
        // Typecho populates an input for each stored plugin option.
        foreach (Settings::DOMAIN_KEYS as $key) {
            $form->addInput(new Hidden($key, null, $key === 'useBuiltInDomains' ? '1' : ''));
        }
    }

    public static function configCheck(array $settings): void
    {
        if (!Request::getInstance()->isPost()) {
            throw new PluginException(_t('保存设置需要 POST 请求。'));
        }
        require_once __DIR__ . '/src/EmailPolicy.php';
        require_once __DIR__ . '/src/Settings.php';
        try {
            new Settings(array_diff_key($settings, array_flip(Settings::DOMAIN_KEYS)));
        } catch (InvalidArgumentException) {
            throw new PluginException(_t('请检查域名、SMTP 参数和额度设置范围。'));
        }
    }

    public static function personalConfig(Form $form)
    {
    }

    public static function configHandle(array $settings, bool $isInit): void
    {
        require_once __DIR__ . '/src/Storage.php';
        require_once __DIR__ . '/src/Settings.php';
        if ($isInit) {
            $settings = Storage::open()->savedOptions() + $settings;
        } else {
            $current = Options::alloc()->plugin(self::NAME)->toArray();
            $keys = array_flip(Settings::DOMAIN_KEYS);
            $settings = array_intersect_key($current, $keys) + array_diff_key($settings, $keys);
            $settings['confirmationBackgroundUrl'] = Settings::confirmationBackground(
                $settings['confirmationBackgroundUrl'] ?? '',
                Options::alloc()->originalSiteUrl
            );
        }
        Edit::configPlugin(self::NAME, $settings);
    }

    public static function beforeComment(array $comment): array
    {
        require_once __DIR__ . '/src/EmailPolicy.php';
        require_once __DIR__ . '/src/Storage.php';
        require_once __DIR__ . '/src/Browser.php';
        require_once __DIR__ . '/src/Settings.php';

        $options = Options::alloc();
        $nekoEcho = $options->theme === 'NekoEcho';
        try {
            $user = User::alloc();
            $accountId = $user->hasLogin() ? (int) $user->uid : 0;
            self::checkFlow($comment, $nekoEcho, $accountId);
            $email = EmailPolicy::normalize($comment['mail'] ?? null);
        } catch (InvalidArgumentException) {
            self::deny($nekoEcho, '请通过原评论表单提交，并填写有效的邮箱地址。');
        } catch (Throwable) {
            self::deny($nekoEcho, '暂时无法核查评论权限，请稍后重试。');
        }

        try {
            $admin = $accountId !== 0 && $user->pass('administrator', true) && $comment['mail'] === $user->mail;
            $cookie = Cookie::get(Browser::KEY);
            $browserHash = Browser::hashCookie($cookie);
            $store = Storage::open();
            $state = $store->lookup($email, $browserHash, time());
            if ((int) ($state['banned'] ?? 0) === 1) {
                self::deny($nekoEcho, '当前邮箱没有评论权限。');
            }
            $settings = Settings::current();
            if (!$settings->allows($email)) {
                self::deny($nekoEcho, '请使用能够长期联系到您的邮箱，不支持当前邮箱域名。');
            }
            if (!$admin && empty($state['grant_id'])) {
                self::requestVerification($email, $cookie, $store, $settings, new Browser($options));
            } elseif (!empty($state['grant_id']) && $browserHash !== null) {
                self::renewAfterComment($cookie, $browserHash, $store, $settings, $options);
            }
        } catch (Exception $error) {
            throw $error;
        } catch (Throwable) {
            self::deny($nekoEcho, '暂时无法核查评论权限，请稍后重试。');
        }

        return $comment;
    }

    public static function renewOnVisit(): void
    {
        $cookie = Cookie::get('nmv_browser');
        if (!is_string($cookie) || strlen($cookie) !== 64 || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
            || isset($_GET['_neko_comment_guard'])
            || str_ends_with(rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/'), '/neko-mail-verify-confirm')) {
            return;
        }
        require_once __DIR__ . '/src/Browser.php';
        $hash = Browser::hashCookie($cookie);
        if ($hash === null) {
            return;
        }
        try {
            $options = Options::alloc();
            $raw = $options->plugin(self::NAME)->toArray();
            $days = max(1, min(365, (int) ($raw['renewDays'] ?? 7)));
            $now = time();
            require_once __DIR__ . '/src/Renewal.php';
            if (!Renewal::due($hash, $now, $days * 86400, false)) {
                return;
            }
            require_once __DIR__ . '/src/EmailPolicy.php';
            require_once __DIR__ . '/src/Settings.php';
            require_once __DIR__ . '/src/Storage.php';
            Renewal::run(new Browser($options), $cookie, $hash, Storage::open(), new Settings($raw), $now);
        } catch (Throwable) {
            // A public page visit can continue without refreshing a credential.
        }
    }

    private static function renewAfterComment(string $cookie, string $hash, Storage $store, Settings $settings, Options $options): void
    {
        try {
            require_once __DIR__ . '/src/Renewal.php';
            $now = time();
            if (Renewal::due($hash, $now, $settings->values['renewDays'] * 86400, true)) {
                Renewal::run(new Browser($options), $cookie, $hash, $store, $settings, $now);
            }
        } catch (Throwable) {
            // The admission decision was already made using the current grant.
        }
    }

    private static function checkFlow(array $comment, bool $nekoEcho, int $accountId): void
    {
        $hooks = Hooks::export()['handles']['Widget_Feedback:comment'] ?? [];
        if (!Request::getInstance()->isPost() || !$nekoEcho || end($hooks) !== self::CALLBACK
            || !in_array('neko_filter_comment_submission', $hooks, true)
            || (int) ($comment['authorId'] ?? 0) !== $accountId
            || ($accountId === 0 && (!empty($comment['authorId']) || !neko_comment_guard_enabled()))
            || !is_string($comment['text'] ?? null) || trim($comment['text']) === '') {
            throw new InvalidArgumentException('Unsupported or invalid comment flow');
        }
    }

    private static function requestVerification(string $email, ?string $cookie, Storage $store, Settings $settings, Browser $browser): void
    {
        $network = Browser::network($_SERVER['REMOTE_ADDR'] ?? '');
        $attempt = $store->reserve($email, $cookie, bin2hex($network), $settings);
        $state = $attempt['state'];
        $isNew = $state === 'new';
        if ($state === 'authorized') {
            return;
        }
        if ($isNew) {
            try {
                $browser->cookie(Cookie::getPrefix() . Browser::KEY, $attempt['cookie'], $attempt['expiry']);
                require_once __DIR__ . '/src/Mailer.php';
                $url = $browser->url(Confirm::PATH) . '#' . $attempt['token'];
                $password = $store->secret();
                $state = Mailer::send($settings, $password, $email, $url);
            } catch (Throwable) {
                $state = 'failed';
            }
            $store->delivery($attempt['id'], $state);
            self::record($store, $settings, 'send', $state, $email . ' · ' . Browser::networkLabel($network));
            if ($state === 'failed' || $state === 'unknown') {
                self::record($store, $settings, 'smtp', $state, $email);
            }
            try {
                $store->cleanup($settings);
            } catch (Throwable) {
                // Retain the actual outcome even when maintenance cannot run.
            }
        } elseif ($state === 'limited') {
            self::record($store, $settings, 'blocked', 'limited', '');
        }

        self::deny(true, match ($state) {
            'sent' => $isNew
                ? '验证邮件已发送，请在 ' . $settings->values['tokenHours'] . ' 小时内确认，然后回到此页面再次发送评论。'
                : '验证邮件已发送过啦，请检查收件箱和垃圾邮件，完成验证后再次发送评论喵～',
            'limited' => '当前验证申请次数已达上限，请稍后再试。',
            'banned' => '当前邮箱没有评论权限。',
            'failed' => '验证邮件发送失败，暂时无法完成认证，请稍后再试。',
            default => '验证邮件正在处理或发送结果暂未确认，请检查邮箱，稍后再试。',
        });
    }

    public static function record(Storage $store, Settings $settings, string $category, string $state, string $subject): void
    {
        try {
            $store->log($category, $state, $subject, $settings);
        } catch (Throwable) {
            // Operational logs must not change the outcome of security state.
        }
    }

    private static function deny(bool $nekoEcho, string $message): never
    {
        throw new Exception(($nekoEcho ? 'NekoEcho:' : '') . $message, 403);
    }
}
