<?php

declare(strict_types=1);

$config = require __DIR__ . '/includes/bootstrap.php';
yt_session_start();

function oauth_error_page(string $message): void
{
    http_response_code(400);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>Sign-in failed</title>';
    echo '<h1>Sign-in failed</h1><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
    echo '<p><a href="oauth.php">Try again</a></p>';
    exit;
}

if (!empty($_GET['error'])) {
    oauth_error_page('Google returned: ' . (string) $_GET['error']);
}

$state = (string) ($_GET['state'] ?? '');
$expected = (string) ($_SESSION['oauth_state'] ?? '');
if ($state === '' || $expected === '' || !hash_equals($expected, $state)) {
    oauth_error_page('Invalid state parameter. Please try signing in again.');
}
unset($_SESSION['oauth_state']);

$code = (string) ($_GET['code'] ?? '');
if ($code === '') {
    oauth_error_page('No authorization code received.');
}

try {
    $tokens = google_exchange_code($config, $code);
    $claims = google_verify_id_token($config, (string) ($tokens['id_token'] ?? ''));
    $email = (string) $claims['email'];

    if (!yt_email_allowed($config, $email)) {
        oauth_error_page('This Google account is not allowed to use the dashboard.');
    }

    google_store_tokens($config, $tokens);

    session_regenerate_id(true);
    $_SESSION['email'] = $email;

    $return = (string) ($_SESSION['login_return'] ?? 'index.php');
    unset($_SESSION['login_return']);
    if (!str_starts_with($return, '/youtube/')) {
        $return = 'index.php';
    }

    header('Location: ' . $return);
    exit;
} catch (Throwable $exception) {
    oauth_error_page($exception->getMessage());
}
