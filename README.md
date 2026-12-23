# Reals Social Publisher

Open-source WordPress plugin for scheduling and publishing short-form videos, carousels, and posts directly from WordPress to **TikTok**, **Instagram**, **Facebook**, and **LinkedIn**.

- **Requirements:** WordPress 6.2+, PHP 8.1+
- **License:** GPL-3.0

## Key Features

- **Multi-Network Publishing:** Supports TikTok (Content Posting API), Instagram Reels/Feed, Facebook Pages, and LinkedIn.
- **Central OAuth 2.0 Broker for TikTok:** End-users can connect their own TikTok accounts with one click via the official OAuth gateway without creating their own TikTok Developer app or sharing API secrets.
- **Encrypted Token Storage:** Access and refresh tokens are encrypted at rest using AES-256-GCM tied to WordPress security salts (`TokenVault`), with automatic refresh token rotation.
- **Smart Media Validation & Conversion:** Checks MP4 faststart (`moov` atom) and aspect ratios; automatically converts WebP/AVIF/PNG images to JPEG for Instagram compatibility.
- **Caption Templates & Live Preview:** Network-specific character limits, automatic hashtag deduplication, and interactive mobile preview before publishing.
- **Background Job Queue:** Powered by Action Scheduler for immediate, delayed, exact-time, or daily time-slot publishing with async status polling.

## Installation

1. Download or clone this repository into your `wp-content/plugins/reals-social/` directory.
2. Run `composer install` inside the plugin directory to load Action Scheduler (or install on a site that already runs WooCommerce / Action Scheduler).
3. Activate **Reals Social** in your WordPress Admin (**Plugins**).
4. Ensure `AUTH_KEY` and `SECURE_AUTH_SALT` in `wp-config.php` are properly configured for token encryption.

## Account Connection (OAuth 2.0 Setup)

### TikTok (One-Click Connection via Central Broker)

1. Go to **Reals → Settings → Accounts & API** in your WordPress dashboard.
2. Leave the local Client Key / Client Secret fields empty (default Client Mode).
3. Click **Connect TikTok** to authorize your account securely via the central OAuth 2.0 broker (`mystriks.eu`). Each user authorizes only their own TikTok account.
4. *(Optional)* Advanced users running their own approved TikTok Developer app can enter custom Client Key and Client Secret credentials and register `https://your-site.example` as the Redirect URI.

### Meta (Facebook Pages & Instagram Business)

1. Create a Meta App with **Facebook Login** and **Instagram Graph API** enabled.
2. Add `https://your-site.example` to Valid OAuth Redirect URIs.
3. Enter your App ID and App Secret in **Reals → Settings → Accounts & API** and connect your pages.

### LinkedIn

1. Create a LinkedIn App with **Share on LinkedIn** and **Sign In with LinkedIn using OpenID Connect** products enabled.
2. Register `https://your-site.example` as the Redirect URL.
3. Enter your Client ID and Client Secret in settings and authorize your profile.

## Publishing Workflow

1. Open **Reals → Add New** (or a standard WordPress post) and attach your video or image gallery.
2. Select target social accounts, customize captions/hashtags, and choose privacy settings.
3. Publish immediately or assign a scheduled time slot.
4. Track background execution and API responses in **Reals → Queue** and **Reals → Logs**.

## Diagnostics & Requirements

- Visit **Reals → Diagnostics** in WP Admin to verify PHP extensions, Action Scheduler availability, HTTPS reachability, and encryption salts.
- Your site must be publicly accessible over **HTTPS** so TikTok and Meta servers can fetch media files during publishing.

## License

This project is licensed under the **GNU General Public License v3.0 (GPL-3.0)** — see the [LICENSE](LICENSE) file for details. Action Scheduler is included under its compatible GPL license.
