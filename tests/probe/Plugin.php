<?php

namespace TypechoPlugin\NmvGateProbe;

use Typecho\Db;
use Typecho\Widget\Exception;

final class Plugin
{
    public static function reject(array $comment): array
    {
        $runtime = dirname(__TYPECHO_ROOT_DIR__);
        if (PHP_SAPI !== 'cli-server' || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1'
            || basename($runtime) !== '.runtime'
            || basename(Db::get()->getConfig(Db::WRITE)->file) !== 'fixture.db') {
            throw new Exception('Fixture environment required', 403);
        }
        $hasCookie = isset($_COOKIE['nmv_fixture']);
        if (!$hasCookie) {
            setcookie('nmv_fixture', bin2hex(random_bytes(32)), [
                'expires' => time() + 300,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        file_put_contents($runtime . '/gate.jsonl', json_encode([
            'method' => $_SERVER['REQUEST_METHOD'],
            'mail' => $comment['mail'],
            'text' => $comment['text'],
            'parent' => $comment['parent'] ?? null,
            'hasCookie' => $hasCookie,
            'time' => microtime(true),
        ]) . PHP_EOL, FILE_APPEND | LOCK_EX);
        header('Cache-Control: no-store');
        throw new Exception('NekoEcho:门禁实验：模拟验证邮件提示，请确认后再试。', 403);
    }
}
