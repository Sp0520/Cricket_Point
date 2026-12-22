<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Not found');
}

require_once dirname(__DIR__) . '/config.php';

$st = db()->query('SELECT email, role FROM users');
print_r($st->fetchAll());
