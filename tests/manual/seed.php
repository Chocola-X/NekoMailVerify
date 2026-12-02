<?php

declare(strict_types=1);

$site = dirname(__DIR__) . '/.runtime/manual/site';
if (PHP_SAPI !== 'cli' || getcwd() !== $site) {
    exit(1);
}

require 'config.inc.php';
$pdo = new PDO('sqlite:' . $db->getConfig(Typecho\Db::WRITE)->file);
$pdo->beginTransaction();
$set = $pdo->prepare('REPLACE INTO typecho_options (name,user,value) VALUES (?,0,?)');
foreach ([
    'title' => 'NekoMailVerify 本地测试站',
    'description' => '此站点仅供本机手动测试',
    'theme' => 'NekoEcho',
    'rewrite' => '1',
    'commentsRequireModeration' => '1',
    'commentsPostIntervalEnable' => '0',
    'plugins' => json_encode([
        'activated' => ['CommentNotifier' => []],
        'handles' => ['Widget_Feedback:finishComment' => ['TypechoPlugin\\CommentNotifier\\Plugin::refinishComment']],
    ], JSON_THROW_ON_ERROR),
    'plugin:CommentNotifier' => json_encode([
        'from' => 'sender@example.test',
        'fromName' => '本地评论通知',
        'adminfrom' => 'owner@example.test',
        'STMPHost' => '127.0.0.1',
        'SMTPPort' => 18672,
        'SMTPUserName' => 'fixture',
        'SMTPPassword' => 'fixture',
        'SMTPSecure' => '',
        'yibu' => 0,
        'log' => 0,
    ], JSON_THROW_ON_ERROR),
] as $key => $value) {
    $set->execute([$key, $value]);
}
$pdo->exec('ALTER TABLE typecho_contents ADD COLUMN views INTEGER NOT NULL DEFAULT 0');
$pdo->exec("UPDATE typecho_contents SET title='评论邮箱验证测试文章',
    text='<!--markdown-->请在下方用 tester@example.test 发表评论，然后到本地 Mailpit 收件箱打开确认链接。'
    WHERE cid=1");
$pdo->exec("UPDATE typecho_comments SET author='测试父评论', mail='parent@example.test', ip='192.0.2.1' WHERE coid=1");
$pdo->commit();
