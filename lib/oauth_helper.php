<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../database/cricket_db.php';

/**
 * Shared helpers for Username login and Google / Facebook OAuth 2.0.
 */

function cp_oauth_base_url(): string
{
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $scheme = $isHttps ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $basePath = defined('DEFAULT_APP_WEB_BASE') ? (string)DEFAULT_APP_WEB_BASE : '';
    $envBase = env('APP_WEB_BASE', $basePath);
    $path = rtrim((string)$envBase, '/');
    return $scheme . '://' . $host . ($path !== '' ? $path : '');
}

function cp_oauth_config(string $provider): array
{
    $base = cp_oauth_base_url();
    if ($provider === 'google') {
        $clientId = trim((string)env('GOOGLE_CLIENT_ID', ''));
        $clientSecret = trim((string)env('GOOGLE_CLIENT_SECRET', ''));
        $redirect = trim((string)env('GOOGLE_REDIRECT_URI', ''));
        if ($redirect === '') {
            $redirect = $base . '/oauth_callback.php?provider=google';
        }
        return [
            'configured' => ($clientId !== '' && $clientSecret !== ''),
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri' => $redirect,
        ];
    }

    if ($provider === 'facebook') {
        $appId = trim((string)env('FACEBOOK_APP_ID', ''));
        $appSecret = trim((string)env('FACEBOOK_APP_SECRET', ''));
        $redirect = trim((string)env('FACEBOOK_REDIRECT_URI', ''));
        if ($redirect === '') {
            $redirect = $base . '/oauth_callback.php?provider=facebook';
        }
        return [
            'configured' => ($appId !== '' && $appSecret !== ''),
            'client_id' => $appId,
            'client_secret' => $appSecret,
            'redirect_uri' => $redirect,
        ];
    }

    return ['configured' => false, 'client_id' => '', 'client_secret' => '', 'redirect_uri' => ''];
}

function cp_oauth_ensure_columns(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    $existingCols = [];
    try {
        $st = $pdo->query('SHOW COLUMNS FROM `users`');
        if ($st) {
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $colName) {
                $existingCols[strtolower((string)$colName)] = true;
            }
        }
    } catch (Throwable $e) {
        // Fallback: try individual ALTER TABLE calls below
    }

    $columnSql = [
        'username' => 'ALTER TABLE `users` ADD COLUMN `username` VARCHAR(60) NULL',
        'google_id' => 'ALTER TABLE `users` ADD COLUMN `google_id` VARCHAR(120) NULL',
        'facebook_id' => 'ALTER TABLE `users` ADD COLUMN `facebook_id` VARCHAR(120) NULL',
        'auth_provider' => "ALTER TABLE `users` ADD COLUMN `auth_provider` ENUM('local','google','facebook') NOT NULL DEFAULT 'local'",
    ];

    foreach ($columnSql as $col => $sql) {
        if (!isset($existingCols[$col])) {
            try {
                $pdo->exec($sql);
                $existingCols[$col] = true;
            } catch (Throwable $e) {
                $msg = $e->getMessage();
                // Ignore duplicate column race condition (MySQL/TiDB 1060)
                if (stripos($msg, 'Duplicate column') === false && stripos($msg, '1060') === false) {
                    $checked = false;
                    throw new RuntimeException("Could not add missing users.{$col} column: {$msg}", 0, $e);
                }
                $existingCols[$col] = true;
            }
        }
    }

    $existingIndexes = [];
    try {
        $stIdx = $pdo->query('SHOW INDEX FROM `users`');
        if ($stIdx) {
            foreach ($stIdx->fetchAll(PDO::FETCH_ASSOC) as $idxRow) {
                $keyName = strtolower((string)($idxRow['Key_name'] ?? ''));
                if ($keyName !== '') {
                    $existingIndexes[$keyName] = true;
                }
            }
        }
    } catch (Throwable $e) {
        return;
    }

    $indexSql = [
        'uq_users_username' => 'ALTER TABLE `users` ADD UNIQUE KEY `uq_users_username` (`username`)',
        'uq_users_google_id' => 'ALTER TABLE `users` ADD UNIQUE KEY `uq_users_google_id` (`google_id`)',
        'uq_users_facebook_id' => 'ALTER TABLE `users` ADD UNIQUE KEY `uq_users_facebook_id` (`facebook_id`)',
    ];

    foreach ($indexSql as $idxName => $sql) {
        if (!isset($existingIndexes[$idxName])) {
            try {
                $pdo->exec($sql);
            } catch (Throwable $e) {
                // Non-fatal if index already exists or provider limits index creation
            }
        }
    }
}

function cp_oauth_http(string $url, string $method = 'GET', array $postFields = [], array $headers = []): ?array
{
    if (!function_exists('curl_init')) {
        return null;
    }
    $ch = curl_init($url);
    if ($ch === false) {
        return null;
    }
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    if ($headers) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($body) || $body === '' || $status >= 400) {
        return null;
    }
    $decoded = json_decode($body, true);
    return is_array($decoded) ? $decoded : null;
}

function cp_generate_unique_username(PDO $pdo, string $seed): string
{
    $clean = strtolower(preg_replace('/[^a-zA-Z0-9._-]+/', '', $seed) ?? 'player');
    $clean = trim($clean, '._-');
    if (strlen($clean) < 3) {
        $clean = 'player';
    }
    $base = substr($clean, 0, 24);
    $candidate = $base;
    $st = $pdo->prepare('SELECT id FROM users WHERE username = :u LIMIT 1');
    for ($i = 0; $i < 20; $i++) {
        $st->execute([':u' => $candidate]);
        if (!$st->fetch()) {
            return $candidate;
        }
        $candidate = $base . random_int(10, 9999);
    }
    return $base . bin2hex(random_bytes(3));
}

function cp_oauth_find_or_create_user(
    PDO $pdo,
    string $provider,
    string $providerId,
    string $email,
    string $name,
    string $avatarUrl = ''
): array {
    cp_oauth_ensure_columns($pdo);
    $col = $provider === 'facebook' ? 'facebook_id' : 'google_id';
    $emailNorm = strtolower(trim($email));
    $displayName = trim($name) !== '' ? trim($name) : ($emailNorm !== '' ? explode('@', $emailNorm)[0] : 'Player');

    // 1. Existing user linked by provider ID
    $st = $pdo->prepare("SELECT * FROM users WHERE {$col} = :pid LIMIT 1");
    $st->execute([':pid' => $providerId]);
    $u = $st->fetch();
    if ($u) {
        return $u;
    }

    // 2. Link existing account by matching email (preserves existing role!)
    if ($emailNorm !== '') {
        $st = $pdo->prepare('SELECT * FROM users WHERE email = :e LIMIT 1');
        $st->execute([':e' => $emailNorm]);
        $u = $st->fetch();
        if ($u) {
            $pdo->prepare("UPDATE users SET {$col} = :pid WHERE id = :id")
                ->execute([':pid' => $providerId, ':id' => (int)$u['id']]);
            $u[$col] = $providerId;
            return $u;
        }
    }

    // 3. Create new player + user account
    $pdo->beginTransaction();
    try {
        $stP = $pdo->prepare('INSERT INTO players (full_name, photo_path) VALUES (:n, :p)');
        $safePhoto = ($avatarUrl !== '' && preg_match('#^https://#i', $avatarUrl)) ? substr($avatarUrl, 0, 255) : null;
        $stP->execute([':n' => substr($displayName, 0, 160), ':p' => $safePhoto]);
        $playerId = (int)$pdo->lastInsertId();

        $username = cp_generate_unique_username($pdo, $emailNorm !== '' ? explode('@', $emailNorm)[0] : $displayName);
        $randomHash = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);

        $stU = $pdo->prepare("
            INSERT INTO users (name, username, email, password_hash, role, player_id, {$col}, auth_provider)
            VALUES (:n, :u, :e, :h, 'player', :pid, :oid, :ap)
        ");
        $stU->execute([
            ':n' => substr($displayName, 0, 120),
            ':u' => $username,
            ':e' => $emailNorm !== '' ? $emailNorm : null,
            ':h' => $randomHash,
            ':pid' => $playerId,
            ':oid' => $providerId,
            ':ap' => $provider,
        ]);
        $userId = (int)$pdo->lastInsertId();
        $pdo->commit();

        $stGet = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
        $stGet->execute([':id' => $userId]);
        return $stGet->fetch() ?: [
            'id' => $userId,
            'name' => $displayName,
            'username' => $username,
            'email' => $emailNorm,
            'phone' => null,
            'role' => 'player',
            'player_id' => $playerId,
            'is_paid_member' => false,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function cp_redirect_after_login(array $u): void
{
    if (($u['role'] ?? '') === 'admin') {
        header('Location: admin.php');
        exit;
    }
    if (($u['role'] ?? '') === 'organizer') {
        header('Location: organizer_dashboard.php');
        exit;
    }
    if (!empty($u['player_id'])) {
        header('Location: player.php?id=' . (int)$u['player_id']);
        exit;
    }
    header('Location: index.php');
    exit;
}
