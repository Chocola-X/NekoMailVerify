<?php

declare(strict_types=1);

$site = __DIR__ . '/.runtime/mariadb-fixture/site';
if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($path !== '/' && is_file($site . $path)) {
        return false;
    }
    chdir($site);
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['PHP_SELF'] = '/index.php';
    $_SERVER['SCRIPT_FILENAME'] = $site . '/index.php';
    require 'index.php';
    return;
}
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== 'sql') {
    exit(1);
}

// The fixture may use Mysqli in both Typecho workers and this CLI process.
require $site . '/config.inc.php';
$config = $db->getConfig(Typecho\Db::WRITE);
if ($config->database !== 'nmv_fixture' || $config->user !== 'nmv_fixture'
    || @filetype($config->host) !== 'socket') {
    exit(1);
}

[$sql, $params] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$pdo = (new Typecho\Db\Adapter\Pdo\Mysql())->connect($config);
$statement = $pdo->prepare($sql);
$statement->execute($params);
echo json_encode($statement->columnCount() ? $statement->fetch(PDO::FETCH_NUM) : [], JSON_THROW_ON_ERROR);
