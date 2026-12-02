<?php
// Run only from the generated fixture document root.
if (getcwd() !== __DIR__ . '/.runtime/site') {
    exit(1);
}
require 'config.inc.php';
$pdo = new PDO('sqlite:' . $db->getConfig(Typecho\Db::WRITE)->file);
$set = $pdo->prepare("REPLACE INTO typecho_options (name,user,value) VALUES (?,0,?)");
$class = 'TypechoPlugin\\CommentNotifier\\Plugin';
foreach ([
    'theme' => 'NekoEcho',
    'siteUrl' => 'http://127.0.0.1:18660',
    'rewrite' => 1,
    'commentsRequireModeration' => 1,
    'commentsPostInterval' => 60,
    'plugins' => json_encode([
        'activated' => ['CommentNotifier' => []],
        'handles' => ['Widget_Feedback:finishComment' => [$class . '::refinishComment']],
    ]),
    'plugin:CommentNotifier' => json_encode([
        'from' => 'sender@example.test', 'fromName' => 'Fixture',
        'adminfrom' => 'owner@example.test', 'STMPHost' => '127.0.0.1',
        'SMTPPort' => 18663, 'SMTPUserName' => 'fixture', 'SMTPPassword' => 'fixture',
        'SMTPSecure' => '', 'yibu' => 0, 'log' => 0,
    ]),
] as $name => $value) {
    $set->execute([$name, $value]);
}
if (!$pdo->query("SELECT count(*) FROM pragma_table_info('typecho_contents') WHERE name='views'")->fetchColumn()) {
    $pdo->exec("ALTER TABLE typecho_contents ADD COLUMN views INT DEFAULT 0");
}
$pdo->exec("UPDATE typecho_comments SET ip='192.0.2.1', mail='parent@example.test' WHERE coid=1");
$pdo->exec("INSERT OR IGNORE INTO typecho_contents (cid,title,slug,created,modified,text,authorId,type,status,allowComment) VALUES (3,'Fixture second post','second',unixepoch(),unixepoch(),'Second fixture',1,'post','publish',1)");
require_once __TYPECHO_ROOT_DIR__ . '/var/Utils/PasswordHash.php';
$password = (new Utils\PasswordHash(8, true))->hashPassword('fixture-member-password');
$pdo->prepare('INSERT OR IGNORE INTO typecho_users (uid,name,password,mail,screenName,"group") VALUES (2,?,?,?,?,?)')
    ->execute(['fixturemember',$password,'member@example.test','fixturemember','subscriber']);
echo 'PDO SQLite ', $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), PHP_EOL;
$pdo->beginTransaction();
$pdo->exec("UPDATE typecho_users SET mail='rollback@example.test' WHERE uid=2");
$pdo->rollBack();
echo 'Rollback verified: ', (int) ($pdo->query('SELECT mail FROM typecho_users WHERE uid=2')->fetchColumn() === 'member@example.test'), PHP_EOL;
echo json_encode($pdo->query('EXPLAIN QUERY PLAN SELECT * FROM typecho_users WHERE mail=\'member@example.test\'')->fetchAll(PDO::FETCH_ASSOC)), PHP_EOL;
