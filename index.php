<?php

declare(strict_types=1);

$config = require __DIR__ . '/includes/bootstrap.php';

require_login($config);

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function truncate(string $value, int $length = 400): string
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value) <= $length ? $value : mb_substr($value, 0, $length) . '…';
    }
    return strlen($value) <= $length ? $value : substr($value, 0, $length) . '…';
}

if (!is_file($config['data_file'])) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit("No data yet. Run sync.php once (see README.md).\n");
}

$store = new JsonStore($config['data_file']);
$comments = array_values($store->data['comments']);

// The snapshot's channel id marks "our own" comments, so any channel owner can
// use the dashboard without hard-coding a handle.
$channelId = (string) ($store->data['meta']['channel_id'] ?? '');
$isOwner = static fn (array $c): bool => $channelId !== '' && ($c['author_channel_id'] ?? null) === $channelId;

// The owner's direct replies, keyed by the comment they answer (latest wins),
// so the "answered" flag can show the reply text.
$ownerReplies = [];
foreach ($comments as $comment) {
    if (!empty($comment['is_top_level']) || !$isOwner($comment)) {
        continue;
    }
    $parentId = (string) ($comment['parent_id'] ?? '');
    if ($parentId === '') {
        continue;
    }
    if (!isset($ownerReplies[$parentId]) || strcmp((string) $comment['published_at'], (string) $ownerReplies[$parentId]['published_at']) > 0) {
        $ownerReplies[$parentId] = $comment;
    }
}

// Owner comments never appear in the feed or its counts.
$comments = array_values(array_filter($comments, static fn (array $c): bool => !$isOwner($c)));
usort($comments, static fn (array $a, array $b): int => strcmp($b['published_at'] ?? '', $a['published_at'] ?? ''));

$query = trim((string) ($_GET['q'] ?? ''));
$videoFilter = (string) ($_GET['video'] ?? '');
$state = (string) ($_GET['state'] ?? 'all');
$from = (string) ($_GET['from'] ?? '');
$to = (string) ($_GET['to'] ?? '');
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = max(10, (int) ($config['per_page'] ?? 100));

$videoOptions = $store->data['videos'];
foreach ($comments as $comment) {
    $id = $comment['video_id'] ?? '';
    if ($id !== '' && !isset($videoOptions[$id])) {
        $videoOptions[$id] = ['title' => '(title unavailable)'];
    }
}
uasort($videoOptions, static fn (array $a, array $b): int => strcmp($a['title'] ?? '', $b['title'] ?? ''));

$flash = yt_take_flash();
$loggedEmail = (string) ($_SESSION['email'] ?? '');
$csrf = yt_csrf_token();
$canReply = google_has_tokens($config)
    && google_has_scope($config, 'https://www.googleapis.com/auth/youtube.force-ssl');
$authProblem = $canReply && google_access_token($config) === null;

$lastVisit = $_COOKIE['yt_visit'] ?? null;
$newSinceVisit = 0;
if (is_string($lastVisit) && $lastVisit !== '') {
    foreach ($comments as $comment) {
        if (strcmp((string) ($comment['published_at'] ?? ''), (string) $lastVisit) > 0) {
            $newSinceVisit++;
        }
    }
}
// When comments arrived since the last visit, the landing view shows only those.
// Any explicit filter opts out, and a simple reload shows everything again
// (the visit cookie is bumped on every request, so on reload nothing is "new").
$explicitView = isset($_GET['q']) || isset($_GET['video']) || isset($_GET['state']) || isset($_GET['from']) || isset($_GET['to']);
$newOnly = $newSinceVisit > 0 && !$explicitView;
$scriptPath = (string) ($_SERVER['SCRIPT_NAME'] ?? '/youtube/index.php');
$cookiePath = str_replace('\\', '/', dirname($scriptPath));
if ($cookiePath === '' || $cookiePath === '.' || $cookiePath === '/') {
    $cookiePath = '/';
}
setcookie('yt_visit', gmdate('c'), [
    'expires' => time() + 30 * 86400,
    'path' => $cookiePath,
    'httponly' => true,
    'samesite' => 'Lax',
]);

$filtered = array_values(array_filter($comments, static function (array $c) use ($query, $videoFilter, $state, $from, $to, $videoOptions, $newOnly, $lastVisit): bool {
    if ($newOnly && strcmp((string) ($c['published_at'] ?? ''), (string) $lastVisit) <= 0) {
        return false;
    }
    $title = (string) ($videoOptions[$c['video_id'] ?? '']['title'] ?? '');
    if (
        $query !== ''
        && stripos((string) $c['text'], $query) === false
        && stripos((string) $c['author'], $query) === false
        && stripos($title, $query) === false
    ) {
        return false;
    }
    if ($videoFilter !== '' && ($c['video_id'] ?? '') !== $videoFilter) {
        return false;
    }
    if ($from !== '' && substr((string) $c['published_at'], 0, 10) < $from) {
        return false;
    }
    if ($to !== '' && substr((string) $c['published_at'], 0, 10) > $to) {
        return false;
    }

    return match ($state) {
        'unanswered' => !empty($c['is_top_level']) && empty($c['owner_replied']),
        'answered' => !empty($c['is_top_level']) && !empty($c['owner_replied']),
        'liked' => !empty($c['liked_by_owner']),
        'replies' => empty($c['is_top_level']),
        'held' => in_array($c['moderation_status'] ?? '', ['heldForReview', 'likelySpam'], true),
        default => true,
    };
}));

$totalFiltered = count($filtered);
$pages = max(1, (int) ceil($totalFiltered / $perPage));
$page = min($page, $pages);
$visible = array_slice($filtered, ($page - 1) * $perPage, $perPage);

$unansweredCount = count(array_filter($comments, static fn (array $c): bool => !empty($c['is_top_level']) && empty($c['owner_replied'])));
$likedCount = count(array_filter($comments, static fn (array $c): bool => !empty($c['liked_by_owner'])));
$lastSync = $store->data['meta']['last_sync'] ?? 'never';
$stale = $lastSync === 'never' || strtotime($lastSync) < time() - 2 * 86400;

$queryString = static function (int $targetPage) use ($query, $videoFilter, $state, $from, $to): string {
    return http_build_query(array_filter([
        'q' => $query,
        'video' => $videoFilter,
        'state' => $state,
        'from' => $from,
        'to' => $to,
        'page' => $targetPage,
    ], static fn ($v) => $v !== ''));
};
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>YouTube MC</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<header>
    <div class="brandbar"></div>
    <h1>YouTube MC</h1>
    <p class="subtitle">Comment management console — full channel history and replies</p>
    <?php if ($flash !== null): ?>
        <p class="flash"><?= h($flash) ?></p>
    <?php endif; ?>
    <p class="userbar">Signed in as <?= h($loggedEmail) ?> · <a href="logout.php">Sign out</a></p>
    <?php if ($authProblem): ?>
        <p class="warning">Google authorization has expired. Sign out and back in to refresh it.</p>
    <?php endif; ?>
    <p class="subtitle">
        <?= count($comments) ?> comments across <?= count($videoOptions) ?> videos
        · last sync: <time datetime="<?= h($lastSync) ?>"><?= h($lastSync) ?></time>
        <?php if ($newSinceVisit > 0): ?>
            · <strong class="new"><?= $newSinceVisit ?> new since your last visit<?= $newOnly ? ' — showing them below' : '' ?></strong>
        <?php endif; ?>
        <?php if ($stale): ?>
            · <strong class="warning">sync may be stale — check cron and the API token</strong>
        <?php endif; ?>
    </p>
    <p class="subtitle">
        <a href="?<?= h($queryString(1)) ?>">All: <?= count($comments) ?></a> ·
        <a href="?state=unanswered">Unanswered: <?= $unansweredCount ?></a> ·
        <a href="?state=liked">Liked by owner: <?= $likedCount ?></a>
    </p>
</header>

<form method="get" class="filters">
    <label>Search <input type="search" name="q" value="<?= h($query) ?>" placeholder="text or author"></label>
    <label>Video
        <select name="video">
            <option value="">All videos</option>
            <?php foreach ($videoOptions as $id => $info): ?>
                <option value="<?= h((string) $id) ?>" <?= $videoFilter === (string) $id ? 'selected' : '' ?>>
                    <?= h(truncate((string) ($info['title'] ?? $id), 80)) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>State
        <select name="state">
            <?php foreach (['all' => 'All', 'unanswered' => 'Unanswered', 'answered' => 'Answered', 'liked' => 'Liked by owner', 'replies' => 'Replies', 'held' => 'Held / spam'] as $key => $label): ?>
                <option value="<?= h($key) ?>" <?= $state === $key ? 'selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>From <input type="date" name="from" value="<?= h($from) ?>"></label>
    <label>To <input type="date" name="to" value="<?= h($to) ?>"></label>
    <button type="submit">Filter</button>
    <a class="reset" href="?">Reset</a>
</form>

<p class="count">
    <?= $totalFiltered ?> matching comments — page <?= $page ?> of <?= $pages ?>
    <?php if ($newOnly): ?>
        · showing the <?= $newSinceVisit ?> new since your last visit — <a href="?state=all">show all</a> (or press F5)
    <?php endif; ?>
</p>

<table>
    <thead>
    <tr>
        <th>When</th>
        <th>Video</th>
        <th>Author</th>
        <th>Comment</th>
        <th>Likes</th>
        <th>Flags</th>
        <th>Reply</th>
        <th>Link</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($visible as $comment): ?>
        <?php
        $videoId = (string) ($comment['video_id'] ?? '');
        $commentId = (string) ($comment['id'] ?? '');
        $title = $videoOptions[$videoId]['title'] ?? $videoId;
        $permalink = 'https://www.youtube.com/watch?v=' . rawurlencode($videoId) . '&lc=' . rawurlencode($commentId);
        $flags = [];
        if ($comment['moderation_status'] === 'heldForReview' || $comment['moderation_status'] === 'likelySpam') {
            $flags[] = '<span class="held">' . h((string) $comment['moderation_status']) . '</span>';
        }
        if (!empty($comment['liked_by_owner'])) {
            $flags[] = '<span class="liked">liked by you</span>';
        }
        if (!empty($comment['is_top_level'])) {
            $answered = !empty($comment['owner_replied']);
            $tooltip = '';
            if ($answered) {
                $replyText = trim((string) ($ownerReplies[$commentId]['text'] ?? ''));
                if ($replyText !== '') {
                    $tooltip = ' title="' . h(truncate($replyText)) . '"';
                }
            }
            $flags[] = '<span class="' . ($answered ? 'answered' : 'unanswered') . '"' . $tooltip . '>'
                . ($answered ? 'answered' : 'unanswered') . '</span>';
        }
        ?>
        <tr>
            <td class="date"><?= h(substr((string) $comment['published_at'], 0, 10)) ?></td>
            <td class="video" title="<?= h((string) $title) ?>"><?= h(truncate((string) $title, 45)) ?></td>
            <td class="author"><?= h((string) $comment['author']) ?></td>
            <td class="text" title="<?= h((string) $comment['text']) ?>"><?= nl2br(h(truncate((string) $comment['text']))) ?></td>
            <td class="likes"><?= (int) ($comment['like_count'] ?? 0) ?></td>
            <td class="flags"><?= implode(', ', $flags) ?></td>
            <td class="replycell">
                <?php if ($canReply && !empty($comment['is_top_level'])): ?>
                    <details>
                        <summary>Reply</summary>
                        <form method="post" action="reply.php">
                            <input type="hidden" name="comment_id" value="<?= h($commentId) ?>">
                            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                            <textarea name="text" maxlength="5000" required placeholder="Write a reply…"></textarea>
                            <button type="submit">Post reply</button>
                        </form>
                    </details>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($videoId !== '' && $commentId !== ''): ?>
                    <a href="<?= h($permalink) ?>" target="_blank" rel="noopener noreferrer">open ↗</a>
                <?php else: ?>
                    —
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<nav class="pagination">
    <?php if ($page > 1): ?>
        <a href="?<?= h($queryString($page - 1)) ?>">← previous</a>
    <?php endif; ?>
    <span>page <?= $page ?> / <?= $pages ?></span>
    <?php if ($page < $pages): ?>
        <a href="?<?= h($queryString($page + 1)) ?>">next →</a>
    <?php endif; ?>
</nav>
</body>
</html>
