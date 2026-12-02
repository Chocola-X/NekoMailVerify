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

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys=ON');
$store = new Storage($pdo, 'alt_');
$store->migrate();
$store->migrate();
check($pdo->query("SELECT value FROM alt_nmv_meta WHERE name='schema'")->fetchColumn() === 4, 'Current alternate-prefix migration idempotent');
$policy = new Settings(['emailCount' => 1, 'ipCount' => 1, 'siteCount' => 2]);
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
check($store->reserve('Other@example.test', null, $ip2, $policy)['state'] === 'new', 'Independent network and email can spend remaining site slot');
check($store->reserve('Third@example.test', null, $ip3, $policy)['state'] === 'limited', 'Whole site limit applies across independent networks');
check($store->reserve('First@example.test', $first['cookie'], $ip, $policy)['state'] === 'sent', 'Existing link survives fully exhausted quota');
$pdo->exec('UPDATE alt_nmv_send_events SET created_at=unixepoch()-86400');
check($store->reserve('First@example.test', $first['cookie'], $ip, $policy)['state'] === 'sent', 'Existing pending link remains after the rolling window resets');
check($store->reserve('Third@example.test', null, $ip3, $policy)['state'] === 'new', 'Exact rolling-window boundary frees quota');
check($store->confirm(hash('sha256', $first['token']), $policy) === 'First@example.test', 'Prior link can confirm after other applicants exhaust quotas');
check($store->confirm(hash('sha256', $first['token']), $policy) === null, 'Prior link is single-use');
check(!$pdo->query('SELECT count(*) FROM alt_nmv_challenges WHERE token_hash=' . $pdo->quote($first['token']))->fetchColumn(), 'Raw token absent in database');
check(!$pdo->query('SELECT count(*) FROM alt_nmv_browsers WHERE hash=' . $pdo->quote($first['cookie']))->fetchColumn(), 'Raw bearer absent in database');
$next = $store->reserve('Fourth@example.test', null, $ip2, $policy);
check($next['state'] === 'new', 'New challenge available for bans test');
$store->setBan('Fourth@example.test', true, time());
$store->setBan('Fourth@example.test', false, time());
check($store->confirm(hash('sha256', $next['token']), $policy) === null, 'Unban cannot revive cancelled challenge');
$expirySettings = new Settings(['siteCount' => 20, 'ipCount' => 20]);
$expired = $store->reserve('Expired@example.test', null, $ip, $expirySettings);
$pdo->exec('UPDATE alt_nmv_challenges SET expires_at=unixepoch()-1 WHERE id=' . $expired['id']);
check($store->confirm(hash('sha256', $expired['token']), $expirySettings) === null, 'Expired challenge cannot confirm');
$renewal = new Settings(['siteCount' => 100, 'ipCount' => 100, 'blockedDomains' => 'blocked.example.test']);
$renewTime = time();
$started = $store->reserve('Active@example.test', null, $ip, $renewal);
$cookie = $started['cookie'];
$browserHash = Browser::hashCookie($cookie);
foreach (['Active@example.test', 'Revoked@example.test', 'Expiring@example.test', 'Blocked@blocked.example.test'] as $mail) {
    $entry = $mail === 'Active@example.test' ? $started : $store->reserve($mail, $cookie, $ip, $renewal);
    check($store->confirm(hash('sha256', $entry['token']), $expirySettings) === $mail, 'Fixture authorized: ' . $mail);
}
$store->revoke('Revoked@example.test', null, $renewTime);
$pdo->exec("UPDATE alt_nmv_browser_grants SET renewed_at=unixepoch()-86400*9 WHERE browser_hash=" . $pdo->quote($browserHash));
$pdo->exec("UPDATE alt_nmv_browser_grants SET expires_at=unixepoch()-1 WHERE email_id IN (SELECT id FROM alt_nmv_emails WHERE email='Expiring@example.test')");
$before = $pdo->query("SELECT e.email,g.expires_at FROM alt_nmv_browser_grants g JOIN alt_nmv_emails e ON e.id=g.email_id WHERE g.browser_hash=" . $pdo->quote($browserHash))->fetchAll(PDO::FETCH_KEY_PAIR);
check($store->renew($browserHash, $renewTime + 1000, $renewal, 7 * 86400) !== null, 'Multi-email renewal had an eligible grant');
$after = $pdo->query("SELECT e.email,g.expires_at FROM alt_nmv_browser_grants g JOIN alt_nmv_emails e ON e.id=g.email_id WHERE g.browser_hash=" . $pdo->quote($browserHash))->fetchAll(PDO::FETCH_KEY_PAIR);
check($after['Active@example.test'] > $before['Active@example.test'], 'Eligible grant slides while other bindings remain independent');
foreach (['Revoked@example.test', 'Expiring@example.test', 'Blocked@blocked.example.test'] as $mail) {
    check($after[$mail] === $before[$mail], 'Did not extend: ' . $mail);
}
