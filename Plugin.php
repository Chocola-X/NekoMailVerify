<?php

declare(strict_types=1);

namespace TypechoPlugin\NekoMailVerify;

use InvalidArgumentException;
use Throwable;
use Typecho\Cookie;
use Typecho\Plugin as Hooks;
use Typecho\Plugin\Exception as PluginException;
use Typecho\Plugin\PluginInterface;
use Typecho\Request;
use Typecho\Widget\Exception;
use Typecho\Widget\Helper\Form;
use Typecho\Widget\Helper\Form\Element\Textarea;
use Utils\Helper;
use Widget\Feedback;
use Widget\Options;
use Widget\User;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 评论邮箱准入（开发版本，尚无邮件验证）
 *
 * @package NekoMailVerify
 * @author NekoMailVerify contributors
 * @version 0.2.0-dev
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
            throw new PluginException(_t('无法初始化 NekoMailVerify 的 PDO SQLite 数据表。'));
        }

        // NekoEcho adds its filter during archive initialization at the default weight.
        Feedback::pluginHandle()->comment_100 = self::CALLBACK;
        Helper::addRoute(self::ADMIN_ROUTE, self::ADMIN_PATH, Action::class, 'action');
        Helper::addPanel(1, self::PANEL, '评论邮箱准入', '评论邮箱准入', 'administrator');
        return _t('开发版本，未配置邮件验证。仅限隔离测试环境使用。');
    }

    public static function deactivate()
    {
        Helper::removeRoute(self::ADMIN_ROUTE);
        Helper::removePanel(1, self::PANEL);
    }

    public static function config(Form $form)
    {
        $form->addInput(new Textarea('blockedDomains', null, '', '域名黑名单', '用换行分隔域名。包含指定域名的子域名。'));
        $form->addInput(new Textarea('allowedDomains', null, '', '域名白名单', '用换行分隔域名。仅豁免内置临时邮箱名单。'));
    }

    public static function configCheck(array $settings): void
    {
        require_once __DIR__ . '/src/EmailPolicy.php';
        try {
            self::domainOptions($settings);
        } catch (InvalidArgumentException) {
            throw new PluginException(_t('域名名单含有无效域名或超出大小限制。'));
        }
    }

    public static function personalConfig(Form $form)
    {
    }

    public static function beforeComment(array $comment): array
    {
        require_once __DIR__ . '/src/EmailPolicy.php';
        require_once __DIR__ . '/src/Storage.php';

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
            $cookie = Cookie::get('nmv_browser');
            $browserHash = is_string($cookie) && preg_match('/^[a-f0-9]{64}$/D', $cookie) === 1
                ? hash('sha256', $cookie) : null;
            $state = Storage::open()->lookup($email, $browserHash, time());
            if ((int) ($state['banned'] ?? 0) === 1) {
                self::deny($nekoEcho, '当前邮箱没有评论权限。');
            }
            [$blocked, $allowed] = self::domainOptions($options->plugin(self::NAME)->toArray());
            if (!EmailPolicy::allows($email, $blocked, $allowed, EmailPolicy::builtIn())) {
                self::deny($nekoEcho, '请使用能够长期联系到您的邮箱，不支持当前邮箱域名。');
            }
            if (!$admin && empty($state['grant_id'])) {
                self::deny($nekoEcho, '当前浏览器需要先验证邮箱。');
            }
        } catch (Exception $error) {
            throw $error;
        } catch (Throwable) {
            self::deny($nekoEcho, '暂时无法核查评论权限，请稍后重试。');
        }

        return $comment;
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

    private static function domainOptions(array $settings): array
    {
        $blocked = $settings['blockedDomains'] ?? '';
        $allowed = $settings['allowedDomains'] ?? '';
        if (!is_string($blocked) || !is_string($allowed)) {
            throw new InvalidArgumentException('Invalid policy configuration');
        }

        return [EmailPolicy::index($blocked), EmailPolicy::index($allowed)];
    }

    private static function deny(bool $nekoEcho, string $message): never
    {
        throw new Exception(($nekoEcho ? 'NekoEcho:' : '') . $message, 403);
    }
}
