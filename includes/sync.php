<?php

declare(strict_types=1);

/** Merge the replies to one comment into the local snapshot. */
function yt_merge_thread_replies(array $config, JsonStore $store, string $commentId): void
{
    $accessToken = function_exists('google_access_token') ? google_access_token($config) : null;
    $authorized = $accessToken !== null
        && google_has_scope($config, 'https://www.googleapis.com/auth/youtube.force-ssl');

    try {
        $replies = yt_all_replies($config, $commentId, $authorized ? $accessToken : null);
    } catch (Throwable $exception) {
        return; // Snapshot update is best-effort; the daily sync will catch up.
    }

    foreach ($replies as $reply) {
        $parent = $store->data['comments'][$commentId] ?? null;
        $parsed = yt_parse_comment(
            $reply,
            (string) ($parent['thread_id'] ?? ''),
            (string) ($parent['video_id'] ?? ''),
            false,
            'published'
        );
        $store->upsertComment($parsed);
    }

    foreach ($store->data['comments'] as &$comment) {
        $comment['owner_replied'] = false;
    }
    unset($comment);

    $ownerChannel = (string) ($store->data['meta']['channel_id'] ?? '');
    foreach ($store->data['comments'] as $reply) {
        if ($reply['is_top_level'] || empty($reply['parent_id'])) {
            continue;
        }
        if ($ownerChannel === '' || ($reply['author_channel_id'] ?? null) !== $ownerChannel) {
            continue;
        }
        $parentId = $reply['parent_id'];
        if (isset($store->data['comments'][$parentId])) {
            $store->data['comments'][$parentId]['owner_replied'] = true;
        }
    }

    $store->save(false);
}

/**
 * Full comment-history sync, shared by the cron script and reply.php.
 *
 * With a valid Google authorization it also fetches held/spam comments and
 * the owner's like state. Without one it falls back to the public API key.
 *
 * @return array{threads:int,pages:int,new:int,total:int,authorized:bool,new_ids:list<string>,first_sync:bool}
 */
function yt_sync(array $config): array
{
    $accessToken = function_exists('google_access_token') ? google_access_token($config) : null;
    // A token granted without youtube.force-ssl cannot read held comments or
    // write replies. In that case fall back to the public API key.
    $authorized = $accessToken !== null
        && google_has_scope($config, 'https://www.googleapis.com/auth/youtube.force-ssl');
    if (!$authorized) {
        $accessToken = null;
    }

    $statuses = $config['moderation_statuses'] ?? ['published'];
    if (!$authorized) {
        $statuses = array_values(array_filter($statuses, static fn ($s): bool => $s === 'published'));
        if ($statuses === []) {
            $statuses = ['published'];
        }
    }

    $channelId = yt_resolve_channel_id($config);
    $store = new JsonStore($config['data_file']);
    $store->data['meta']['channel_id'] = $channelId;

    $firstSync = (int) ($store->data['meta']['sync_count'] ?? 0) === 0;
    $threadCount = 0;
    $pageCount = 0;
    $newComments = 0;
    $newIds = [];

    foreach ($statuses as $moderationStatus) {
        $pageToken = null;
        do {
            $params = [
                'part' => 'snippet,replies',
                'allThreadsRelatedToChannelId' => $channelId,
                'maxResults' => 100,
                'order' => 'time',
                'textFormat' => 'plainText',
                'moderationStatus' => $moderationStatus,
            ];
            if ($pageToken !== null) {
                $params['pageToken'] = $pageToken;
            }

            $response = yt_api_get($config, 'commentThreads', $params, $accessToken);
            $pageCount++;

            foreach ($response['items'] ?? [] as $thread) {
                $threadCount++;
                $threadId = (string) ($thread['id'] ?? '');
                $videoId = (string) ($thread['snippet']['videoId'] ?? '');

                $topLevel = $thread['snippet']['topLevelComment'] ?? null;
                if (!is_array($topLevel)) {
                    continue;
                }

                $comment = yt_parse_comment($topLevel, $threadId, $videoId, true, (string) $moderationStatus);
                $store->upsertComment($comment);
                if ($store->lastWasNew) {
                    $newComments++;
                    $newIds[] = $comment['id'];
                }

                $replies = $thread['replies']['comments'] ?? [];
                if ((int) ($thread['snippet']['totalReplyCount'] ?? 0) > count($replies)) {
                    $replies = yt_all_replies($config, (string) $topLevel['id'], $accessToken);
                }

                foreach ($replies as $reply) {
                    $parsed = yt_parse_comment($reply, $threadId, $videoId, false, (string) $moderationStatus);
                    $store->upsertComment($parsed);
                    if ($store->lastWasNew) {
                        $newComments++;
                        $newIds[] = $parsed['id'];
                    }
                }
            }

            $pageToken = $response['nextPageToken'] ?? null;
        } while ($pageToken !== null);
    }

    // Batch video titles (50 IDs per call).
    $missingVideoIds = [];
    foreach ($store->data['comments'] as $comment) {
        $id = $comment['video_id'] ?? '';
        if ($id !== '' && !isset($store->data['videos'][$id])) {
            $missingVideoIds[$id] = true;
        }
    }
    foreach (array_chunk(array_keys($missingVideoIds), 50) as $chunk) {
        $response = yt_api_get($config, 'videos', [
            'part' => 'snippet',
            'id' => implode(',', $chunk),
            'maxResults' => 50,
        ], $accessToken);
        foreach ($response['items'] ?? [] as $video) {
            $store->setVideo((string) $video['id'], [
                'title' => (string) ($video['snippet']['title'] ?? '(untitled)'),
                'published_at' => (string) ($video['snippet']['publishedAt'] ?? ''),
            ]);
        }
    }

    // Which top-level comments has the channel owner answered?
    foreach ($store->data['comments'] as &$comment) {
        $comment['owner_replied'] = false;
    }
    unset($comment);

    foreach ($store->data['comments'] as $reply) {
        if ($reply['is_top_level'] || empty($reply['parent_id'])) {
            continue;
        }
        if (($reply['author_channel_id'] ?? null) !== $channelId) {
            continue;
        }
        $parentId = $reply['parent_id'];
        if (isset($store->data['comments'][$parentId])) {
            $store->data['comments'][$parentId]['owner_replied'] = true;
        }
    }

    $store->save();

    return [
        'threads' => $threadCount,
        'pages' => $pageCount,
        'new' => $newComments,
        'total' => count($store->data['comments']),
        'authorized' => $authorized,
        'new_ids' => $newIds,
        'first_sync' => $firstSync,
    ];
}
