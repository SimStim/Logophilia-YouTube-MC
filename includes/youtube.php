<?php

declare(strict_types=1);

/** Make one GET request to the YouTube Data API v3 and decode the response. */
function yt_api_get(array $config, string $resource, array $params, ?string $accessToken = null): array
{
    $headers = ['Accept: application/json'];
    if ($accessToken !== null && $accessToken !== '') {
        $headers[] = 'Authorization: Bearer ' . $accessToken;
    } else {
        if (($config['api_key'] ?? '') === '') {
            throw new RuntimeException('api_key is empty in config.php');
        }
        $params['key'] = $config['api_key'];
    }
    $url = 'https://www.googleapis.com/youtube/v3/' . $resource . '?' . http_build_query($params);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 10,
        // The API key is IP-restricted to the server's IPv4 address.
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_USERAGENT => 'YouTubeMC/1.0',
        CURLOPT_HTTPHEADER => $headers,
    ]);

    $body = curl_exec($ch);
    $curlError = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false) {
        throw new RuntimeException('cURL failed: ' . $curlError);
    }

    $data = json_decode($body, true);
    if (!is_array($data)) {
        throw new RuntimeException("Invalid API response (HTTP $status): " . substr($body, 0, 300));
    }

    if ($status >= 400 || isset($data['error'])) {
        $message = $data['error']['message'] ?? ($data['error']['errors'][0]['reason'] ?? 'unknown error');
        throw new RuntimeException("YouTube API HTTP $status: $message");
    }

    return $data;
}

/** Resolve the UC... channel id from the configured @handle. */
function yt_resolve_channel_id(array $config): string
{
    if (!empty($config['channel_id'])) {
        return $config['channel_id'];
    }
    if (empty($config['channel_handle'])) {
        throw new RuntimeException('Set either channel_id or channel_handle in config.php');
    }

    $response = yt_api_get($config, 'channels', [
        'part' => 'id',
        'forHandle' => ltrim($config['channel_handle'], '@'),
    ]);

    if (empty($response['items'][0]['id'])) {
        throw new RuntimeException('No channel found for handle ' . $config['channel_handle']);
    }

    return $response['items'][0]['id'];
}

/** Normalise one comment resource into our snapshot format. */
function yt_parse_comment(array $comment, string $threadId, string $videoId, bool $topLevel, string $moderationStatus): array
{
    $snippet = $comment['snippet'] ?? [];

    return [
        'id' => (string) ($comment['id'] ?? ''),
        'thread_id' => $threadId,
        'video_id' => $videoId,
        'parent_id' => $snippet['parentId'] ?? null,
        'author' => (string) ($snippet['authorDisplayName'] ?? '(deleted)'),
        'author_channel_id' => $snippet['authorChannelId']['value'] ?? null,
        'text' => (string) ($snippet['textDisplay'] ?? ''),
        'published_at' => (string) ($snippet['publishedAt'] ?? ''),
        'updated_at' => (string) ($snippet['updatedAt'] ?? ''),
        'like_count' => (int) ($snippet['likeCount'] ?? 0),
        'viewer_rating' => $snippet['viewerRating'] ?? 'none',
        'moderation_status' => $snippet['moderationStatus'] ?? $moderationStatus,
        'is_top_level' => $topLevel,
        'owner_replied' => false,
        'liked_by_owner' => ($snippet['viewerRating'] ?? 'none') === 'like',
        'last_seen' => gmdate('c'),
    ];
}

/** Fetch every reply to a comment (a thread's replies array is only a subset). */
function yt_all_replies(array $config, string $parentId, ?string $accessToken = null): array
{
    $replies = [];
    $pageToken = null;

    do {
        $params = [
            'part' => 'snippet',
            'parentId' => $parentId,
            'maxResults' => 100,
            'textFormat' => 'plainText',
        ];
        if ($pageToken !== null) {
            $params['pageToken'] = $pageToken;
        }

        $response = yt_api_get($config, 'comments', $params, $accessToken);
        foreach ($response['items'] ?? [] as $item) {
            $replies[] = $item;
        }
        $pageToken = $response['nextPageToken'] ?? null;
    } while ($pageToken !== null);

    return $replies;
}
