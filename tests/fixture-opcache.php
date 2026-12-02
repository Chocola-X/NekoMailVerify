<?php
if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || ($_SERVER['SERVER_PORT'] ?? '') !== '18665'
    || !str_ends_with(__DIR__, '/tests/.runtime/site')) {
    http_response_code(404);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && function_exists('opcache_reset')) {
    opcache_reset();
}
$status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
echo json_encode(['enabled' => (bool) ($status['opcache_enabled'] ?? false),
    'cached' => $status['opcache_statistics']['num_cached_scripts'] ?? 0,
    'hits' => $status['opcache_statistics']['hits'] ?? 0]);
