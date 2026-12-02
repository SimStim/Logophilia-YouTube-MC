# YouTube MC (comment management console)

Browse the complete comment history of one channel, and reply to comments directly.
PHP 8.x, no Composer dependencies, no database extension — the snapshot is a JSON file.

## 1. Google Cloud: API key

1. In <https://console.cloud.google.com/>, create/select a project.
2. **APIs & Services → Library** → enable **YouTube Data API v3**.
3. **Credentials → Create credentials → API key**.
4. Restrict it to the YouTube Data API v3 and, under **Application restrictions**,
   **IP addresses** with your server's IPv4 address.

   The server may also have IPv6; an IPv4-only key can produce `403 Permission denied on the
   service` if a client connects over IPv6. `includes/youtube.php` forces IPv4.

## 2. Google Cloud: OAuth client (for login + replies)

1. **OAuth consent screen**: External, publishing status **Testing**, add your Google
   account as a **Test user**. Add scopes `openid`, `email`, `profile` and
   `https://www.googleapis.com/auth/youtube.force-ssl` (last one is sensitive, but no
   verification is needed while in Testing).
   The `youtube.force-ssl` scope **must** be added under **Data access** — otherwise
   Google silently grants only `openid/email/profile`, and replies plus held-comment
   reads fail with `insufficient authentication scopes`.
2. **Credentials → Create credentials → OAuth client ID → Web application**.
3. Authorized redirect URI, exactly:
   `https://www.logophilia.eu/youtube/oauth2callback.php`
4. Copy the client ID and client secret into `config.php`.

The same OAuth client does two jobs: Google Sign-In for the dashboard, and the off-line
authorization that lets the cron job and `reply.php` call the YouTube API as the channel
owner.

> Note: in Testing status Google expires refresh tokens after **7 days**. Each sign-in
> uses `prompt=consent`, which issues a fresh refresh token, so simply signing in at
> least weekly keeps everything alive. The dashboard shows a warning if authorization
> has expired; sign out and back in to refresh it.

## 3. Configure

```sh
cd /path/to/webroot/youtube
cp config.example.php config.php
chmod 600 config.php
```

Set in `config.php`:

- `api_key` — from step 1.
- `channel_handle` — e.g. `@LogophiliaEU` (first sync resolves the `UC...` id), or
  `channel_id` directly.
- `oauth_client_id`, `oauth_client_secret` — from step 2.
- `allowed_emails` — your Google account email address(es), e.g. `['you@gmail.com']`.
- `timezone` — e.g. `Europe/Amsterdam`.
- `moderation_statuses` — `['published', 'heldForReview', 'likelySpam']` when OAuth is
  active; only `published` is possible with the key alone.

## 4. Deploy and schedule

```sh
scp -4 -r software/youtube/. user@your-server:/home/user/public_html/youtube/
chown -R user:user /home/user/public_html/youtube
chmod 700 /home/user/public_html/youtube/data
```

First backfill (walks the channel's entire history):

```sh
sudo -u user php /home/user/public_html/youtube/sync.php --full
```

Two cron jobs: one daily fetch from YouTube, one hourly Discord listener.

```cron
10 5 * * * sudo -u user /usr/bin/php /home/user/public_html/youtube/sync.php --full >> /home/user/youtube-sync.log 2>&1
0 * * * * sudo -u user /usr/bin/php /home/user/public_html/youtube/sync.php --listen >> /home/user/youtube-sync.log 2>&1
```

Log: `data/sync.log`. Snapshot: `data/comments.json`. Refresh token:
`data/tokens.json` (mode 0600).

## 5. Using the dashboard

At <https://www.logophilia.eu/youtube/>, sign in with Google. Sign out with the link in the header.

- Chronological feed of every comment and reply, with permalinks. Comments
  written by the channel owner are hidden from the list — hover the
  **answered** flag to read the owner's reply.
- Search by text, author or video title; filters by video, date, and state
  (unanswered, answered, liked by you, replies, held/spam).
- "New since your last visit" counter. When comments arrived since the last
  visit, the landing view shows only those new ones — press F5 (or click any
  filter) to see the full list again.
- **Reply** under any top-level comment → type → **Post reply**. Uses
  `comments.insert` (50 quota units; ~200 replies/day within the 10,000-unit quota)
  and immediately refreshes the snapshot. YouTube only supports replying to top-level
  comments, not to replies.
- Warning when the snapshot is stale or Google authorization has expired.

Theme: dark Douglas Fir base, Pearled Ivory text, Rich Gold primary accent, PMS 265
purple for engagement highlights, Rhodamine for likes, Copper for warnings, Bright
Cobalt for focus rings.

## 6. New-comment notifications (Discord)

A Discord **server** is just a private community space; you only need one with a text
channel you control. No bot account, no OAuth, no developer portal.

1. In Discord, click **+ → Create a Server → Create My Own → For me**, and name it
   (e.g. `Logophilia alerts`). Skip invitations.
2. Create a text channel, e.g. `#youtube-mc`.
3. Channel **Settings (gear) → Integrations → Webhooks → New Webhook**, name it
   `YouTube MC`, then **Copy Webhook URL**.
4. Put that URL in `config.php` as `discord_webhook`. Leave it empty to disable alerts.

The hourly sync posts one message per genuinely new comment (author, video, text
snippet, direct link, and a short **reply code**). The first backfill never notifies,
and each comment is only reported once. If the webhook fails, the error goes to
`data/sync.log` and the sync still succeeds.

### Replying from Discord

A webhook can only send, so reading commands requires a bot:

1. <https://discord.com/developers/applications> → **New Application** → name it
   `YouTube MC` → **Bot** → **Add Bot**.
2. On the Bot page, enable **Message Content Intent** under *Privileged Gateway
   Intents* and copy the bot token into `discord_bot_token`.
3. **OAuth2 → URL Generator** → scopes: `bot`; permissions: **View Channel**,
   **Read Message History**, **Send Messages**. Open the generated URL and invite
   the bot to your `YouTube MC` server.
4. In Discord, enable **Developer Mode** (User Settings → Advanced), then right-click
   `#new-comments` → **Copy ID** → put it in `discord_channel_id`. Right-click your
   own avatar → **Copy ID** → put it in `discord_allowed_users`.
5. On the next hourly cycle, type `reply ABC123 Thanks for watching!` in the channel.
   The bot posts the reply to YouTube, refreshes the snapshot, and confirms in the
   channel. Only allowlisted user IDs can issue commands; bot messages are ignored;
   each command is processed once even if the job restarts.

## 7. Server notes

- `includes/`, `data/`, `config.php` and `sync.php` are denied by `.htaccess`. Moving
  `config.php` and `data/` outside the web root would be even better; adjust paths in
  `config.php` if you do.
- `.htaccess` passes the `Authorization` header through to PHP because
  `mod_proxy_fcgi` drops it by default. Google-only authentication does not need it,
  but the pass-through is harmless and keeps the file identical to the live server.
- The same `.htaccess` answers 404 for anything under a `.git/` directory, so cloning
  the repository straight into the web root does not expose git metadata.
