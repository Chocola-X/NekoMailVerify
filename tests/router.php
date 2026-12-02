<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . '/.runtime/site' . $path)) {
    return false;
}
chdir(__DIR__ . '/.runtime/site');
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = getcwd() . '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
require 'config.inc.php';

class FixtureDb extends Typecho\Db
{
    public array $stats = [0, 0, 0];

    public function query($query, int $op = self::READ, string $action = self::SELECT)
    {
        if (!is_string($query) && !$query instanceof Typecho\Db\Query) {
            return parent::query($query, $op, $action);
        }
        $start = hrtime(true);
        try {
            return parent::query($query, $op, $action);
        } finally {
            $isRead = $query instanceof Typecho\Db\Query
                ? $query->getAttribute('action') === self::SELECT
                : preg_match('/^\s*(SELECT|PRAGMA|EXPLAIN)\b/i', $query);
            ++$this->stats[$isRead ? 0 : 1];
            $this->stats[2] += hrtime(true) - $start;
        }
    }
}

$fixtureDb = new FixtureDb('Pdo_SQLite', 'typecho_');
$fixtureDb->addServer(['file' => $db->getConfig(Typecho\Db::WRITE)->file], Typecho\Db::READ | Typecho\Db::WRITE);
Typecho\Db::set($fixtureDb);
register_shutdown_function(static function () use ($fixtureDb): void {
    $row = [
        'method' => $_SERVER['REQUEST_METHOD'], 'path' => parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
        'guard' => isset($_GET['_neko_comment_guard']), 'status' => count(preg_grep('/^Location:/i', headers_list())) ? 302 : (http_response_code() ?: 200),
        'peakBytes' => memory_get_peak_usage(true), 'sqlReads' => $fixtureDb->stats[0],
        'sqlWrites' => $fixtureDb->stats[1], 'sqlMs' => round($fixtureDb->stats[2] / 1e6, 3),
    ];
    file_put_contents(__DIR__ . '/.runtime/requests.jsonl', json_encode($row) . PHP_EOL, FILE_APPEND | LOCK_EX);
});
require 'index.php';
