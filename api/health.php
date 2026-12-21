<?php
declare(strict_types=1);

/**
 * Lightweight Health Check Endpoint for Render / uptime monitors.
 */

require_once __DIR__ . '/../config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$status = [
    'ok' => true,
    'service' => APP_NAME,
    'php_version' => PHP_VERSION,
    'time' => gmdate('c'),
    'checks' => [
        'database' => false,
        'uploads_writable' => is_dir(UPLOAD_DIR_PLAYERS) ? is_writable(UPLOAD_DIR_PLAYERS) : is_writable(dirname(UPLOAD_DIR_PLAYERS)),
    ],
];

try {
    $pdo = db();
    $pdo->query('SELECT 1');
    $status['checks']['database'] = true;
} catch (Throwable $e) {
    $status['ok'] = false;
    $status['checks']['database_error'] = 'unreachable';
    http_response_code(503);
}

echo json_encode($status, JSON_PRETTY_PRINT);
