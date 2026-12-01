<?php

declare(strict_types=1);

return [
    // YouTube Data API key from Google Cloud Console.
    // Restrict it to "YouTube Data API v3" and your server's IP address.
    'api_key' => '',

    // Easiest: set your handle, e.g. '@YourChannel'. The first sync resolves the
    // UC... channel id and stores it in the snapshot.
    'channel_handle' => '',

    // Optional: paste the channel id directly (UC...). Takes precedence over
    // channel_handle. Find it in Studio > Settings > Channel > Advanced.
    'channel_id' => '',

    // Snapshot and log. The directory must be writable by the user running
    // sync.php. Keep this outside public_html if you can;
    // an .htaccess denial is included as a fallback.
    'data_file' => __DIR__ . '/data/comments.json',
    'log_file'  => __DIR__ . '/data/sync.log',

    // Timezone used when rendering dates in the dashboard.
    'timezone' => 'UTC',

    // Google OAuth client (Web application) from the same Cloud project.
    'oauth_client_id' => '',
    'oauth_client_secret' => '',
    'oauth_redirect_uri' => 'https://www.logophilia.eu/youtube/oauth2callback.php',
    'oauth_scopes' => [
        'openid',
        'email',
        'profile',
        'https://www.googleapis.com/auth/youtube.force-ssl',
    ],

    // Only these Google accounts may sign in to the dashboard.
    'allowed_emails' => [],

    // Refresh token storage. Keep outside the web root if you prefer; the
    // file is written with mode 0600.
    'token_file' => __DIR__ . '/data/tokens.json',

    // Moderation states to fetch. An API key can only read 'published'.
    // Add 'heldForReview' and 'likelySpam' once OAuth is configured.
    'moderation_statuses' => ['published'],

    // Comments per dashboard page.
    'per_page' => 100,

    // Discord webhook URL for new-comment alerts. Leave empty to disable.
    // Create it in Discord: server > channel > Settings > Integrations > Webhooks.
    'discord_webhook' => '',

    // Optional: a bot that reads "reply <code> <message>" commands in the
    // channel. Needs Message Content Intent and read/send permissions.
    'discord_bot_token' => '',
    'discord_channel_id' => '',
    'discord_allowed_users' => [], // Discord user IDs allowed to issue replies
];
