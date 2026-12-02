<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
if ($argc !== 2 || $argv[1] !== '--confirm=DROP-NEKOMAILVERIFY-DATA') {
    fwrite(STDERR, "Disable NekoMailVerify and back up the database first.\n");
    fwrite(STDERR, "To delete all its tables: php uninstall.php --confirm=DROP-NEKOMAILVERIFY-DATA\n");
    exit(2);
}
try {
    $root = dirname(__DIR__, 4);
    chdir($root);
    require $root . '/config.inc.php';
    if (array_key_exists('NekoMailVerify', Widget\Options::alloc()->plugins['activated'] ?? [])) {
        fwrite(STDERR, "Disable NekoMailVerify before removing its data.\n");
        exit(2);
    }
    require_once __DIR__ . '/../src/Storage.php';
    TypechoPlugin\NekoMailVerify\Storage::open()->uninstall();
    echo "NekoMailVerify tables removed.\n";
} catch (Throwable) {
    fwrite(STDERR, "Unable to remove NekoMailVerify tables.\n");
    exit(1);
}
