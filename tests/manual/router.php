<?php

declare(strict_types=1);

$site = dirname(__DIR__) . '/.runtime/manual/site';
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if (PHP_SAPI !== 'cli-server' || ($_SERVER['HTTP_HOST'] ?? '') !== '127.0.0.1:18670'
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(403);
    return;
}
if (preg_match('~(?:^|/)\.|\.(?:db|sqlite3?)(?:-(?:wal|shm|journal))?$|^/(?:config\.inc\.php|install\.php|install/|var/)~i', $path)) {
    http_response_code(404);
    return;
}
if ($path === '/admin' || $path === '/admin/') {
    header('Location: /admin/index.php', true, 302);
    return;
}
if ($path !== '/' && is_file($site . $path)) {
    return false;
}
chdir($site);
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $site . '/index.php';
require 'index.php';
