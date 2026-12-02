<?php

declare(strict_types=1);

namespace TypechoPlugin\NekoMailVerify;

use InvalidArgumentException;
use Throwable;
use Typecho\Common;
use Typecho\Widget;
use Typecho\Widget\Exception;
use Widget\ActionInterface;
use Widget\Options;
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
        if (!$this->request->isPost()) {
            $this->response->setHeader('Allow', 'POST');
            throw new Exception('此操作需要 POST 请求。', 405);
        }
        $token = $_POST['_nmv'] ?? null;
        if (!User::alloc()->pass('administrator', true) || !is_string($token) || !hash_equals(self::token(), $token)) {
            throw new Exception('没有管理权限或页面校验已失效。', 403);
        }

        require_once __DIR__ . '/src/EmailPolicy.php';
        require_once __DIR__ . '/src/Storage.php';
        try {
            $email = EmailPolicy::normalize($_POST['email'] ?? null);
            $operation = $_POST['operation'] ?? null;
            $store = Storage::open();
            $now = time();
            switch ($operation) {
                case 'ban':
                case 'unban':
                    $store->setBan($email, $operation === 'ban', $now);
                    break;
                case 'revoke_all':
                    $store->revoke($email, null, $now);
                    break;
                case 'revoke':
                    $grant = filter_var($_POST['grant'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if ($grant === false) {
                        throw new InvalidArgumentException('Invalid grant ID');
                    }
                    $store->revoke($email, $grant, $now);
                    break;
                default:
                    throw new InvalidArgumentException('Invalid operation');
            }
        } catch (InvalidArgumentException) {
            throw new Exception('请检查管理操作参数。', 400);
        } catch (Throwable) {
            throw new Exception('暂时无法保存管理操作。', 503);
        }

        $this->response->redirect(Common::url('extending.php?panel=' . rawurlencode(Plugin::PANEL), Options::alloc()->adminUrl));
    }
}
