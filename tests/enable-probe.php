<?php
if (getcwd() !== __DIR__ . '/.runtime/site') {
    exit(1);
}
require 'config.inc.php';
$pdo = new PDO('sqlite:' . $db->getConfig(Typecho\Db::WRITE)->file);
$plugins = json_decode($pdo->query("SELECT value FROM typecho_options WHERE name='plugins' AND user=0")->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
$plugins['handles']['Widget_Feedback:comment'] = ['1' => 'TypechoPlugin\\NmvGateProbe\\Plugin::reject'];
$pdo->prepare("UPDATE typecho_options SET value=? WHERE name='plugins' AND user=0")->execute([json_encode($plugins)]);
