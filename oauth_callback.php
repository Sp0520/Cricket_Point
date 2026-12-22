<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/lib/oauth_helper.php';

$provider = strtolower(trim((string)($_GET['provider'] ?? '')));
if (!in_array($provider, ['google', 'facebook'], true)) {
    header('Location: login.php?oauth_error=' . urlencode('Invalid sign-in provider.'));
    exit;
}

if (!empty($_GET['error'])) {
    header('Location: login.php?oauth_error=' . urlencode('Sign-in was cancelled.'));
    exit;
}

$code = trim((string)($_GET['code'] ?? ''));
$state = (string)($_GET['state'] ?? '');
$sessionKey = 'oauth_state_' . $provider;
$expectedState = (string)($_SESSION[$sessionKey] ?? '');
unset($_SESSION[$sessionKey]);

if ($code === '' || $expectedState === '' || !hash_equals($expectedState, $state)) {
    header('Location: login.php?oauth_error=' . urlencode('Security check failed. Please try signing in again.'));
    exit;
}

$cfg = cp_oauth_config($provider);
if (!$cfg['configured']) {
    header('Location: login.php?oauth_msg=' . urlencode(ucfirst($provider) . ' login is not configured on this server.'));
    exit;
}

try {
    $providerId = '';
    $email = '';
    $name = '';
    $avatar = '';

    if ($provider === 'google') {
        $tokenResp = cp_oauth_http('https://oauth2.googleapis.com/token', 'POST', [
            'code' => $code,
            'client_id' => $cfg['client_id'],
            'client_secret' => $cfg['client_secret'],
            'redirect_uri' => $cfg['redirect_uri'],
            'grant_type' => 'authorization_code',
        ]);
        $accessToken = (string)($tokenResp['access_token'] ?? '');
        if ($accessToken === '') {
            throw new RuntimeException('Failed to authenticate with Google.');
        }
        $profile = cp_oauth_http('https://openidconnect.googleapis.com/v1/userinfo', 'GET', [], [
            'Authorization: Bearer ' . $accessToken,
        ]);
        $providerId = trim((string)($profile['sub'] ?? ''));
        $email = trim((string)($profile['email'] ?? ''));
        $name = trim((string)($profile['name'] ?? ''));
        $avatar = trim((string)($profile['picture'] ?? ''));
    } else {
        $tokenUrl = 'https://graph.facebook.com/v19.0/oauth/access_token?' . http_build_query([
            'client_id' => $cfg['client_id'],
            'client_secret' => $cfg['client_secret'],
            'redirect_uri' => $cfg['redirect_uri'],
            'code' => $code,
        ]);
        $tokenResp = cp_oauth_http($tokenUrl, 'GET');
        $accessToken = (string)($tokenResp['access_token'] ?? '');
        if ($accessToken === '') {
            throw new RuntimeException('Failed to authenticate with Facebook.');
        }
        $profileUrl = 'https://graph.facebook.com/v19.0/me?' . http_build_query([
            'fields' => 'id,name,email,picture.type(large)',
            'access_token' => $accessToken,
        ]);
        $profile = cp_oauth_http($profileUrl, 'GET');
        $providerId = trim((string)($profile['id'] ?? ''));
        $email = trim((string)($profile['email'] ?? ''));
        $name = trim((string)($profile['name'] ?? ''));
        $avatar = trim((string)($profile['picture']['data']['url'] ?? ''));
    }

    if ($providerId === '') {
        throw new RuntimeException('Could not read account profile from ' . ucfirst($provider) . '.');
    }

    $pdo = db();
    $u = cp_oauth_find_or_create_user($pdo, $provider, $providerId, $email, $name, $avatar);
    session_regenerate_id(true);
    login_user($u);
    cp_redirect_after_login($u);
} catch (Throwable $e) {
    header('Location: login.php?oauth_error=' . urlencode($e->getMessage()));
    exit;
}
