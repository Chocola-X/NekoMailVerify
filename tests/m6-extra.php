<?php

declare(strict_types=1);

use TypechoPlugin\NekoMailVerify\Browser;
use TypechoPlugin\NekoMailVerify\EmailPolicy;
use TypechoPlugin\NekoMailVerify\Settings;
use TypechoPlugin\NekoMailVerify\Storage;

foreach (['Browser', 'EmailPolicy', 'Settings', 'Storage'] as $class) {
    require __DIR__ . '/../src/' . $class . '.php';
}

function check(bool $actual, string $label): void
{
    if (!$actual) {
        throw new RuntimeException($label);
    }
    echo $label, PHP_EOL;
}

$maria = getenv('NMV_TEST_MARIADB') === '1';
if ($maria) {
    require __DIR__ . '/.runtime/mariadb-fixture/site/config.inc.php';
    $config = $db->getConfig(Typecho\Db::WRITE);
    if ($config->database !== 'nmv_fixture' || $config->user !== 'nmv_fixture'
        || @filetype($config->host) !== 'socket') {
        exit(1);
    }
    $pdo = (new Typecho\Db\Adapter\Pdo\Mysql())->connect($config);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    $clock = 'UNIX_TIMESTAMP()';
} else {
    $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA foreign_keys=ON');
    $clock = 'unixepoch()';
}
$store = new Storage($pdo, 'alt_');
$store->uninstall();
$store->install();
$store->install();
check((int) $pdo->query("SELECT value FROM alt_nmv_meta WHERE name='schema'")->fetchColumn() === 7, 'Current alternate-prefix installation idempotent');
$policy = new Settings(['emailCount' => 1, 'ipCount' => 1, 'siteCount' => 2, 'smtpParallel' => 8]);
check(Browser::network('::ffff:192.0.2.1') === Browser::network('192.0.2.1'), 'IPv4-mapped equals IPv4');
check(Browser::network('2001:db8:1234:4567::1') === Browser::network('2001:db8:1234:4567:abcd::2'), 'IPv6 /64 groups address changes');
check(Browser::network('2001:db8:1234:4567::1') !== Browser::network('2001:db8:1234:4568::1'), 'Different IPv6 /64 remains independent');
$ip = bin2hex(Browser::network('192.0.2.1'));
$ip2 = bin2hex(Browser::network('192.0.2.2'));
$ip3 = bin2hex(Browser::network('192.0.2.3'));
$first = $store->reserve('First@example.test', null, $ip, $policy);
check($first['state'] === 'new', 'Initial reservation succeeds');
$store->delivery($first['id'], 'sent');
check($store->reserve('First@example.test', null, $ip2, $policy)['state'] === 'limited', 'Per-email quota applies across network changes');
check($store->reserve('Other@example.test', null, $ip, $policy)['state'] === 'limited', 'Per-network quota applies across email changes');
$other = $store->reserve('Other@example.test', null, $ip2, $policy);
check($other['state'] === 'new', 'Independent network and email can spend remaining site slot');
$store->delivery($other['id'], 'sent');
check($store->reserve('Third@example.test', null, $ip3, $policy)['state'] === 'limited', 'Whole site limit applies across independent networks');
check($store->reserve('First@example.test', $first['cookie'], $ip, $policy)['state'] === 'sent', 'Existing link survives fully exhausted quota');
$pdo->exec("UPDATE alt_nmv_send_events SET created_at=$clock-86400");
check($store->reserve('First@example.test', $first['cookie'], $ip, $policy)['state'] === 'sent', 'Existing pending link remains after the rolling window resets');
$third = $store->reserve('Third@example.test', null, $ip3, $policy);
check($third['state'] === 'new', 'Exact rolling-window boundary frees quota');
$store->delivery($third['id'], 'sent');
check($store->confirm(hash('sha256', $first['token']), $policy) === 'First@example.test', 'Prior link can confirm after other applicants exhaust quotas');
check($store->confirm(hash('sha256', $first['token']), $policy) === null, 'Prior link is single-use');
check(!$pdo->query('SELECT count(*) FROM alt_nmv_challenges WHERE token_hash=' . $pdo->quote($first['token']))->fetchColumn(), 'Raw token absent in database');
check(!$pdo->query('SELECT count(*) FROM alt_nmv_browsers WHERE hash=' . $pdo->quote($first['cookie']))->fetchColumn(), 'Raw bearer absent in database');
$next = $store->reserve('Fourth@example.test', null, $ip2, $policy);
check($next['state'] === 'new', 'New challenge available for bans test');
$store->setBan('Fourth@example.test', true, time());
$store->setBan('Fourth@example.test', false, time());
$store->delivery($next['id'], 'sent');
check($store->confirm(hash('sha256', $next['token']), $policy) === null, 'Unban cannot revive cancelled challenge');
$expirySettings = new Settings(['siteCount' => 20, 'smtpParallel' => 8, 'ipCount' => 20]);
$expired = $store->reserve('Expired@example.test', null, $ip, $expirySettings);
$store->delivery($expired['id'], 'sent');
$pdo->exec("UPDATE alt_nmv_challenges SET expires_at=$clock-1 WHERE id=" . $expired['id']);
check($store->confirm(hash('sha256', $expired['token']), $expirySettings) === null, 'Expired challenge cannot confirm');
$renewal = new Settings(['siteCount' => 100, 'ipCount' => 100, 'smtpParallel' => 8, 'blockedDomains' => 'blocked.example.test']);
$renewTime = time();
$started = $store->reserve('Active@example.test', null, $ip, $renewal);
$cookie = $started['cookie'];
$browserHash = Browser::hashCookie($cookie);
foreach (['Active@example.test', 'Revoked@example.test', 'Expiring@example.test', 'Blocked@blocked.example.test'] as $mail) {
    $entry = $mail === 'Active@example.test' ? $started : $store->reserve($mail, $cookie, $ip, $renewal);
    $store->delivery($entry['id'], 'sent');
    check($store->confirm(hash('sha256', $entry['token']), $expirySettings) === $mail, 'Fixture authorized: ' . $mail);
}
$store->revoke('Revoked@example.test', null, $renewTime);
$pdo->exec("UPDATE alt_nmv_browser_grants SET renewed_at=$clock-86400*9 WHERE browser_hash=" . $pdo->quote($browserHash));
$pdo->exec("UPDATE alt_nmv_browser_grants SET expires_at=$clock-1 WHERE email_id IN (SELECT id FROM alt_nmv_emails WHERE email='Expiring@example.test')");
$before = $pdo->query("SELECT e.email,g.expires_at FROM alt_nmv_browser_grants g JOIN alt_nmv_emails e ON e.id=g.email_id WHERE g.browser_hash=" . $pdo->quote($browserHash))->fetchAll(PDO::FETCH_KEY_PAIR);
check($store->renew($browserHash, $renewTime + 1000, $renewal, 7 * 86400) !== null, 'Multi-email renewal had an eligible grant');
$after = $pdo->query("SELECT e.email,g.expires_at FROM alt_nmv_browser_grants g JOIN alt_nmv_emails e ON e.id=g.email_id WHERE g.browser_hash=" . $pdo->quote($browserHash))->fetchAll(PDO::FETCH_KEY_PAIR);
check($after['Active@example.test'] > $before['Active@example.test'], 'Eligible grant slides while other bindings remain independent');
foreach (['Revoked@example.test', 'Expiring@example.test', 'Blocked@blocked.example.test'] as $mail) {
    check($after[$mail] === $before[$mail], 'Did not extend: ' . $mail);
}
$store->note('Active@example.test', '邮箱备注');
$store->note('active@example.test', '大小写独立');
$store->note('Active@example.test', '备注更新 🐱');
$notes = array_column($store->listRows('emails', 'ACTIVE@', '', 1, Settings::PAGE_SIZE)['rows'], 'note', 'email');
check($notes === ['active@example.test' => '大小写独立', 'Active@example.test' => '备注更新 🐱']
    && $store->lookup('active@example.test', $browserHash, time())['grant_id'] === null,
    'Email identity preserves local-part case and admin search remains case insensitive');
$store->resetRate('Revoked@example.test', false, 'Reset fixture', $renewal);
$new = $store->reserve('Revoked@example.test', $cookie, $ip, $renewal);
check($new['state'] === 'new' && $store->confirm(hash('sha256', $new['token']), $renewal) === 'Revoked@example.test',
    'Legitimate re-verification replaces the previously revoked grant');
$store->setBan('Revoked@example.test', true, time());
check((int) $store->lookup('Revoked@example.test', $browserHash, time())['banned'] === 1, 'Ban persists');
$store->setBan('Revoked@example.test', false, time());
check($store->lookup('Revoked@example.test', $browserHash, time())['grant_id'] === null, 'Unban does not restore revoked grants');
$logSettings = new Settings(['logCount_send' => 2, 'logDays_send' => 1]);
foreach (['first', 'second', 'third'] as $event) {
    $store->log('send', $event, 'Fixture 🐱', $logSettings);
}
check(array_column($store->listRows('logs', 'Fixture', 'send', 1, Settings::PAGE_SIZE)['rows'], 'event') === ['third', 'second'], 'Log hard cap drops the oldest row');
$pdo->exec("UPDATE alt_nmv_logs SET created_at=$clock-86400 WHERE event='second'");
$before = $pdo->query('SELECT count(*) FROM alt_nmv_send_events')->fetchColumn();
$store->cleanup($logSettings, true);
check(array_column($store->listRows('logs', 'Fixture', 'send', 1, Settings::PAGE_SIZE)['rows'], 'event') === ['third']
    && $pdo->query('SELECT count(*) FROM alt_nmv_send_events')->fetchColumn() === $before,
    'Batched cleanup enforces log age and preserves safety quota records');
$_SERVER['REMOTE_ADDR'] = '2001:db8:1234:5678::9a';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '192.0.2.10';
$visitorIp = Browser::visitorIp();
unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);
check($visitorIp === '2001:db8:1234:5678::9a',
    'Visitor IPv6 is complete and uses the server-provided address');
$store->log('confirmed', 'verified', 'Active@example.test', $renewal, $visitorIp);
check(array_column($store->listRows('logs', '5678::9A', '', 1, Settings::PAGE_SIZE)['rows'], 'visitor_ip') === [$visitorIp],
    'Full visitor IPv6 is searchable in the bounded logs');
check(in_array('Active@example.test', array_column($store->listRows('grants', '', '', 1, Settings::PAGE_SIZE)['rows'], 'email'), true),
    'Default grant list includes qualified email rows');
$store->saveOptions(['test' => str_repeat('临时域名', 12000)]);
check(strlen($store->savedOptions()['test']) === 144000, 'Long settings round trip');
$pdo->exec('DELETE FROM alt_nmv_send_events');
$pdo->exec('UPDATE alt_nmv_challenges SET smtp_until=0');
$exact = new Settings(['emailCount' => 2, 'ipCount' => 1, 'siteCount' => 3]);
$reference = time();
foreach ([$reference - 100, $reference - 200, $reference - 300] as $stamp) {
    $pdo->prepare('INSERT INTO alt_nmv_send_events (email,network,created_at) VALUES (?,?,?)')
        ->execute(['edge@example.test', $ip, $stamp]);
}
check($store->rateLimits('edge@example.test', $ip, $exact, $reference) === [
    'email' => $reference + 86200, 'ip' => $reference + 86300, 'site' => $reference + 86100,
], 'Each quota reports the correct release edge even after reducing its cap');
$pdo->exec('DELETE FROM alt_nmv_send_events');
$parallel = new Settings(['smtpParallel' => 1, 'ipCount' => 10]);
$late = $store->reserve('late@example.test', null, $ip, $parallel);
$deadline = (int) $pdo->query('SELECT expires_at FROM alt_nmv_challenges WHERE id=' . $late['id'])->fetchColumn();
check($late['expiry'] === $deadline + Settings::PENDING_GRACE, 'Pending cookie covers the link plus seven days');
$pdo->exec("UPDATE alt_nmv_challenges SET expires_at=$clock+3 WHERE id=" . $late['id']);
check($store->confirm(hash('sha256', $late['token']), $parallel) === 'late@example.test',
    'A link confirmed seconds before expiry still grants the initiating browser');
check($store->reserve('busy@example.test', null, $ip, $parallel)['state'] === 'busy'
    && (int) $pdo->query('SELECT count(*) FROM alt_nmv_send_events')->fetchColumn() === 1,
    'SMTP slot remains held through early confirmation and busy spends no quota');
$store->delivery($late['id'], 'sent');
$whenBack = $reference + Settings::PENDING_GRACE - 3600;
check(!empty($store->lookup('late@example.test', Browser::hashCookie($late['cookie']), $whenBack)['grant_id']),
    'Initiating browser can return days later during its cookie grace');
$later = $store->reserve('busy@example.test', null, $ip, $parallel);
check($later['state'] === 'new', 'SMTP completion releases the slot immediately');
$pdo->exec("UPDATE alt_nmv_challenges SET smtp_until=$clock-1 WHERE id=" . $later['id']);
check($store->reserve('busy@example.test', $later['cookie'], $ip, $parallel)['state'] === 'unknown',
    'A stale in-flight lease reports unknown and reuses the existing challenge');
$store->delivery($later['id'], 'failed');
$pdo->exec('DELETE FROM alt_nmv_send_events');
foreach (['slot-a@example.test', 'slot-b@example.test'] as $slotAddress) {
    $reservation = $store->reserve($slotAddress, null, $ip, $policy);
    check($reservation['state'] === 'new', 'The same IP can reuse a slot after the earlier mailbox confirms');
    $store->delivery($reservation['id'], 'sent');
    check($store->confirm(hash('sha256', $reservation['token']), $policy) === $slotAddress,
        'The matching reservation is settled once');
}
check(array_keys($store->reserve('slot-c@example.test', null, $ip, $policy)['limits']) === ['site'],
    'Confirmed requests still consume the global mail quota');
if ($maria) {
    $plan = $pdo->query('EXPLAIN SELECT e.id,g.id,b.hash FROM alt_nmv_emails e
        LEFT JOIN alt_nmv_browser_grants g ON g.email_id=e.id AND g.browser_hash=' . $pdo->quote($browserHash)
        . ' LEFT JOIN alt_nmv_browsers b ON b.hash=g.browser_hash
        WHERE e.email=\'Active@example.test\'')->fetchAll(PDO::FETCH_ASSOC);
    check(count($plan) === 3 && !in_array(null, array_column($plan, 'key'), true), 'MariaDB admission join uses indexes');
    $competingConnection = (new Typecho\Db\Adapter\Pdo\Mysql())->connect($config);
    $competingConnection->beginTransaction();
    $competingConnection->query("SELECT value FROM alt_nmv_meta WHERE name='writer' FOR UPDATE")->closeCursor();
    $started = hrtime(true);
    $timeout = false;
    try {
        $store->reserve('Contention@example.test', null, $ip, $renewal);
    } catch (PDOException $error) {
        $timeout = (int) $error->errorInfo[1] === 1205;
    } finally {
        $competingConnection->rollBack();
    }
    check($timeout && (hrtime(true) - $started) < 5_000_000_000
        && $store->lookup('Contention@example.test', null, time()) === null,
        'Competing writer times out without reserving a challenge');
    $store->uninstall();
    check((int) $pdo->query("SELECT count(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE 'alt\\_nmv\\_%'")->fetchColumn() === 0,
        'MariaDB uninstall removes only the alternate plugin tables');
}
