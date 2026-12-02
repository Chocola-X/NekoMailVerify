<?php
// Run only from the generated fixture document root.
$mariaSite = __DIR__ . '/.runtime/mariadb-fixture/site';
$maria = getcwd() === $mariaSite;
if (!$maria && getcwd() !== __DIR__ . '/.runtime/site') {
    exit(1);
}
require 'config.inc.php';
$config = $db->getConfig(Typecho\Db::WRITE);
if ($maria && ($config->database !== 'nmv_fixture' || $config->user !== 'nmv_fixture'
    || @filetype($config->host) !== 'socket')) {
    exit(1);
}
$pdo = $maria ? (new Typecho\Db\Adapter\Pdo\Mysql())->connect($config) : new PDO('sqlite:' . $config->file);
$set = $pdo->prepare("REPLACE INTO typecho_options (name,user,value) VALUES (?,0,?)");
$class = 'TypechoPlugin\\CommentNotifier\\Plugin';
foreach ([
    'theme' => 'NekoEcho',
    'siteUrl' => $maria ? 'http://127.0.0.1:18674' : 'http://127.0.0.1:18660',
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
$views = $maria
    ? "SELECT count(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='typecho_contents' AND COLUMN_NAME='views'"
    : "SELECT count(*) FROM pragma_table_info('typecho_contents') WHERE name='views'";
if (!$pdo->query($views)->fetchColumn()) {
    $pdo->exec("ALTER TABLE typecho_contents ADD COLUMN views INT DEFAULT 0");
}
$pdo->exec("UPDATE typecho_comments SET ip='192.0.2.1', mail='parent@example.test' WHERE coid=1");
$insert = $maria ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
$clock = time();
$pdo->exec("$insert INTO typecho_contents (cid,title,slug,created,modified,text,authorId,type,status,allowComment) VALUES (3,'Fixture second post','second',$clock,$clock,'Second fixture',1,'post','publish',1)");
require_once __TYPECHO_ROOT_DIR__ . '/var/Utils/PasswordHash.php';
$password = (new Utils\PasswordHash(8, true))->hashPassword('fixture-member-password');
$group = $maria ? '`group`' : '"group"';
$pdo->prepare("$insert INTO typecho_users (uid,name,password,mail,screenName,$group) VALUES (2,?,?,?,?,?)")
    ->execute(['fixturemember',$password,'member@example.test','fixturemember','subscriber']);
echo 'Database ', $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), PHP_EOL;
$pdo->beginTransaction();
$pdo->exec("UPDATE typecho_users SET mail='rollback@example.test' WHERE uid=2");
$pdo->rollBack();
echo 'Rollback verified: ', (int) ($pdo->query('SELECT mail FROM typecho_users WHERE uid=2')->fetchColumn() === 'member@example.test'), PHP_EOL;
$explain = $maria ? 'EXPLAIN' : 'EXPLAIN QUERY PLAN';
echo json_encode($pdo->query($explain . ' SELECT * FROM typecho_users WHERE mail=\'member@example.test\'')->fetchAll(PDO::FETCH_ASSOC)), PHP_EOL;
