<?php

declare(strict_types=1);

/** Call the Discord REST API with a bot token. */
function discord_bot_request(array $config, string $method, string $endpoint, ?array $body = null): array
{
    $token = (string) ($config['discord_bot_token'] ?? '');
    if ($token === '') {
        throw new RuntimeException('discord_bot_token is empty');
    }

    $headers = [
        'Authorization: Bot ' . $token,
        'Accept: application/json',
        'User-Agent: YouTubeMC/1.0',
    ];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_HTTPHEADER => $headers,
    ];
    if ($method === 'POST') {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = json_encode($body ?? [], JSON_UNESCAPED_UNICODE);
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_HTTPHEADER] = $headers;
    }

    $ch = curl_init('https://discord.com/api/v10' . $endpoint);
    curl_setopt_array($ch, $options);
    $response = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false) {
        throw new RuntimeException('Discord request failed: ' . $error);
    }
    $decoded = json_decode($response, true);
    if ($status < 200 || $status >= 300) {
        $message = is_array($decoded) ? ($decoded['message'] ?? 'unknown') : substr($response, 0, 200);
        throw new RuntimeException("Discord HTTP $status: $message");
    }
    return is_array($decoded) ? $decoded : [];
}

/**
 * Look for "reply <code> <message>" commands from allowed users and execute them.
 * Returns a list of human-readable results (empty when nothing happened or when
 * the bot is not configured).
 */
function discord_poll_commands(array $config, JsonStore $store): array
{
    $results = [];
    $token = (string) ($config['discord_bot_token'] ?? '');
    $channel = (string) ($config['discord_channel_id'] ?? '');
    $allowed = $config['discord_allowed_users'] ?? [];
    if ($token === '' || $channel === '' || !is_array($allowed) || $allowed === []) {
        return $results;
    }

    $last = (string) ($store->data['meta']['discord_last_message_id'] ?? '');
    $query = ['limit' => 50];
    if ($last !== '') {
        $query['after'] = $last;
    }

    try {
        $messages = discord_bot_request(
            $config,
            'GET',
            '/channels/' . rawurlencode($channel) . '/messages?' . http_build_query($query)
        );
    } catch (Throwable $exception) {
        return ['Discord poll failed: ' . $exception->getMessage()];
    }

    $maxId = $last;
    foreach ($messages as $message) {
        if (!is_array($message)) {
            continue;
        }
        $id = (string) ($message['id'] ?? '');
        if ($id === '' || ($last !== '' && strcmp($id, $last) <= 0)) {
            continue;
        }
        if (strcmp($id, $maxId) > 0) {
            $maxId = $id;
        }

        if (!empty($message['author']['bot'])) {
            continue; // Ignore webhook/bot messages.
        }
        $authorId = (string) ($message['author']['id'] ?? '');
        if (!in_array($authorId, array_map('strval', $allowed), true)) {
            continue;
        }

        $content = trim((string) ($message['content'] ?? ''));
        if (!preg_match('/^reply\s+([a-zA-Z0-9]{4,12})\s+(.+)$/us', $content, $matches)) {
            continue;
        }

        $code = strtoupper($matches[1]);
        $text = trim($matches[2]);
        $commentId = (string) ($store->data['meta']['reply_codes'][$code] ?? '');
        if ($commentId === '' || $text === '') {
            discord_webhook_post($config, '⚠️ Unknown reply code `' . $code . '`. Check the notification.');
            $results[] = 'Unknown code ' . $code;
            $store->data['meta']['discord_last_message_id'] = $id;
            $store->save(false);
            continue;
        }

        try {
            yt_api_authorized(
                $config,
                'comments',
                ['part' => 'snippet'],
                'POST',
                ['snippet' => ['textOriginal' => $text, 'parentId' => $commentId]]
            );
            unset($store->data['meta']['reply_codes'][$code]);
            yt_merge_thread_replies($config, $store, $commentId);
            discord_webhook_post($config, '✅ Replied to code `' . $code . '`: ' . $text);
            $results[] = 'Reply sent for ' . $code;
        } catch (Throwable $exception) {
            discord_webhook_post($config, '❌ Reply failed for `' . $code . '`: ' . $exception->getMessage());
            $results[] = 'Reply failed for ' . $code . ': ' . $exception->getMessage();
        }

        // Advance after each command so a crash cannot replay it.
        $store->data['meta']['discord_last_message_id'] = $id;
        $store->save(false);
    }

    if ($maxId !== $last && $maxId !== '') {
        $store->data['meta']['discord_last_message_id'] = $maxId;
        $store->save(false);
    }

    return $results;
}
