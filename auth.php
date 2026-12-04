<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
send_security_headers();
start_session();

$action = (string) ($_GET['a'] ?? 'login');

function auth_fail(string $msg): never
{
    flash($msg, 'err');
    redirect('index.php');
}

if ($action === 'logout') {
    require_csrf();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'] ?? '', (bool) $p['secure'], true);
    }
    session_destroy();
    start_session();
    flash('You are signed out.');
    redirect('index.php');
}

$clientId = setting('google_client_id');
$secret   = setting('google_client_secret');
if ($clientId === '' || $secret === '') {
    auth_fail('Google sign-in is not set up yet. The site owner must add the Google keys in Admin > Settings.');
}
$redirectUri = app_url() . '/auth.php?a=callback';

if ($action === 'login') {
    $state    = bin2hex(random_bytes(16));
    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    $_SESSION['oauth_state']    = $state;
    $_SESSION['oauth_verifier'] = $verifier;
    $_SESSION['oauth_time']     = now();
    redirect('https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id'             => $clientId,
        'redirect_uri'          => $redirectUri,
        'response_type'         => 'code',
        'scope'                 => 'openid email profile',
        'state'                 => $state,
        'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        'prompt'                => 'select_account',
    ]));
}

if ($action === 'callback') {
    $state = (string) ($_GET['state'] ?? '');
    $good  = (string) ($_SESSION['oauth_state'] ?? '');
    $verifier = (string) ($_SESSION['oauth_verifier'] ?? '');
    $started  = (int) ($_SESSION['oauth_time'] ?? 0);
    unset($_SESSION['oauth_state'], $_SESSION['oauth_verifier'], $_SESSION['oauth_time']);

    if (isset($_GET['error'])) {
        auth_fail('Sign-in was canceled.');
    }
    if ($good === '' || !hash_equals($good, $state) || now() - $started > 900 || empty($_GET['code'])) {
        auth_fail('Sign-in failed. Please try again.');
    }

    $tok = http_json('POST', 'https://oauth2.googleapis.com/token', [], [
        'code'          => (string) $_GET['code'],
        'client_id'     => $clientId,
        'client_secret' => $secret,
        'redirect_uri'  => $redirectUri,
        'grant_type'    => 'authorization_code',
        'code_verifier' => $verifier,
    ]);
    $access = (string) ($tok['data']['access_token'] ?? '');
    if ($tok['code'] !== 200 || $access === '') {
        log_line('google token failed: HTTP ' . $tok['code']);
        auth_fail('Google did not accept the sign-in. Please try again.');
    }
    $info = http_json('GET', 'https://openidconnect.googleapis.com/v1/userinfo', ['Authorization: Bearer ' . $access]);
    $d = $info['data'];
    if ($info['code'] !== 200 || empty($d['sub']) || empty($d['email']) || empty($d['email_verified'])) {
        auth_fail('Your Google email must be verified to sign in.');
    }

    $user = upsert_google_user($d);
    if ((int) $user['is_blocked']) {
        auth_fail('This account is blocked.');
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int) $user['id'];
    redirect('app.php');
}

http_response_code(404);
echo 'Not found';
