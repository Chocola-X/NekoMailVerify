<?php

declare(strict_types=1);

namespace TypechoPlugin\NekoMailVerify;

use InvalidArgumentException;
use Throwable;
use Typecho\Common;
use Typecho\Widget;
use Typecho\Widget\Exception;
use Widget\ActionInterface;
use Widget\Notice;
use Widget\Options;
use Widget\Plugins\Edit;
use Widget\Security;
use Widget\User;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

final class Action extends Widget implements ActionInterface
{
    private const CSRF_SCOPE = 'NekoMailVerify/admin';

    public static function token(): string
    {
        return Security::alloc()->getToken(self::CSRF_SCOPE);
    }

    public function action()
    {
        header('Cache-Control: private, no-store');
        if (!$this->request->isPost()) {
            $this->response->setHeader('Allow', 'POST');
            throw new Exception('此操作需要 POST 请求。', 405);
        }
        $token = $_POST['_nmv'] ?? null;
        $user = User::alloc();
        if (!$user->pass('administrator', true) || !is_string($token) || !hash_equals(self::token(), $token)) {
            throw new Exception('没有管理权限或页面校验已失效。', 403);
        }

        require_once __DIR__ . '/src/EmailPolicy.php';
        require_once __DIR__ . '/src/Browser.php';
        require_once __DIR__ . '/src/Storage.php';
        require_once __DIR__ . '/src/Settings.php';
        try {
            $operation = self::field('operation', 24);
            if (($_POST['confirm'] ?? null) !== 'yes') {
                throw new InvalidArgumentException('Confirmation required');
            }
            $store = Storage::open();
            $settings = Settings::current();
            $subject = '';
            $notice = '操作完成。';

            switch ($operation) {
                case 'ban':
                case 'unban':
                case 'revoke_all':
                case 'revoke':
                case 'note':
                case 'reset_email':
                    $subject = EmailPolicy::normalize($_POST['email'] ?? null);
                    self::changeEmail($store, $settings, $subject, $operation);
                    break;
                case 'reset_network':
                    $network = Browser::network(self::field('address', 64));
                    $subject = Browser::networkLabel($network);
                    $store->resetRate(bin2hex($network), true, $subject, $settings);
                    break;
                case 'cleanup':
                    $store->cleanup($settings, true);
                    break;
                case 'domain_update':
                    EmailPolicy::update();
                    break;
                case 'domain_policy':
                    $policy = array_intersect_key($_POST, array_flip(Settings::DOMAIN_KEYS));
                    if (count($policy) !== count(Settings::DOMAIN_KEYS)) {
                        throw new InvalidArgumentException('Missing domain policy fields');
                    }
                    $settings = new Settings(array_replace($settings->values, $policy));
                    Edit::configPlugin(Plugin::NAME, $settings->values);
                    $subject = '内置名单' . ($settings->values['useBuiltInDomains'] === '1' ? '启用' : '停用');
                    $notice = '域名策略已保存。';
                    break;
                case 'smtp_password':
                    $store->setSecret(self::field('smtpPassword', 512));
                    $notice = 'SMTP 密码设置已保存。';
                    break;
                case 'smtp_test':
                    if (!$store->testSlot()) {
                        throw new Exception('SMTP 测试额度已用，请稍后再试。', 429);
                    }
                    $subject = EmailPolicy::normalize($user->mail);
                    require_once __DIR__ . '/src/Mailer.php';
                    $status = Mailer::send($settings, $store->secret(), $subject, null);
                    $operation .= '_' . $status;
                    $notice = match ($status) {
                        'sent' => 'SMTP 已接受测试邮件。',
                        'failed' => '测试邮件发送失败。',
                        default => '测试邮件发送结果未确认。',
                    };
                    break;
                default:
                    throw new InvalidArgumentException('Invalid operation');
            }
            if (!in_array($operation, ['reset_email', 'reset_network'], true)) {
                Plugin::record($store, $settings, 'admin', $operation, $subject);
            }
            Notice::alloc()->set($notice, 'notice');
        } catch (Exception $error) {
            throw $error;
        } catch (InvalidArgumentException) {
            throw new Exception('请检查管理操作参数。', 400);
        } catch (Throwable) {
            throw new Exception('暂时无法完成管理操作，原名单保留。', 503);
        }

        $query = ['panel' => Plugin::PANEL];
        if (in_array($operation, ['domain_policy', 'domain_update'], true)) {
            $query['tab'] = 'domains';
        }
        $this->response->redirect(Common::url('extending.php?' . http_build_query($query), Options::alloc()->adminUrl));
    }

    private static function changeEmail(Storage $store, Settings $settings, string $email, string $operation): void
    {
        $now = time();
        switch ($operation) {
            case 'ban':
            case 'unban':
                $store->setBan($email, $operation === 'ban', $now);
                break;
            case 'revoke':
                $grant = filter_var($_POST['grant'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($grant === false) {
                    throw new InvalidArgumentException('Invalid grant ID');
                }
                $store->revoke($email, $grant, $now);
                break;
            case 'revoke_all':
                $store->revoke($email, null, $now);
                break;
            case 'note':
                $store->note($email, self::field('note', 500));
                break;
            case 'reset_email':
                $store->resetRate($email, false, $email, $settings);
                break;
        }
    }

    private static function field(string $key, int $max): string
    {
        $value = $_POST[$key] ?? null;
        if (!is_string($value) || strlen($value) > $max || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new InvalidArgumentException('Invalid management field');
        }
        return $value;
    }
}
