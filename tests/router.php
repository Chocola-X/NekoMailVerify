<?php
declare(strict_types=1);

$started = hrtime(true);
$cpuStart = getrusage();
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . '/.runtime/site' . $path)) {
    return false;
}
chdir(__DIR__ . '/.runtime/site');
$mount = str_starts_with($path, '/nmv-sub/') ? '/nmv-sub' : '';
$_SERVER['SCRIPT_NAME'] = $mount . '/index.php';
$_SERVER['SCRIPT_FILENAME'] = getcwd() . '/index.php';
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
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
register_shutdown_function(static function () use ($fixtureDb, $started, $cpuStart): void {
    $cpuEnd = getrusage();
    $cpuUs = 0;
    foreach (['utime', 'stime'] as $kind) {
        $cpuUs += ($cpuEnd["ru_$kind.tv_sec"] - $cpuStart["ru_$kind.tv_sec"]) * 1000000
            + $cpuEnd["ru_$kind.tv_usec"] - $cpuStart["ru_$kind.tv_usec"];
    }
    $included = implode("\n", get_included_files());
    $row = [
        'method' => $_SERVER['REQUEST_METHOD'], 'path' => parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
        'guard' => isset($_GET['_neko_comment_guard']), 'status' => count(preg_grep('/^Location:/i', headers_list())) ? 302 : (http_response_code() ?: 200),
        'pid' => getmypid(), 'cpuUs' => $cpuUs, 'wallMs' => round((hrtime(true) - $started) / 1e6, 3),
        'nmvQueries' => $GLOBALS['fixture_nmv_queries'] ?? [],
        'nmvSqlMs' => round(($GLOBALS['fixture_nmv_sql_ns'] ?? 0) / 1e6, 3),
        'nmvMailer' => str_contains($included, 'NekoMailVerify/vendor/PHPMailer/SMTP.php'),
        'nmvPolicyLoaded' => isset($GLOBALS['fixture_nmv_policy']),
        'nmvPolicyBytes' => $GLOBALS['fixture_nmv_policy'] ?? 0,
        'peakBytes' => memory_get_peak_usage(true), 'sqlReads' => $fixtureDb->stats[0],
        'sqlWrites' => $fixtureDb->stats[1], 'sqlMs' => round($fixtureDb->stats[2] / 1e6, 3),
    ];
    file_put_contents(__DIR__ . '/.runtime/requests.jsonl', json_encode($row) . PHP_EOL, FILE_APPEND | LOCK_EX);
});
require 'index.php';
