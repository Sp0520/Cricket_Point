<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/lib/oauth_helper.php';

$cfg = cp_oauth_config('google');
if (!$cfg['configured']) {
    header('Location: login.php?oauth_msg=' . urlencode('Google login is not configured yet. Set GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET in your environment variables.'));
    exit;
}

$state = bin2hex(random_bytes(24));
$_SESSION['oauth_state_google'] = $state;

$params = [
    'client_id' => $cfg['client_id'],
    'redirect_uri' => $cfg['redirect_uri'],
    'response_type' => 'code',
    'scope' => 'openid email profile',
    'state' => $state,
    'prompt' => 'select_account',
];

header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params));
exit;
