<?php

declare(strict_types=1);

$config = require __DIR__ . '/includes/bootstrap.php';
yt_session_start();

if (empty($config['oauth_client_id'])) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit("OAuth is not configured: set oauth_client_id and oauth_client_secret in config.php.\n");
}

$state = bin2hex(random_bytes(32));
$_SESSION['oauth_state'] = $state;

header('Location: ' . google_auth_url($config, $state));
exit;
