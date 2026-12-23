# Reals Social Publisher

WordPress plugin for scheduling and publishing content (video, carousel, link posts) to **Facebook**, **Instagram** and **TikTok**.

**Version:** 1.1.3  
**Requires:** WordPress 6.2+, PHP 8.1+

## Features

- Custom post type `reals` (+ optional standard `post`)
- OAuth 2.0 for Meta (Facebook Pages / Instagram Business) and TikTok
- Encrypted token storage (AES-256-GCM via WP salts)
- Media validation (MP4 faststart / moov atom, aspect ratios)
- Automatic WebP/AVIF/PNG → JPEG conversion for Instagram
- Caption templates with network limits and hashtag deduplication
- Job queue with Action Scheduler (immediate / delay / exact / daily slots)
- Async polling for Instagram Reels and TikTok video processing
- Admin: meta box, queue, logs, system diagnostics

## Installation

1. Upload the `reals-social` folder to `wp-content/plugins/`.
2. Run `composer install` in the plugin directory (pulls Action Scheduler), **or** use a site that already has WooCommerce / Action Scheduler.
3. Activate the plugin in WP Admin.
4. Ensure `AUTH_KEY` and `SECURE_AUTH_SALT` in `wp-config.php` are strong (32+ chars).

## OAuth setup

### Meta (Facebook / Instagram)

1. Create a Meta App with **Facebook Login** and **Instagram Graph API**.
2. Add redirect URI: `https://your-site.example/wp-json/reals/v1/oauth/callback`
3. In **Reals → Settings → Accounts & API**, enter App ID, App Secret, and (optional) Config ID.
4. Connect a Facebook Page / Instagram Business account via the Connect button.

### TikTok

1. Create a TikTok developer app with Content Posting API scopes (`video.publish`, etc.).
2. Register the same redirect URI as above.
3. Enter Client Key and Client Secret in settings, then connect.

Unaudited TikTok apps must use privacy level `SELF_ONLY`.

## Publishing flow

1. Create a **Real** (or post), attach video and/or gallery, optional captions/hashtags.
2. Select target accounts and schedule mode.
3. On publish, jobs are enqueued; Action Scheduler runs `PublishJob` / `PollJob`.
4. Monitor **Reals → Queue** and **Reals → Logs**.

## Diagnostics

**Reals → Diagnostics** checks PHP extensions, Action Scheduler, HTTPS/public reachability, cache directory writability, and WP salts.

Media must be publicly reachable over HTTPS so Meta/TikTok can download files (avoid localhost without a tunnel).

## License

Proprietary / local project. Action Scheduler is under its own license (GPL-compatible).
