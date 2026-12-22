<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/lib/oauth_helper.php';

$cfg = cp_oauth_config('facebook');
if (!$cfg['configured']) {
    header('Location: login.php?oauth_msg=' . urlencode('Facebook login is not configured yet. Set FACEBOOK_APP_ID and FACEBOOK_APP_SECRET in your environment variables.'));
    exit;
}

$state = bin2hex(random_bytes(24));
$_SESSION['oauth_state_facebook'] = $state;

$params = [
    'client_id' => $cfg['client_id'],
    'redirect_uri' => $cfg['redirect_uri'],
    'response_type' => 'code',
    'scope' => 'email,public_profile',
    'state' => $state,
];

header('Location: https://www.facebook.com/v19.0/dialog/oauth?' . http_build_query($params));
exit;
