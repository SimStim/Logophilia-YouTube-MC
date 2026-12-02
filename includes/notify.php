<?php

declare(strict_types=1);

/** POST a plain message to the configured Discord webhook. Null means success. */
function discord_webhook_post(array $config, string $content): ?string
{
    $webhook = (string) ($config['discord_webhook'] ?? '');
    if ($webhook === '') {
        return null;
    }

    $payload = json_encode([
        'content' => $content,
        'allowed_mentions' => ['parse' => []],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($payload === false) {
        return 'Could not encode Discord message';
    }

    $ch = curl_init($webhook);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_USERAGENT => 'YouTubeMC/1.0',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    $body = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false) {
        return 'Webhook request failed: ' . $error;
    }
    if ($status < 200 || $status >= 300) {
        return 'Webhook returned HTTP ' . $status . ': ' . substr($body, 0, 200);
    }
    return null;
}

/**
 * Announce newly discovered comments and give each a short reply code.
 * Mutates the store so the caller can persist the code -> comment-id map.
 * Returns null on success/skip, or an error string (logged, never fatal).
 */
function yt_notify_new_comments(array $config, array $newIds, JsonStore $store): ?string
{
    if (($config['discord_webhook'] ?? '') === '' || $newIds === []) {
        return null;
    }

    $codes = $store->data['meta']['reply_codes'] ?? [];
    if (!is_array($codes)) {
        $codes = [];
    }

    // Never announce the owner's own comments; the dashboard hides those too.
    $ownerChannel = (string) ($store->data['meta']['channel_id'] ?? '');
    if ($ownerChannel !== '') {
        $newIds = array_values(array_filter($newIds, static fn (string $id): bool =>
            ($store->data['comments'][$id]['author_channel_id'] ?? null) !== $ownerChannel));
        if ($newIds === []) {
            return null;
        }
    }

    $lines = [];
    $shown = 0;
    foreach ($newIds as $id) {
        if ($shown >= 10) {
            break;
        }
        $comment = $store->data['comments'][$id] ?? null;
        if (!is_array($comment) || empty($comment['is_top_level'])) {
            continue; // YouTube only allows replies to top-level comments.
        }

        $videoId = (string) ($comment['video_id'] ?? '');
        $title = (string) ($store->data['videos'][$videoId]['title'] ?? $videoId);
        $author = (string) ($comment['author'] ?? 'unknown');
        $text = preg_replace('/\s+/u', ' ', (string) ($comment['text'] ?? '')) ?? '';
        $text = function_exists('mb_substr') ? mb_substr($text, 0, 180) : substr($text, 0, 180);
        $link = $videoId !== '' && $id !== ''
            ? 'https://www.youtube.com/watch?v=' . rawurlencode($videoId) . '&lc=' . rawurlencode($id)
            : '';

        do {
            $code = strtoupper(bin2hex(random_bytes(3)));
        } while (isset($codes[$code]));
        $codes[$code] = $id;

        $lines[] = sprintf(
            "**%s** on *%s*\n%s\nReply code: `%s`%s",
            $author,
            $title,
            $text,
            $code,
            $link !== '' ? "\n<" . $link . ">" : ''
        );
        $shown++;
    }

    if ($lines === []) {
        return null;
    }

    $remaining = count($newIds) - $shown;
    if ($remaining > 0) {
        $lines[] = '_…and ' . $remaining . ' more new comments._';
    }

    $store->data['meta']['reply_codes'] = $codes;
    $content = "**New YouTube comments**\n\n" . implode("\n\n", $lines)
        . "\n\n_To reply: `reply <code> <message>` in this channel._";

    return discord_webhook_post($config, $content);
}
