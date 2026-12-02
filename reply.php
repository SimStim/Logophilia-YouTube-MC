<?php

declare(strict_types=1);

$config = require __DIR__ . '/includes/bootstrap.php';

require_login($config);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit("Method not allowed.\n");
}

if (!yt_check_csrf((string) ($_POST['csrf'] ?? ''))) {
    http_response_code(403);
    exit('Invalid CSRF token.');
}

$commentId = (string) ($_POST['comment_id'] ?? '');
$text = trim((string) ($_POST['text'] ?? ''));

if ($commentId === '' || $text === '' || strlen($text) > 5000) {
    yt_flash('Reply was empty or too long (maximum 5000 characters).');
    header('Location: index.php');
    exit;
}

if (!google_has_scope($config, 'https://www.googleapis.com/auth/youtube.force-ssl')) {
    yt_flash('Google did not grant the YouTube permission. Enable youtube.force-ssl in the consent screen, then sign out and back in.');
    header('Location: index.php');
    exit;
}

try {
    yt_api_authorized(
        $config,
        'comments',
        ['part' => 'snippet'],
        'POST',
        ['snippet' => ['textOriginal' => $text, 'parentId' => $commentId]]
    );
    yt_merge_thread_replies($config, new JsonStore($config['data_file']), $commentId);
    yt_flash('Reply posted and the snapshot was refreshed.');
} catch (Throwable $exception) {
    yt_flash('Could not post reply: ' . $exception->getMessage());
}

header('Location: index.php');
exit;
