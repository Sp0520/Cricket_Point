<?php
declare(strict_types=1);

const APP_NAME = 'Cricket Points';
const DEFAULT_APP_WEB_BASE = '';

const DEFAULT_DB_HOST = '';
const DEFAULT_DB_NAME = '';
const DEFAULT_DB_USER = '';
const DEFAULT_DB_PASS = '';
const DEFAULT_DB_CHARSET = 'utf8mb4';

// File uploads
const UPLOAD_DIR_PLAYERS = __DIR__ . '/uploads/players';
const UPLOAD_URL_PLAYERS = 'uploads/players';

// ---- Bootstrap session ----
if (session_status() !== PHP_SESSION_ACTIVE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . h(csrf_token()) . '">';
}

function verify_csrf_token(?string $token = null): bool
{
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    if (!is_string($sessionToken) || $sessionToken === '') {
        return false;
    }
    if ($token === null) {
        $token = (string)($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    }
    return $token !== '' && hash_equals($sessionToken, $token);
}

function require_csrf_token(bool $json = false): void
{
    if (!verify_csrf_token()) {
        http_response_code(403);
        if ($json) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'ok' => false, 'error' => 'Invalid or expired CSRF token. Please refresh and try again.']);
            exit;
        }
        exit('Invalid or expired CSRF token. Please refresh the page and try again.');
    }
}

class DatabaseException extends RuntimeException
{
}

// Load local .env file (if present) into environment variables
function load_dotenv(string $path): void
{
    if (!is_file($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }

        if (strpos($line, '=') === false) {
            continue;
        }

        [$key, $val] = explode('=', $line, 2);
        $key = trim($key);
        $val = trim($val);

        // Unquote value if quoted
        if ((strlen($val) >= 2) && (($val[0] === '"' && substr($val, -1) === '"') || ($val[0] === "'" && substr($val, -1) === "'"))) {
            $val = substr($val, 1, -1);
        }

        if (getenv($key) === false) {
            putenv(sprintf('%s=%s', $key, $val));
        }

        if (!isset($_ENV[$key])) {
            $_ENV[$key] = $val;
        }

        if (!isset($_SERVER[$key])) {
            $_SERVER[$key] = $val;
        }
    }
}

// Attempt to load a .env file from the project root
load_dotenv(__DIR__ . '/.env');

// If present, load a local PHP config file that can set environment variables.
// This is useful on hosts that don't allow a .env file; create `config.local.php`
// and set values using `putenv()` or `$_ENV`/`$_SERVER` assignments.
$localCfg = __DIR__ . '/config.local.php';
if (is_file($localCfg)) {
    require $localCfg;
}

function env(string $key, ?string $default = null, bool $allowEmpty = false): ?string
{
    $value = getenv($key);
    if ($value !== false && ($allowEmpty || $value !== '')) {
        return $value;
    }

    if (array_key_exists($key, $_SERVER) && ($allowEmpty || $_SERVER[$key] !== '')) {
        return (string)$_SERVER[$key];
    }

    if (array_key_exists($key, $_ENV) && ($allowEmpty || $_ENV[$key] !== '')) {
        return (string)$_ENV[$key];
    }

    return $default;
}

function env_any(array $keys, ?string $default = null, bool $allowEmpty = false): ?string
{
    foreach ($keys as $key) {
        $value = env($key, null, $allowEmpty);
        if ($value !== null && ($allowEmpty || $value !== '')) {
            return $value;
        }
    }

    return $default;
}

function parse_database_url(string $databaseUrl): array
{
    $parts = parse_url($databaseUrl);
    if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
        return [];
    }

    $query = [];
    if (isset($parts['query'])) {
        parse_str($parts['query'], $query);
    }

    $sslParam = strtolower((string)($query['ssl-mode'] ?? $query['sslmode'] ?? $query['ssl'] ?? ''));

    return [
        'scheme' => strtolower((string)$parts['scheme']),
        'host' => urldecode((string)$parts['host']),
        'name' => isset($parts['path']) ? urldecode(ltrim((string)$parts['path'], '/')) : '',
        'user' => isset($parts['user']) ? urldecode((string)$parts['user']) : '',
        'pass' => isset($parts['pass']) ? urldecode((string)$parts['pass']) : '',
        'port' => isset($parts['port']) ? (string)$parts['port'] : '',
        'charset' => (string)($query['charset'] ?? env('DB_CHARSET', DEFAULT_DB_CHARSET)),
        'ssl' => in_array($sslParam, ['1', 'true', 'required', 'require', 'verify-ca', 'verify-full'], true),
    ];
}

function should_use_mysql_ssl(string $host, string $port, bool $urlSsl): bool
{
    if ($urlSsl) {
        return true;
    }

    $envSsl = strtolower((string)env_any(['DB_SSL', 'MYSQL_SSL', 'DB_SSL_MODE'], ''));
    if (in_array($envSsl, ['1', 'true', 'yes', 'on', 'required', 'require'], true)) {
        return true;
    }
    if (in_array($envSsl, ['0', 'false', 'no', 'off', 'disabled'], true)) {
        return false;
    }

    $lowerHost = strtolower($host);
    if (
        strpos($lowerHost, 'tidbcloud.com') !== false ||
        strpos($lowerHost, 'aivencloud.com') !== false ||
        strpos($lowerHost, 'psdb.cloud') !== false ||
        $port === '4000'
    ) {
        return true;
    }

    return false;
}

function ensure_database_schema(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $hasMatches = $pdo->query("SHOW TABLES LIKE 'matches'")->rowCount() > 0;
        $hasUsers = $pdo->query("SHOW TABLES LIKE 'users'")->rowCount() > 0;
        if ($hasMatches && $hasUsers) {
            return;
        }
    } catch (Throwable $e) {
        return;
    }

    $schemaPath = __DIR__ . '/schema.sql';
    if (!is_file($schemaPath)) {
        return;
    }

    $sql = file_get_contents($schemaPath);
    if ($sql === false) {
        return;
    }

    $sql = preg_replace('!/\*.*?\*/!s', '', $sql);
    $lines = array_filter(
        explode("\n", (string)$sql),
        static function (string $line): bool {
            $t = trim($line);
            return $t !== '' && strpos($t, '--') !== 0 && strpos($t, '#') !== 0;
        }
    );

    $statements = array_filter(
        array_map('trim', explode(';', implode("\n", $lines))),
        static fn(string $stmt): bool => $stmt !== ''
    );

    foreach ($statements as $stmt) {
        if (
            stripos($stmt, 'DROP ') === 0 ||
            stripos($stmt, 'SET ') === 0 ||
            stripos($stmt, 'USE ') === 0
        ) {
            continue;
        }
        try {
            $pdo->exec($stmt);
        } catch (Throwable $e) {
            // Ignore non-fatal schema bootstrap differences across MySQL/TiDB variants
        }
    }

    $extraColumns = [
        ['matches', 'field_setup', "VARCHAR(50) NOT NULL DEFAULT 'normal'"],
        ['matches', 'winner_team_id', 'INT UNSIGNED NULL'],
        ['matches', 'result_summary', 'VARCHAR(255) NULL'],
        ['matches', 'toss_winner_team_id', 'INT UNSIGNED NULL'],
        ['matches', 'toss_decision', "ENUM('bat','bowl') NULL"],
        ['matches', 'updated_at', 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'],
        ['users', 'is_paid_member', 'TINYINT(1) NOT NULL DEFAULT 0'],
        ['tournament_registrations', 'payment_status', "ENUM('unpaid', 'paid') NOT NULL DEFAULT 'unpaid'"],
        ['tournament_registrations', 'payment_method', 'VARCHAR(50) DEFAULT NULL'],
        ['tournament_registrations', 'payment_tx_id', 'VARCHAR(100) DEFAULT NULL'],
        ['ball_by_ball', 'shot_angle', 'DECIMAL(6,2) NULL'],
        ['ball_by_ball', 'shot_distance', 'DECIMAL(5,2) NULL'],
        ['ball_by_ball', 'pitch_x', 'DECIMAL(5,2) NULL'],
        ['ball_by_ball', 'pitch_y', 'DECIMAL(5,2) NULL'],
        ['ball_by_ball', 'commentary', 'VARCHAR(255) NULL'],
    ];

    foreach ($extraColumns as [$table, $column, $def]) {
        try {
            $exists = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");
            if ($exists && $exists->rowCount() === 0) {
                $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$def}");
            }
        } catch (Throwable $e) {
            // Continue even if a column already exists
        }
    }

    // Create scoring_rules table if missing (supports configurable per-tournament rules)
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS scoring_rules (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tournament_id INT UNSIGNED NULL,
                preset_name VARCHAR(60) NOT NULL DEFAULT 'classic',
                rules_json LONGTEXT NOT NULL,
                updated_by_user_id INT UNSIGNED NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_scoring_rules_tournament (tournament_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (Throwable $e) {
        // Non-fatal
    }
}

function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    if (!extension_loaded('pdo_mysql')) {
        throw new DatabaseException('PDO MySQL extension is not available. Please enable pdo_mysql in PHP.');
    }

    $host = '';
    $name = '';
    $user = '';
    $pass = '';
    $charset = env_any(['DB_CHARSET'], DEFAULT_DB_CHARSET);
    $port = env_any(['DB_PORT'], '');
    $urlSsl = false;

    $dbUrl = env_any([
        'DATABASE_URL',
        'MYSQL_URL',
        'CLEARDB_DATABASE_URL',
        'DB_URL',
        'RENDER_DATABASE_URL',
    ], '');

    if ($dbUrl !== '') {
        $parsed = parse_database_url($dbUrl);
        if ($parsed !== []) {
            if (in_array($parsed['scheme'], ['postgres', 'postgresql', 'sqlite'], true)) {
                throw new DatabaseException(
                    'Unsupported database type (' . $parsed['scheme'] . '). Cricket Points requires a MySQL-compatible database (e.g., TiDB Cloud, Aiven MySQL, or Clever Cloud) configured via DB_HOST/DB_NAME/DB_USER/DB_PASS or a mysql:// DATABASE_URL.'
                );
            }
            $host = $parsed['host'];
            $name = $parsed['name'];
            $user = $parsed['user'];
            $pass = $parsed['pass'];
            $charset = $parsed['charset'] !== '' ? $parsed['charset'] : $charset;
            $port = $parsed['port'];
            $urlSsl = $parsed['ssl'];
        }
    }

    if ($host === '') {
        $host = (string)env_any(['DB_HOST', 'MYSQL_HOST'], DEFAULT_DB_HOST);
        $name = (string)env_any(['DB_NAME', 'DB_DATABASE'], DEFAULT_DB_NAME);
        $user = (string)env_any(['DB_USER', 'DB_USERNAME'], DEFAULT_DB_USER);
        $pass = (string)env_any(['DB_PASS', 'DB_PASSWORD'], DEFAULT_DB_PASS, true);
    }

    $isLocalHost = in_array(strtolower($host), ['127.0.0.1', 'localhost'], true);
    if ($host === '' || $name === '' || $user === '' || ($pass === '' && !$isLocalHost)) {
        throw new DatabaseException(
            'Database configuration is missing. Please set DB_HOST, DB_PORT, DB_NAME, DB_USER, and DB_PASS (or a mysql:// DATABASE_URL) in your Render Environment Variables.'
        );
    }

    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', $host, $name, $charset);
    if ($port !== null && $port !== '') {
        $dsn .= ';port=' . $port;
    }

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 8,
    ];

    if (should_use_mysql_ssl($host, (string)$port, $urlSsl)) {
        $sslCa = (string)env('DB_SSL_CA', '');
        if ($sslCa !== '' && is_file($sslCa)) {
            $options[PDO::MYSQL_ATTR_SSL_CA] = $sslCa;
        } else {
            if (is_file('/etc/ssl/certs/ca-certificates.crt')) {
                $options[PDO::MYSQL_ATTR_SSL_CA] = '/etc/ssl/certs/ca-certificates.crt';
            }
            if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
                $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
            }
        }
    }

    try {
        $pdo = new PDO($dsn, $user, $pass, $options);
        try {
            $pdo->exec("SET SESSION sql_mode = (SELECT REPLACE(@@sql_mode, 'ONLY_FULL_GROUP_BY', ''))");
        } catch (Throwable $e) {
            // Ignore if provider restricts changing sql_mode
        }
        ensure_database_schema($pdo);
    } catch (PDOException $e) {
        $pdo = null;
        throw new DatabaseException('Database connection failed: ' . $e->getMessage(), 0, $e);
    }

    return $pdo;
}

if (PHP_SAPI !== 'cli') {
    set_exception_handler(static function (Throwable $e): void {
        if (!($e instanceof DatabaseException)) {
            throw $e;
        }

        if (!headers_sent()) {
            http_response_code(503);
        }

        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
        $wantsJson = strpos($uri, '/api/') !== false || strpos($accept, 'application/json') !== false;

        if ($wantsJson) {
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode([
                'ok' => false,
                'error' => $e->getMessage(),
            ]);
            exit;
        }

        $msg = htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
        $isExpiredFreeDb = strpos($e->getMessage(), 'sql12832427') !== false || strpos($e->getMessage(), 'freesqldatabase') !== false;

        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Database Setup Required - ' . htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') . '</title>'
            . '<style>body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#0b1114;color:#e6f2ec;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:20px}'
            . '.card{max-width:680px;width:100%;background:#111b21;border:1px solid rgba(21,209,122,.28);border-radius:16px;padding:28px;box-shadow:0 20px 50px rgba(0,0,0,.5)}'
            . 'h1{margin:0 0 8px;font-size:1.4rem;color:#15d17a}p{line-height:1.6;color:#b7cbc1}'
            . '.err{background:rgba(220,53,69,.12);border:1px solid rgba(220,53,69,.4);color:#ffb3ba;padding:12px 14px;border-radius:10px;font-family:monospace;font-size:.88rem;word-break:break-word;margin:14px 0}'
            . 'ol{color:#d5e6dd;line-height:1.7;padding-left:20px}code{background:#0b1114;padding:2px 6px;border-radius:6px;color:#75f5b8;border:1px solid rgba(255,255,255,.08)}'
            . '</style></head><body><div class="card">'
            . '<h1>Database Connection Required</h1>'
            . '<p>The application could not connect to the MySQL database.</p>'
            . '<div class="err">' . $msg . '</div>'
            . ($isExpiredFreeDb ? '<p><strong>Note:</strong> Your Render Environment Variables (or old config) still point to the expired <code>sql12832427</code> / <code>freesqldatabase.com</code> account.</p>' : '')
            . '<p><strong>How to fix on Render:</strong></p>'
            . '<ol>'
            . '<li>Create a free MySQL-compatible database (for example on <strong>TiDB Cloud Serverless</strong> or <strong>Aiven</strong>).</li>'
            . '<li>Open your <strong>Render Dashboard &rarr; cricket-points &rarr; Environment</strong>.</li>'
            . '<li>Set (or replace) <code>DB_HOST</code>, <code>DB_PORT</code>, <code>DB_NAME</code>, <code>DB_USER</code>, and <code>DB_PASS</code> (and <code>DB_SSL=true</code> if required by your DB host), or set <code>DATABASE_URL</code>.</li>'
            . '<li>Save changes &mdash; the database tables and default admin user will be created automatically on first load.</li>'
            . '</ol></div></body></html>';
        exit;
    });
}

function h(?string $v): string
{
    return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8');
}

function url_for(string $path): string
{
    $path = ltrim(str_replace('\\', '/', $path), '/');
    $base = rtrim(env('APP_WEB_BASE', DEFAULT_APP_WEB_BASE), '/');

    if ($base === '') {
        return $path;
    }

    return $base . '/' . $path;
}