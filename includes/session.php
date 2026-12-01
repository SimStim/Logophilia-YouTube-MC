<?php

declare(strict_types=1);

/** Session helpers shared by the login flow, the dashboard and reply.php. */

function yt_session_start(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/youtube',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

function yt_email_allowed(array $config, string $email): bool
{
    foreach ($config['allowed_emails'] ?? [] as $allowed) {
        if (is_string($allowed) && strcasecmp($allowed, $email) === 0) {
            return true;
        }
    }
    return false;
}

function require_login(array $config): void
{
    yt_session_start();

    $email = (string) ($_SESSION['email'] ?? '');
    if ($email === '' || !yt_email_allowed($config, $email)) {
        unset($_SESSION['email']);
        $_SESSION['login_return'] = $_SERVER['REQUEST_URI'] ?? 'index.php';
        header('Location: oauth.php');
        exit;
    }
}

function yt_csrf_token(): string
{
    yt_session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['csrf'];
}

function yt_check_csrf(string $token): bool
{
    yt_session_start();
    $expected = (string) ($_SESSION['csrf'] ?? '');
    return $expected !== '' && hash_equals($expected, $token);
}

function yt_flash(string $message): void
{
    yt_session_start();
    $_SESSION['flash'] = $message;
}

function yt_take_flash(): ?string
{
    yt_session_start();
    $message = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $message === null ? null : (string) $message;
}
