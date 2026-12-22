<?php
declare(strict_types=1);

// Dev/CLI only: prevent exposing database diagnostics over HTTP.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Not found');
}

require dirname(__DIR__) . '/config.php';

try {
    $pdo = db();
    echo "DB connection successful.\n";
    $stmt = $pdo->query('SELECT COUNT(*) AS user_count FROM users');
    $row = $stmt->fetch();
    echo 'Users count: ' . (int)($row['user_count'] ?? 0) . "\n";
} catch (Throwable $e) {
    echo 'DB connection failed: ' . $e->getMessage() . "\n";
    exit(1);
}
