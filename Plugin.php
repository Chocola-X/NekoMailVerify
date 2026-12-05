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
 * 为 Typecho 评论启用邮箱验证。访客首次使用某个浏览器和邮箱留言时，需先通过邮件确认，再回到原浏览器重新提交评论。
 * 管理员可以封禁邮箱、撤销浏览器授权、维护域名规则，以及查看和管理验证日志。
 *
 * @package NekoMailVerify
 * @author GTX690战术核显卡导弹
 * @link https://www.nekopara.uk
 * @version 0.9.20-preview
 * @dependence 1.3.0
 */
final class Plugin implements PluginInterface
{
    public const NAME = 'NekoMailVerify';
    public const PROJECT_URL = 'https://github.com/Chocola-X/NekoMailVerify';
    public const PANEL = 'NekoMailVerify/panel.php';
    public const ADMIN_ROUTE = 'neko-mail-verify-admin';
    public const ADMIN_PATH = '/neko-mail-verify-admin';

    private const CALLBACK = self::class . '::beforeComment';
    private const NEKO_UNAVAILABLE = '唔，巧克力暂时没法确认你能不能留言。请过一会儿再试哦。';
    private const NEKO_BANNED = '唔，这个邮箱现在不能在这里留言。';
    private const NEKO_MAIL_FAILED = '呜，验证邮件没发出去。这次还是算一次发送。';

    public static function activate()
    {
        require_once __DIR__ . '/src/Storage.php';
        try {
            Storage::open()->install();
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
            '填写 HTTP 或 HTTPS 图片 URL，也可以填写以 / 开头的站内路径。留空使用默认渐变。');
        $background->addRule(static function ($value): bool {
            try {
                Settings::confirmationBackground($value ?? '');
                return true;
            } catch (InvalidArgumentException) {
                return false;
            }
        }, '请输入有效的 HTTP 或 HTTPS 图片 URL，或以 / 开头的站内路径。');
        $form->addInput($background);
        $heading('SMTP');
        foreach (Settings::STRINGS as $key => [$default, $label, $description]) {
            $form->addInput(new Text($key, null, $default, $label, $description));
        }
        $form->addInput(new Select('smtpSecurity', ['tls' => 'STARTTLS', 'ssl' => '隐式 TLS'], 'tls', 'SMTP 加密', '按服务商要求选择。STARTTLS 在连接后升级加密，隐式 TLS 从连接开始即加密。'));
        $numbers = Settings::numbers();
        foreach (['smtpPort', 'smtpTimeout', 'smtpParallel'] as $key) {
            [$default, , , $label, $description] = $numbers[$key];
            $form->addInput(new Text($key, null, (string) $default, $label, $description));
            unset($numbers[$key]);
        }
        $sections = ['emailCount' => '发送额度', 'tokenHours' => '确认与续期', 'pageSize' => '管理列表', 'logCount_send' => '日志保留'];
        foreach ($numbers as $key => [$default, , , $label, $description]) {
            if (isset($sections[$key])) {
                $heading($sections[$key]);
            }
            $form->addInput(new Text($key, null, (string) $default, $label, $description));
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
            throw new PluginException(_t('请检查设置值是否符合输入说明。'));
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
            $settings['confirmationBackgroundUrl'] = Settings::confirmationBackground($settings['confirmationBackgroundUrl'] ?? '');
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
        } catch (Exception $error) {
            throw $error;
        } catch (InvalidArgumentException) {
            self::deny($nekoEcho, '邮箱地址好像没填对呢。检查一下，再发一次吧！', '请返回评论页，填写有效的邮箱地址后重新提交。');
        } catch (Throwable) {
            self::deny($nekoEcho, self::NEKO_UNAVAILABLE, '暂时无法检查评论权限。请稍后重试。');
        }

        try {
            $admin = $accountId !== 0 && $user->pass('administrator', true) && $comment['mail'] === $user->mail;
            $cookie = Cookie::get(Browser::KEY);
            $browserHash = Browser::hashCookie($cookie);
            $store = Storage::open();
            $state = $store->lookup($email, $browserHash, time());
            $settings = Settings::current();
            if ((int) ($state['banned'] ?? 0) === 1) {
                if (!$admin) {
                    self::record($store, $settings, 'blocked', 'banned', $email);
                }
                self::deny($nekoEcho, self::NEKO_BANNED, '此邮箱无法发表评论。');
            }
            if (!$settings->allows($email)) {
                if (!$admin) {
                    self::record($store, $settings, 'blocked', 'domain', $email);
                }
                self::deny($nekoEcho, '这个邮箱的域名在这里用不了哦。换个能长期收信的邮箱，再发一次吧！', '不支持此邮箱域名。请使用其他邮箱。');
            }
            if (!$admin && empty($state['grant_id'])) {
                self::requestVerification($email, $cookie, $store, $settings, new Browser($options), $nekoEcho);
            } elseif (!empty($state['grant_id']) && $browserHash !== null) {
                self::renewAfterComment($cookie, $browserHash, $store, $settings, $options);
            }
        } catch (Exception $error) {
            throw $error;
        } catch (Throwable) {
            self::deny($nekoEcho, self::NEKO_UNAVAILABLE, '暂时无法检查评论权限。请稍后重试。');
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
            $days = filter_var($raw['renewDays'] ?? 7, FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, 86400)]]);
            if ($days === false) {
                return;
            }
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
        if (!Request::getInstance()->isPost() || end($hooks) !== self::CALLBACK
            || (int) ($comment['authorId'] ?? 0) !== $accountId
            || !is_string($comment['text'] ?? null) || trim($comment['text']) === '') {
            throw new InvalidArgumentException('Unsupported or invalid comment flow');
        }
        if ($nekoEcho) {
            if (!in_array('neko_filter_comment_submission', $hooks, true)
                || ($accountId === 0 && !neko_comment_guard_enabled())) {
                throw new InvalidArgumentException('NekoEcho CommentGuard is unavailable');
            }
        } elseif (!Options::alloc()->commentsAntiSpam) {
            throw new Exception('评论验证暂不可用。请联系站点管理员。', 403);
        }
    }

    private static function requestVerification(string $email, ?string $cookie, Storage $store, Settings $settings, Browser $browser, bool $nekoEcho): void
    {
        $networkKey = bin2hex(Browser::network(Browser::visitorIp() ?? ''));
        $attempt = $store->reserve($email, $cookie, $networkKey, $settings);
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
            self::record($store, $settings, 'send', $state, $email);
            if ($state === 'failed' || $state === 'unknown') {
                self::record($store, $settings, 'smtp', $state, $email);
            }
            try {
                $store->cleanup($settings);
            } catch (Throwable) {
                // Retain the actual outcome even when maintenance cannot run.
            }
        }
        if (in_array($state, ['limited', 'busy', 'banned'], true)) {
            self::record($store, $settings, 'blocked', $state, $email);
        }

        $limits = $attempt['limits'] ?? [];
        if ($state === 'failed') {
            try {
                $limits = $store->rateLimits($email, $networkKey, $settings, time());
            } catch (Throwable) {
                // The mail result still applies if current quota cannot be read.
                self::deny($nekoEcho, self::NEKO_MAIL_FAILED . '过一会儿再回来发评论吧。',
                    '验证邮件发送失败。本次已计入发送额度，请稍后重试。');
            }
        }
        if (!$nekoEcho) {
            throw new Exception(match ($state) {
                'sent' => $isNew
                    ? '验证邮件已发送。请在 ' . $settings->values['tokenHours']
                        . ' 小时内完成确认，再用当前浏览器返回原评论页重新提交。'
                    : '验证邮件已发送过。请检查收件箱和垃圾邮件，确认后返回原评论页重新提交。',
                'limited' => self::limitMessage($limits, false),
                'banned' => '此邮箱无法发表评论。',
                'busy' => '邮件服务繁忙。请稍后重试，本次未占用发送额度。',
                'failed' => '验证邮件发送失败，本次已计入发送额度。'
                    . ($limits ? self::limitMessage($limits, false) : '请返回评论页重新提交。'),
                'unknown' => '暂无法确认邮件是否发出。请检查收件箱和垃圾邮件，若收到请用原链接确认。链接有效期间不会重发。',
                'reserved', 'sending' => '验证邮件正在发送。请稍候并检查收件箱。',
                default => '暂时无法检查评论权限。请稍后重试。',
            }, 403);
        }
        throw new Exception('NekoEcho:' . match ($state) {
            'sent' => $isNew
                ? '巧克力把验证邮件发出去啦！为了防止别人冒用你的邮箱，记得在 ' . $settings->values['tokenHours']
                    . ' 小时内点邮件里的确认哦。然后用这个浏览器回来再发一次评论，以后这个浏览器就能继续用这个邮箱留言啦！'
                : '巧克力已经发过验证邮件啦。收件箱里没看到的话，也看看垃圾邮件哦。点确认后，用这个浏览器回来再发一次评论～',
            'limited' => self::limitMessage($limits),
            'banned' => self::NEKO_BANNED,
            'busy' => '唔，发邮件这边正忙呢。这次没用掉发送次数，等一下再回来发评论吧。',
            'failed' => self::NEKO_MAIL_FAILED
                . ($limits ? self::limitMessage($limits) : '现在还有发送次数，可以回来再发一次评论哦。'),
            'unknown' => '唔，巧克力还不确定邮件有没有发出去。这次还是算一次发送。先看看收件箱和垃圾邮件吧，收到了就点原来的链接确认。链接到期前不会再发哦。',
            'reserved', 'sending' => '巧克力正在发验证邮件呢，请等一下喵～ 留意收件箱，再点发送也不会多发一封哦。',
            default => self::NEKO_UNAVAILABLE,
        }, 403);
    }

    private static function limitMessage(array $limits, bool $nekoEcho = true): string
    {
        $names = ['email' => '此邮箱', 'ip' => '当前网络', 'site' => '全站'];
        $scopes = implode('、', array_intersect_key($names, $limits));
        $minutes = max(1, (int) ceil((max($limits) - time()) / 60));
        $duration = '';
        foreach ([1440 => '天', 60 => '小时', 1 => '分钟'] as $unit => $label) {
            $part = intdiv($minutes, $unit);
            if ($part > 0) {
                $duration .= $part . ' ' . $label . ' ';
                $minutes %= $unit;
            }
        }
        $duration = rtrim($duration);
        return $nekoEcho
            ? $scopes . "的验证邮件发送次数用完啦。大约 {$duration}后可以回来再发一次评论哦。"
            : $scopes . "的验证邮件发送次数已达上限。约 {$duration}后可重试。";
    }

    public static function record(Storage $store, Settings $settings, string $category, string $state, string $subject): void
    {
        try {
            $store->log($category, $state, $subject, $settings, $category === 'admin' ? null : Browser::visitorIp());
        } catch (Throwable) {
            // Operational logs must not change the outcome of security state.
        }
    }

    private static function deny(bool $nekoEcho, string $dialogue, string $native): never
    {
        throw new Exception($nekoEcho ? 'NekoEcho:' . $dialogue : $native, 403);
    }
}
