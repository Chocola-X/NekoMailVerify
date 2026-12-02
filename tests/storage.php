<?php

declare(strict_types=1);

require __DIR__ . '/../src/Storage.php';
require __DIR__ . '/../src/EmailPolicy.php';

use TypechoPlugin\NekoMailVerify\EmailPolicy;
use TypechoPlugin\NekoMailVerify\Storage;

function check(bool $success, string $scenario): void
{
    if (!$success) {
        throw new RuntimeException($scenario);
    }
    echo $scenario, PHP_EOL;
}

$pdo = new class ('sqlite::memory:') extends PDO {
    public string $lastSelect = '';

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_contains($query, 'CASE WHEN b.hash')) {
            $this->lastSelect = $query;
        }
        return parent::prepare($query, $options);
    }
};
$store = new Storage($pdo, 'alternate_');
$store->install();
$store->install();
check((int) $pdo->query("SELECT value FROM alternate_nmv_meta WHERE name='schema'")->fetchColumn() === 5,
    'Alternate prefix and repeat installation');
$store->setBan('Fixture@example.test', true, 100);
check((int) $store->lookup('Fixture@example.test', null, 101)['banned'] === 1, 'Preemptive ban persists without grant');
$plan = $pdo->prepare('EXPLAIN QUERY PLAN ' . $pdo->lastSelect);
$plan->execute([str_repeat('a', 64), 101, 101, 'Fixture@example.test']);
$details = $plan->fetchAll(PDO::FETCH_COLUMN, 3);
check(count(array_filter($details, static fn (string $detail): bool => str_contains($detail, 'USING INDEX'))) >= 2,
    'Admission uses indexed email, grant and browser keys');
echo implode(PHP_EOL, $details), PHP_EOL;
$index = EmailPolicy::builtIn();
check(count($index) === 10520, 'Offline snapshot parsed all 10520 entries');
check(!EmailPolicy::allows('Fixture@sub.mailinator.com', [], [], $index), 'Disposable subdomain denied');
check(EmailPolicy::allows('Fixture@mailinator.com.example.test', [], [], $index), 'Similar domain not matched');
$allow = EmailPolicy::index('MAILINATOR.COM');
check(EmailPolicy::allows('Fixture@sub.mailinator.com', [], $allow, $index), 'Custom allowlist overrides built-in only');
check(!EmailPolicy::allows('Fixture@sub.mailinator.com', $allow, $allow, $index), 'Custom blocklist has priority');
foreach (['duck.com', 'mozmail.com', 'privaterelay.appleid.com', 'addy.io', 'simplelogin.com'] as $domain) {
    check(EmailPolicy::allows('Fixture@' . $domain, [], [], $index), 'Privacy forwarding domain allowed: ' . $domain);
}
