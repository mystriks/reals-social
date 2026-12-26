<?php
declare(strict_types=1);

namespace Reals\Admin;

use Reals\Accounts\AccountRepository;
use Reals\Database\Schema;
use Reals\Jobs\JobRepository;
use Reals\Jobs\Scheduler;
use Reals\Logging\Logger;
use Reals\Media\FormatDetector;
use Reals\PostType\RealsPostType;
use Reals\Settings\Options;

/**
 * Reals Social Studio – moderní dark-mode dashboard pro rychlé publikování.
 * Napojení na stávající meta + Scheduler (stejný tok jako PostMetaBox AJAX send).
 */
final class StudioPage
{
    public const SLUG = 'reals-studio';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'addMenu'], 5);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('wp_ajax_reals_studio_publish', [self::class, 'ajaxPublish']);
        add_action('wp_ajax_reals_studio_queue', [self::class, 'ajaxQueue']);
        add_action('wp_ajax_reals_studio_creator_info', [self::class, 'ajaxCreatorInfo']);
    }

    public static function addMenu(): void
    {
        add_submenu_page(
            'edit.php?post_type=reals',
            __('Reals Social Studio', 'reals-social'),
            __('Studio', 'reals-social'),
            'edit_posts',
            self::SLUG,
            [self::class, 'render']
        );
    }

    public static function enqueue(string $hook): void
    {
        // CPT submenu hook: e.g. "reals_page_reals-studio"
        if (!str_contains($hook, self::SLUG)) {
            return;
        }

        wp_enqueue_media();
        wp_enqueue_style(
            'reals-studio',
            REALS_URL . 'assets/css/studio.css',
            [],
            REALS_VERSION
        );
        wp_enqueue_script(
            'reals-studio',
            REALS_URL . 'assets/js/studio.js',
            ['jquery', 'wp-util'],
            REALS_VERSION,
            true
        );

        $accounts = (new AccountRepository())->active();
        $byNet = ['tiktok' => [], 'instagram' => [], 'facebook' => [], 'linkedin' => []];
        foreach ($accounts as $a) {
            $net = (string) ($a['network'] ?? '');
            if (!isset($byNet[$net])) {
                continue;
            }
            $byNet[$net][] = [
                'id'     => (int) $a['id'],
                'label'  => (string) ($a['label'] ?? $a['external_id'] ?? '#' . $a['id']),
                'status' => (string) ($a['status'] ?? ''),
            ];
        }

        $defaults = Options::defaults();
        wp_localize_script('reals-studio', 'realsStudio', [
            'ajaxUrl'  => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('reals_studio_publish'),
            'accounts' => $byNet,
            'privacy'  => Options::TIKTOK_PRIVACY,
            'defaults' => [
                'tiktok_privacy'         => (string) ($defaults['tiktok_privacy'] ?? 'SELF_ONLY'),
                'tiktok_disable_comment' => (int) ($defaults['tiktok_disable_comment'] ?? 0),
                'tiktok_disable_duet'    => (int) ($defaults['tiktok_disable_duet'] ?? 0),
                'default_hashtags'       => (string) ($defaults['default_hashtags'] ?? ''),
            ],
            'limits' => [
                'chars' => [
                    'tiktok'    => \Reals\Media\CaptionTemplate::TT_VIDEO_MAX,
                    'instagram' => \Reals\Media\CaptionTemplate::IG_MAX_CHARS,
                    'facebook'  => null, // UI: bez limitu (backend má bezpečný strop)
                    'linkedin'  => \Reals\Media\CaptionTemplate::LI_MAX_CHARS,
                ],
                'hashtags' => [
                    'tiktok'    => 100,
                    'instagram' => \Reals\Media\CaptionTemplate::IG_MAX_HASHTAGS,
                    'facebook'  => 100,
                    'linkedin'  => \Reals\Media\CaptionTemplate::LI_MAX_HASHTAGS,
                    'warn'      => 10,
                ],
            ],
            'posts'    => self::recentPostsForStudio(20),
            'siteName' => (string) get_bloginfo('name'),
            'siteHost' => (string) (wp_parse_url(home_url(), PHP_URL_HOST) ?: 'site'),
            'i18n' => [
                'pickVideo'    => __('Vybrat video', 'reals-social'),
                'changeVideo'  => __('Změnit video', 'reals-social'),
                'pickImages'   => __('Vybrat obrázky', 'reals-social'),
                'changeImages' => __('Změnit obrázky', 'reals-social'),
                'publishing'   => __('Odesílám…', 'reals-social'),
                'success'      => __('Naplánováno.', 'reals-social'),
                'error'        => __('Chyba', 'reals-social'),
                'needMedia'    => __('Vyberte video, obrázky nebo článek.', 'reals-social'),
                'needAccount'  => __('Zapněte alespoň jednu platformu / účet.', 'reals-social'),
                'ttVideoOnly'  => __('TikTok vyžaduje video', 'reals-social'),
                'chars'        => __('znaků', 'reals-social'),
                'noMedia'      => __('Vyberte médium pro náhled', 'reals-social'),
            ],
        ]);
    }

    public static function render(): void
    {
        if (!current_user_can('edit_posts')) {
            wp_die(esc_html__('Nedostatečná oprávnění.', 'reals-social'), '', ['response' => 403]);
        }

        $accounts = (new AccountRepository())->active();
        $byNet = ['tiktok' => [], 'instagram' => [], 'facebook' => [], 'linkedin' => []];
        foreach ($accounts as $a) {
            $net = (string) ($a['network'] ?? '');
            if (isset($byNet[$net])) {
                $byNet[$net][] = $a;
            }
        }

        $jobs = self::recentJobs(5);
        $defaults = Options::defaults();
        $privacyOpts = Options::TIKTOK_PRIVACY;
        $canPublish = current_user_can('reals_publish_social')
            || current_user_can('manage_options')
            || current_user_can('edit_others_posts');

        echo '<div class="wrap reals-studio-wrap">';
        echo '<header class="rs-header">';
        echo '<div class="rs-brand"><span class="rs-logo">RS</span><div>';
        echo '<h1>' . esc_html__('Reals Social Studio', 'reals-social') . '</h1>';
        echo '<p class="rs-sub">' . esc_html__('Rychlé publikování videa na TikTok, Instagram, Facebook a LinkedIn', 'reals-social') . '</p>';
        echo '</div></div>';
        echo '<div class="rs-header-actions">';
        if (!$canPublish) {
            echo '<span class="rs-badge rs-badge-warn">' . esc_html__('Chybí oprávnění publikovat', 'reals-social') . '</span>';
        }
        echo '<a class="rs-link" href="' . esc_url(admin_url('edit.php?post_type=reals&page=reals-social&tab=accounts')) . '">'
            . esc_html__('Účty a API', 'reals-social') . '</a>';
        echo '</div></header>';

        echo '<div class="rs-grid">';

        // ── Left: controls ───────────────────────────────────────────
        echo '<section class="rs-col rs-controls">';
        echo '<div class="rs-card">';
        echo '<h2>' . esc_html__('Média', 'reals-social') . '</h2>';
        echo '<div class="rs-content-tabs" role="tablist">';
        foreach ([
            'video'   => __('Video', 'reals-social'),
            'gallery' => __('Obrázek / Galerie', 'reals-social'),
            'article' => __('Článek (WP Post)', 'reals-social'),
        ] as $tab => $lab) {
            echo '<button type="button" class="rs-content-tab' . ($tab === 'video' ? ' is-active' : '') . '" data-content-mode="' . esc_attr($tab) . '">' . esc_html($lab) . '</button>';
        }
        echo '</div>';

        // Video
        echo '<div class="rs-media-pane is-active" data-pane="video">';
        echo '<input type="hidden" id="rs_video_id" value="">';
        echo '<button type="button" class="rs-btn rs-btn-secondary" id="rs_pick_video">' . esc_html__('Vybrat video z knihovny', 'reals-social') . '</button>';
        echo '<p class="rs-media-name" id="rs_video_name">' . esc_html__('Žádné video', 'reals-social') . '</p>';
        echo '</div>';

        // Gallery
        echo '<div class="rs-media-pane" data-pane="gallery" hidden>';
        echo '<input type="hidden" id="rs_slide_ids" value="">';
        echo '<button type="button" class="rs-btn rs-btn-secondary" id="rs_pick_images">' . esc_html__('Vybrat obrázky', 'reals-social') . '</button>';
        echo '<div class="rs-thumbs" id="rs_thumbs"></div>';
        echo '<p class="rs-media-name" id="rs_slides_name">' . esc_html__('Žádné obrázky', 'reals-social') . '</p>';
        echo '</div>';

        // Article
        echo '<div class="rs-media-pane" data-pane="article" hidden>';
        echo '<label class="rs-field-label" for="rs_source_post">' . esc_html__('Vyberte publikovaný článek', 'reals-social') . '</label>';
        echo '<select id="rs_source_post" class="rs-select"><option value="">' . esc_html__('— vyberte —', 'reals-social') . '</option>';
        foreach (self::recentPostsForStudio(20) as $rp) {
            printf(
                '<option value="%d" data-title="%s" data-excerpt="%s" data-url="%s" data-thumb="%s">%s</option>',
                (int) $rp['id'],
                esc_attr($rp['title']),
                esc_attr($rp['excerpt']),
                esc_attr($rp['url']),
                esc_attr($rp['thumb']),
                esc_html($rp['title'])
            );
        }
        echo '</select>';
        echo '<p class="rs-hint">' . esc_html__('Nadpis, úryvek a odkaz se předvyplní do popisku; featured image do náhledu.', 'reals-social') . '</p>';
        echo '</div>';
        echo '</div>';

        echo '<div class="rs-card">';
        echo '<h2>' . esc_html__('Platformy', 'reals-social') . '</h2>';
        echo '<div class="rs-platforms">';
        $labels = [
            'tiktok'    => 'TikTok',
            'instagram' => 'Instagram',
            'facebook'  => 'Facebook',
            'linkedin'  => 'LinkedIn',
        ];
        foreach ($labels as $net => $lab) {
            $list = $byNet[$net];
            echo '<div class="rs-platform" data-network="' . esc_attr($net) . '">';
            echo '<div class="rs-platform-head">';
            echo '<span class="rs-platform-icon rs-icon-' . esc_attr($net) . '">' . self::networkIconSvg($net) . '</span>';
            echo '<strong>' . esc_html($lab) . '</strong>';
            if ($net === 'tiktok') {
                echo '<span class="rs-badge rs-badge-warn rs-tt-video-only" hidden title="' . esc_attr__('TikTok Content Posting API podporuje video', 'reals-social') . '">'
                    . esc_html__('TikTok vyžaduje video', 'reals-social') . '</span>';
            }
            if ($list === []) {
                echo '<span class="rs-badge rs-badge-muted">' . esc_html__('Nepřipojeno', 'reals-social') . '</span>';
            }
            echo '</div>';
            if ($list === []) {
                echo '<p class="rs-hint">' . esc_html__('Připojte účet v Nastavení → Účty.', 'reals-social') . '</p>';
            } else {
                foreach ($list as $acc) {
                    $aid = (int) $acc['id'];
                    $name = (string) ($acc['label'] ?? $acc['external_id'] ?? '#' . $aid);
                    echo '<label class="rs-toggle-row">';
                    echo '<span class="rs-toggle-label">' . esc_html($name) . '</span>';
                    echo '<input type="checkbox" class="rs-account-cb" name="account_ids[]" value="' . esc_attr((string) $aid) . '" data-network="' . esc_attr($net) . '">';
                    echo '<span class="rs-switch"></span>';
                    echo '</label>';
                }
            }
            echo '</div>';
        }
        echo '</div></div>';

        echo '<div class="rs-card">';
        echo '<h2>' . esc_html__('Popisek', 'reals-social') . '</h2>';
        echo '<div class="rs-caption-tabs" role="tablist">';
        foreach ([
            'common'    => __('Společný text', 'reals-social'),
            'tiktok'    => 'TikTok',
            'instagram' => 'Instagram',
            'facebook'  => 'Facebook',
            'linkedin'  => 'LinkedIn',
        ] as $tab => $lab) {
            echo '<button type="button" class="rs-caption-tab' . ($tab === 'common' ? ' is-active' : '') . '" data-caption-tab="' . esc_attr($tab) . '">' . esc_html($lab) . '</button>';
        }
        echo '</div>';
        echo '<textarea id="rs_caption" class="rs-textarea" rows="5" placeholder="'
            . esc_attr__('Text příspěvku…', 'reals-social') . '"></textarea>';
        echo '<input type="hidden" id="rs_caption_common" value="">';
        echo '<input type="hidden" id="rs_caption_tiktok" value="">';
        echo '<input type="hidden" id="rs_caption_instagram" value="">';
        echo '<input type="hidden" id="rs_caption_facebook" value="">';
        echo '<input type="hidden" id="rs_caption_linkedin" value="">';
        echo '<div class="rs-charcount-row">';
        echo '<span class="rs-charcount" id="rs_charcount"><span id="rs_char_n">0</span> / <span id="rs_char_limit">2200</span> ' . esc_html__('znaků', 'reals-social') . '</span>';
        echo '<span class="rs-char-warn" id="rs_char_warn" hidden></span>';
        echo '</div>';

        // Hashtag chips
        echo '<div class="rs-hash-block">';
        echo '<div class="rs-field-label">' . esc_html__('Hashtagy', 'reals-social') . '</div>';
        echo '<div class="rs-hash-chips" id="rs_hash_chips"></div>';
        echo '<input type="text" id="rs_hash_input" class="rs-input rs-hash-input" placeholder="'
            . esc_attr__('#tag a Enter…', 'reals-social') . '" autocomplete="off">';
        echo '<div class="rs-hash-count" id="rs_hash_count"><span id="rs_hash_n">0</span> / <span id="rs_hash_limit">30</span> ' . esc_html__('hashtagů', 'reals-social') . '</div>';
        echo '</div>';
        echo '</div>';

        echo '<div class="rs-card" id="rs_tiktok_opts">';
        echo '<h2>' . esc_html__('TikTok volby', 'reals-social') . '</h2>';
        echo '<p class="rs-hint" id="rs_tt_creator_line">' . esc_html__('Zaškrtněte TikTok účet – načte se creator_info (přezdívka, limity, privacy).', 'reals-social') . '</p>';
        echo '<div class="rs-tt-creator" id="rs_tt_creator" hidden>';
        echo '<strong id="rs_tt_creator_name"></strong>';
        echo '<span class="rs-hint" id="rs_tt_creator_meta"></span>';
        echo '</div>';
        echo '<p class="rs-warn" id="rs_tt_creator_warn" hidden></p>';
        echo '<fieldset id="rs_tt_fields" class="rs-tt-fields" disabled>';
        echo '<legend class="screen-reader-text">' . esc_html__('TikTok post options', 'reals-social') . '</legend>';

        echo '<label class="rs-field-label" for="rs_tt_privacy">' . esc_html__('Soukromí (povinné)', 'reals-social') . '</label>';
        echo '<select id="rs_tt_privacy" class="rs-select" required>';
        echo '<option value="">' . esc_html__('— vyberte úroveň soukromí —', 'reals-social') . '</option>';
        foreach ($privacyOpts as $val => $lab) {
            printf('<option value="%s">%s</option>', esc_attr($val), esc_html($lab));
        }
        echo '</select>';
        echo '<p class="rs-hint">' . esc_html__('Bez předvolby – musíte zvolit ručně (TikTok guidelines).', 'reals-social') . '</p>';

        echo '<div class="rs-field-label rs-mt">' . esc_html__('Interakce (výchozí vypnuto)', 'reals-social') . '</div>';
        echo '<label class="rs-toggle-row"><span class="rs-toggle-label">' . esc_html__('Povolit komentáře', 'reals-social') . '</span>';
        echo '<input type="checkbox" id="rs_tt_allow_comment"><span class="rs-switch"></span></label>';
        echo '<label class="rs-toggle-row"><span class="rs-toggle-label">' . esc_html__('Povolit duety', 'reals-social') . '</span>';
        echo '<input type="checkbox" id="rs_tt_duet"><span class="rs-switch"></span></label>';
        echo '<label class="rs-toggle-row"><span class="rs-toggle-label">' . esc_html__('Povolit stitch', 'reals-social') . '</span>';
        echo '<input type="checkbox" id="rs_tt_stitch"><span class="rs-switch"></span></label>';

        echo '<div class="rs-field-label rs-mt">' . esc_html__('Komerční obsah', 'reals-social') . '</div>';
        echo '<label class="rs-toggle-row"><span class="rs-toggle-label">' . esc_html__('Označit jako komerční obsah', 'reals-social') . '</span>';
        echo '<input type="checkbox" id="rs_tt_commercial"><span class="rs-switch"></span></label>';
        echo '<div id="rs_tt_commercial_opts" hidden>';
        echo '<label class="rs-check"><input type="checkbox" id="rs_tt_brand_organic"> ' . esc_html__('Your brand (vlastní značka)', 'reals-social') . '</label>';
        echo '<label class="rs-check"><input type="checkbox" id="rs_tt_brand_content"> ' . esc_html__('Branded content (třetí strana)', 'reals-social') . '</label>';
        echo '<p class="rs-hint" id="rs_tt_commercial_hint"></p>';
        echo '</div>';

        echo '<label class="rs-check rs-mt rs-consent"><input type="checkbox" id="rs_tt_music_consent" value="1"> ';
        echo esc_html__('By posting, you agree to TikTok\'s', 'reals-social') . ' ';
        echo '<a href="https://www.tiktok.com/legal/page/global/music-usage-confirmation/en" target="_blank" rel="noopener noreferrer">' . esc_html__('Music Usage Confirmation', 'reals-social') . '</a>';
        echo '<span id="rs_tt_bc_policy_wrap" hidden> ' . esc_html__('and', 'reals-social') . ' ';
        echo '<a href="https://www.tiktok.com/legal/page/global/bc-policy/en" target="_blank" rel="noopener noreferrer">' . esc_html__('Branded Content Policy', 'reals-social') . '</a></span>.';
        echo '</label>';

        echo '<p class="rs-hint rs-mt">' . esc_html__('Po odeslání může zpracování na TikToku trvat několik minut, než bude příspěvek vidět na profilu.', 'reals-social') . '</p>';
        echo '</fieldset>';
        echo '</div>';

        echo '<div class="rs-card">';
        echo '<h2>' . esc_html__('Plánování', 'reals-social') . '</h2>';
        echo '<div class="rs-schedule-modes">';
        foreach ([
            Scheduler::MODE_IMMEDIATE => __('Ihned', 'reals-social'),
            Scheduler::MODE_EXACT     => __('Přesný čas', 'reals-social'),
            Scheduler::MODE_SLOT      => __('Nejbližší slot', 'reals-social'),
        ] as $mode => $lab) {
            echo '<label class="rs-radio"><input type="radio" name="rs_mode" value="'
                . esc_attr($mode) . '"' . checked($mode, Scheduler::MODE_IMMEDIATE, false) . '> '
                . esc_html($lab) . '</label>';
        }
        echo '</div>';
        echo '<div id="rs_exact_wrap" class="rs-exact-wrap" hidden>';
        echo '<input type="datetime-local" id="rs_exact_at" class="rs-input">';
        echo '</div>';
        echo '<button type="button" class="rs-btn rs-btn-primary rs-btn-block" id="rs_publish"'
            . ($canPublish ? '' : ' disabled') . '>'
            . esc_html__('Publikovat / naplánovat', 'reals-social') . '</button>';
        echo '<p class="rs-status" id="rs_status" aria-live="polite"></p>';
        echo '</div>';
        echo '</section>';

        // ── Center: live preview ─────────────────────────────────────
        echo '<section class="rs-col rs-preview">';
        echo '<div class="rs-preview-tabs" role="tablist">';
        foreach (['tiktok' => 'TikTok', 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'linkedin' => 'LinkedIn'] as $net => $lab) {
            echo '<button type="button" class="rs-preview-tab' . ($net === 'tiktok' ? ' is-active' : '') . '" data-preview-net="' . esc_attr($net) . '">' . esc_html($lab) . '</button>';
        }
        echo '</div>';

        // Vertical 9:16 (TikTok / IG Reels)
        echo '<div class="rs-phone rs-preview-frame is-active" data-frame="vertical" id="rs_frame_vertical">';
        echo '<div class="rs-phone-notch"></div>';
        echo '<div class="rs-phone-screen" id="rs_phone_screen">';
        echo '<video id="rs_preview_video" playsinline muted loop></video>';
        echo '<img id="rs_preview_image" alt="" hidden>';
        echo '<div class="rs-phone-overlay" data-layout="tiktok">';
        echo '<div class="rs-phone-side rs-side-tiktok"><span class="rs-side-btn">♥</span><span class="rs-side-btn">💬</span><span class="rs-side-btn">↗</span></div>';
        echo '<div class="rs-phone-side rs-side-ig" hidden><span class="rs-side-btn">♡</span><span class="rs-side-btn">💬</span><span class="rs-side-btn">✈</span></div>';
        echo '<div class="rs-phone-caption"><strong id="rs_preview_user">@reals</strong>';
        echo '<p id="rs_preview_caption">' . esc_html__('Popisek se zobrazí zde…', 'reals-social') . '</p></div>';
        echo '</div>';
        echo '<div class="rs-phone-empty" id="rs_preview_empty">' . esc_html__('Vyberte médium pro náhled', 'reals-social') . '</div>';
        echo '</div></div>';

        // Feed card (Facebook / LinkedIn)
        echo '<div class="rs-feed-card rs-preview-frame" data-frame="feed" id="rs_frame_feed" hidden>';
        echo '<div class="rs-feed-head"><span class="rs-feed-avatar" id="rs_feed_avatar">R</span><div>';
        echo '<strong id="rs_feed_name">' . esc_html(get_bloginfo('name') ?: 'Reals') . '</strong>';
        echo '<span class="rs-feed-time">' . esc_html__('Právě teď', 'reals-social') . '</span></div></div>';
        echo '<p class="rs-feed-text" id="rs_feed_text">' . esc_html__('Popisek…', 'reals-social') . '</p>';
        echo '<div class="rs-feed-media" id="rs_feed_media">';
        echo '<video id="rs_feed_video" playsinline muted loop hidden></video>';
        echo '<img id="rs_feed_image" alt="" hidden>';
        echo '<div class="rs-feed-link" id="rs_feed_link" hidden>';
        echo '<div class="rs-feed-link-img" id="rs_feed_link_img"></div>';
        echo '<div class="rs-feed-link-meta"><span class="rs-feed-link-host" id="rs_feed_link_host"></span>';
        echo '<strong id="rs_feed_link_title"></strong></div></div>';
        echo '</div>';
        echo '<div class="rs-feed-actions"><span>' . esc_html__('To se mi líbí', 'reals-social') . '</span><span>'
            . esc_html__('Komentovat', 'reals-social') . '</span><span>' . esc_html__('Sdílet', 'reals-social') . '</span></div>';
        echo '</div>';
        echo '<p class="rs-preview-hint" id="rs_preview_hint">' . esc_html__('Živý náhled · TikTok 9:16', 'reals-social') . '</p>';
        echo '</section>';

        // ── Right: queue ─────────────────────────────────────────────
        echo '<section class="rs-col rs-queue">';
        echo '<div class="rs-card">';
        echo '<div class="rs-queue-head">';
        echo '<h2>' . esc_html__('Publishing Queue', 'reals-social') . '</h2>';
        echo '<div class="rs-queue-actions">';
        echo '<span class="rs-live-dot" id="rs_queue_live" hidden title="' . esc_attr__('Živé sledování', 'reals-social') . '"></span>';
        echo '<button type="button" class="rs-btn-icon" id="rs_queue_refresh" title="'
            . esc_attr__('Obnovit frontu', 'reals-social') . '" aria-label="'
            . esc_attr__('Obnovit frontu', 'reals-social') . '">↻</button>';
        echo '</div></div>';
        echo '<p class="rs-hint">' . esc_html__('Posledních 5 úloh', 'reals-social') . '</p>';
        echo '<ul class="rs-job-list" id="rs_job_list">';
        echo self::renderJobListHtml($jobs, $accounts);
        echo '</ul>';
        echo '<a class="rs-link rs-link-block" href="' . esc_url(admin_url('edit.php?post_type=reals&page=reals-queue')) . '">'
            . esc_html__('Celá fronta →', 'reals-social') . '</a>';
        echo '</div></section>';

        echo '</div></div>'; // grid + wrap
    }



    /**
     * AJAX: creator_info pro vybraný TikTok účet (audit UX).
     */
    public static function ajaxCreatorInfo(): void
    {
        if (!check_ajax_referer('reals_studio_publish', 'nonce', false)) {
            wp_send_json_error(['message' => 'Neplatný nonce.'], 403);
        }
        if (!current_user_can('edit_posts')) {
            wp_send_json_error(['message' => 'Nedostatečná oprávnění.'], 403);
        }
        $accountId = absint($_POST['account_id'] ?? 0);
        if ($accountId <= 0) {
            wp_send_json_error(['message' => 'Chybí account_id.']);
        }
        $acc = (new AccountRepository())->find($accountId);
        if ($acc === null || ($acc['network'] ?? '') !== 'tiktok') {
            wp_send_json_error(['message' => 'Účet není aktivní TikTok.']);
        }
        try {
            $token = \Reals\Auth\TokenRefresher::getValidToken($acc);
            if ($token === null || $token === '') {
                wp_send_json_error(['message' => 'Chybí platný TikTok token – znovu připojte účet.']);
            }
            $pub = new \Reals\Network\TikTokPublisher();
            $data = $pub->queryCreatorInfo($token, 0);
            wp_send_json_success([
                'creator' => [
                    'nickname'                    => (string) ($data['creator_nickname'] ?? $data['nickname'] ?? $acc['label'] ?? ''),
                    'avatar_url'                  => (string) ($data['creator_avatar_url'] ?? $data['avatar_url'] ?? ''),
                    'privacy_level_options'       => array_values(array_map('strval', (array) ($data['privacy_level_options'] ?? []))),
                    'comment_disabled'            => !empty($data['comment_disabled']),
                    'duet_disabled'               => !empty($data['duet_disabled']),
                    'stitch_disabled'             => !empty($data['stitch_disabled']),
                    'max_video_post_duration_sec' => (int) ($data['max_video_post_duration_sec'] ?? 0),
                    'can_post'                    => array_key_exists('can_post', $data) ? (bool) $data['can_post'] : true,
                ],
                'account_label' => (string) ($acc['label'] ?? ''),
            ]);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }

    /**
     * AJAX: posledních 5 úloh pro živé obnovení fronty ve Studiu.
     */
    public static function ajaxQueue(): void
    {
        if (!check_ajax_referer('reals_studio_publish', 'nonce', false)) {
            wp_send_json_error(['message' => 'Neplatný nonce.'], 403);
        }
        if (!current_user_can('edit_posts')) {
            wp_send_json_error(['message' => 'Nedostatečná oprávnění.'], 403);
        }

        $jobs = self::recentJobs(5);
        $accounts = (new AccountRepository())->active();
        $items = [];
        $hasActive = false;
        $active = [
            JobRepository::STATUS_PENDING,
            JobRepository::STATUS_QUEUED,
            JobRepository::STATUS_PROCESSING,
            JobRepository::STATUS_POLLING,
        ];

        foreach ($jobs as $job) {
            $st = (string) ($job['status'] ?? '');
            if (in_array($st, $active, true)) {
                $hasActive = true;
            }
            $title = get_the_title((int) ($job['post_id'] ?? 0));
            if ($title === '') {
                $title = '#' . (int) ($job['post_id'] ?? 0);
            }
            $items[] = [
                'id'           => (int) ($job['id'] ?? 0),
                'title'        => wp_html_excerpt($title, 40, '…'),
                'status'       => $st,
                'status_label' => self::statusLabel($st),
                'network'      => self::networkForAccount((int) ($job['account_id'] ?? 0), $accounts),
                'format'       => (string) ($job['format'] ?? ''),
                'scheduled_at' => (string) ($job['scheduled_at'] ?? ''),
            ];
        }

        wp_send_json_success([
            'html'       => self::renderJobListHtml($jobs, $accounts),
            'jobs'       => $items,
            'has_active' => $hasActive,
        ]);
    }

    /**
     * AJAX: vytvoří/aktualizuje Real, uloží meta (stejně jako PostMetaBox) a zavolá Scheduler::schedulePost.
     */
    public static function ajaxPublish(): void
    {
        if (!check_ajax_referer('reals_studio_publish', 'nonce', false)) {
            wp_send_json_error(['message' => 'Neplatný nonce.'], 403);
        }
        if (!current_user_can('edit_posts')) {
            wp_send_json_error(['message' => 'Nedostatečná oprávnění.'], 403);
        }
        $canPublish = current_user_can('reals_publish_social')
            || current_user_can('manage_options')
            || current_user_can('edit_others_posts');
        if (!$canPublish) {
            wp_send_json_error(['message' => 'Chybí oprávnění reals_publish_social.'], 403);
        }

        $contentMode = sanitize_key((string) ($_POST['content_mode'] ?? 'video'));
        if (!in_array($contentMode, ['video', 'gallery', 'article'], true)) {
            $contentMode = 'video';
        }

        $videoId = absint($_POST['video_id'] ?? 0);
        $slideIds = array_values(array_filter(array_map('absint', (array) ($_POST['slide_ids'] ?? []))));
        if ($slideIds === [] && isset($_POST['slide_ids']) && is_string($_POST['slide_ids'])) {
            $slideIds = array_values(array_filter(array_map('absint', explode(',', (string) wp_unslash($_POST['slide_ids'])))));
        }
        $slideIds = array_slice($slideIds, 0, 35);
        $sourcePostId = absint($_POST['source_post_id'] ?? 0);

        if ($contentMode === 'video') {
            if ($videoId <= 0 || get_post($videoId) === null) {
                wp_send_json_error(['message' => 'Vyberte platné video z knihovny médií.']);
            }
            $mime = (string) get_post_mime_type($videoId);
            if ($mime !== '' && !str_starts_with($mime, 'video/')) {
                wp_send_json_error(['message' => 'Vybraná příloha není video.']);
            }
            $slideIds = [];
            $sourcePostId = 0;
        } elseif ($contentMode === 'gallery') {
            if ($slideIds === []) {
                wp_send_json_error(['message' => 'Vyberte alespoň jeden obrázek.']);
            }
            foreach ($slideIds as $sid) {
                if (get_post($sid) === null) {
                    wp_send_json_error(['message' => 'Neplatné ID obrázku: ' . $sid]);
                }
            }
            $videoId = 0;
            $sourcePostId = 0;
        } else { // article
            if ($sourcePostId <= 0) {
                wp_send_json_error(['message' => 'Vyberte článek z WordPressu.']);
            }
            $src = get_post($sourcePostId);
            if ($src === null || $src->post_status !== 'publish') {
                wp_send_json_error(['message' => 'Článek musí být publikovaný.']);
            }
            $videoId = 0;
            // Featured image → slides/image for FormatDetector (1 obrázek = image, jinak article s linkem).
            $thumbId = (int) get_post_thumbnail_id($sourcePostId);
            $slideIds = $thumbId > 0 ? [$thumbId] : [];
        }

        $accountIds = array_values(array_filter(array_map('absint', (array) ($_POST['account_ids'] ?? []))));
        if ($accountIds === []) {
            wp_send_json_error(['message' => 'Zapněte alespoň jeden připojený účet.']);
        }

        // Ověř, že účty existují a jsou active.
        $repo = new AccountRepository();
        $valid = [];
        foreach ($accountIds as $aid) {
            $acc = $repo->find($aid);
            if ($acc !== null && ($acc['status'] ?? '') === 'active') {
                $valid[] = $aid;
            }
        }
        if ($valid === []) {
            wp_send_json_error(['message' => 'Žádný z vybraných účtů není aktivní.']);
        }

        // TikTok jen pro video – ostatní formáty z valid odfiltrujeme.
        if ($contentMode !== 'video') {
            $filtered = [];
            foreach ($valid as $aid) {
                $acc = $repo->find($aid);
                if ($acc && ($acc['network'] ?? '') === 'tiktok') {
                    continue;
                }
                $filtered[] = $aid;
            }
            $valid = $filtered;
            if ($valid === []) {
                wp_send_json_error(['message' => 'Pro obrázky/článek vyberte Facebook, Instagram nebo LinkedIn (TikTok vyžaduje video).']);
            }
        }

        $caption = sanitize_textarea_field(wp_unslash((string) ($_POST['caption'] ?? '')));
        $mode = sanitize_key((string) ($_POST['mode'] ?? Scheduler::MODE_IMMEDIATE));
        if (!in_array($mode, [Scheduler::MODE_IMMEDIATE, Scheduler::MODE_EXACT, Scheduler::MODE_SLOT, Scheduler::MODE_DELAY], true)) {
            $mode = Scheduler::MODE_IMMEDIATE;
        }
        $exactAt = sanitize_text_field(wp_unslash((string) ($_POST['exact_at'] ?? '')));

        // TikTok volby (audit UX) – jen pokud je mezi cíli TikTok účet.
        $hasTikTok = false;
        foreach ($valid as $aid) {
            $a = $repo->find($aid);
            if ($a && ($a['network'] ?? '') === 'tiktok') {
                $hasTikTok = true;
                break;
            }
        }

        $privacy = sanitize_key((string) ($_POST['tiktok_privacy'] ?? ''));
        $disableComment = empty($_POST['tiktok_allow_comment']) ? 1 : 0;
        $disableDuet = empty($_POST['tiktok_allow_duet']) ? 1 : 0;
        $disableStitch = empty($_POST['tiktok_allow_stitch']) ? 1 : 0;
        $brandOrganic = !empty($_POST['tiktok_brand_organic']) ? 1 : 0;
        $brandContent = !empty($_POST['tiktok_brand_content']) ? 1 : 0;
        $commercial = !empty($_POST['tiktok_commercial']) ? 1 : 0;
        $musicConsent = !empty($_POST['tiktok_music_consent']) ? 1 : 0;

        if ($hasTikTok) {
            if ($privacy === '' || !array_key_exists($privacy, Options::TIKTOK_PRIVACY)) {
                wp_send_json_error(['message' => 'TikTok: ručně vyberte úroveň soukromí.']);
            }
            if (!$musicConsent) {
                wp_send_json_error(['message' => 'TikTok: potvrďte Music Usage Confirmation.']);
            }
            if ($commercial && !$brandOrganic && !$brandContent) {
                wp_send_json_error(['message' => 'TikTok: u komerčního obsahu zvolte Your brand a/nebo Branded content.']);
            }
            if ($brandContent && $privacy === 'SELF_ONLY') {
                wp_send_json_error(['message' => 'TikTok: Branded content nelze publikovat jako Only me (SELF_ONLY).']);
            }
            if (!$commercial) {
                $brandOrganic = 0;
                $brandContent = 0;
            }
        } else {
            if ($privacy === '' || !array_key_exists($privacy, Options::TIKTOK_PRIVACY)) {
                $privacy = 'SELF_ONLY';
            }
        }

        $defaults = Options::defaults();
        $defaults['tiktok_privacy'] = $privacy !== '' ? $privacy : ($defaults['tiktok_privacy'] ?? 'SELF_ONLY');
        $defaults['tiktok_disable_comment'] = $disableComment;
        $defaults['tiktok_disable_duet'] = $disableDuet;
        update_option('reals_defaults', $defaults, false);

        $title = sanitize_text_field(wp_unslash((string) ($_POST['title'] ?? '')));
        if ($title === '') {
            if ($contentMode === 'video' && $videoId > 0) {
                $title = get_the_title($videoId) ?: ('Studio ' . gmdate('Y-m-d H:i'));
            } elseif ($contentMode === 'article' && $sourcePostId > 0) {
                $title = get_the_title($sourcePostId) ?: ('Studio ' . gmdate('Y-m-d H:i'));
            } else {
                $title = 'Studio ' . gmdate('Y-m-d H:i');
            }
        }

        $postId = absint($_POST['post_id'] ?? 0);
        if ($postId > 0) {
            $existing = get_post($postId);
            if ($existing === null || $existing->post_type !== 'reals' || !current_user_can('edit_post', $postId)) {
                $postId = 0;
            }
        }

        if ($postId <= 0) {
            $postId = wp_insert_post([
                'post_type'    => 'reals',
                'post_status'  => 'publish',
                'post_title'   => $title,
                'post_content' => $caption,
            ], true);
            if (is_wp_error($postId)) {
                wp_send_json_error(['message' => $postId->get_error_message()]);
            }
            $postId = (int) $postId;
        } else {
            wp_update_post([
                'ID'           => $postId,
                'post_title'   => $title,
                'post_content' => $caption,
                'post_status'  => 'publish',
            ]);
        }

        // Meta – stejná pole jako PostMetaBox / FormatDetector.
        update_post_meta($postId, '_reals_video_id', $contentMode === 'video' ? $videoId : 0);
        update_post_meta($postId, '_reals_slides', $contentMode === 'video' ? [] : $slideIds);
        if ($contentMode === 'article' && $sourcePostId > 0) {
            update_post_meta($postId, '_reals_source_post_id', $sourcePostId);
            $permalink = get_permalink($sourcePostId);
            if (is_string($permalink) && $permalink !== '') {
                // Article mode: FormatDetector → image (1 thumb) nebo article; Scheduler přidá link z featured/permalink.
                update_post_meta($postId, '_reals_article_url', $permalink);
            }
            if ($slideIds !== [] && has_post_thumbnail($sourcePostId)) {
                set_post_thumbnail($postId, $slideIds[0]);
            }
        } else {
            delete_post_meta($postId, '_reals_source_post_id');
            delete_post_meta($postId, '_reals_article_url');
        }
        // Hashtagy z Studio chips (nebo extrahované z textu).
        $hashtagsRaw = sanitize_text_field(wp_unslash((string) ($_POST['hashtags'] ?? '')));
        if ($hashtagsRaw === '') {
            $hashtagsRaw = self::extractHashtags($caption);
        }
        update_post_meta($postId, '_reals_hashtags', $hashtagsRaw);

        // Per-síť popisky (fallback na společný text).
        foreach (['facebook', 'instagram', 'tiktok', 'linkedin'] as $net) {
            $key = 'caption_' . $net;
            $netCap = sanitize_textarea_field(wp_unslash((string) ($_POST[$key] ?? '')));
            if ($netCap === '') {
                $netCap = $caption;
            }
            update_post_meta($postId, '_reals_caption_' . $net, $netCap);
        }
        update_post_meta($postId, '_reals_account_ids', $valid);
        update_post_meta($postId, '_reals_schedule_mode', $mode);
        if ($mode === Scheduler::MODE_EXACT && $exactAt !== '') {
            update_post_meta($postId, '_reals_schedule_exact', str_replace('T', ' ', $exactAt));
        }
        update_post_meta($postId, '_reals_tiktok_privacy', $privacy);
        update_post_meta($postId, '_reals_tiktok_disable_comment', $disableComment);
        update_post_meta($postId, '_reals_tiktok_disable_duet', $disableDuet);
        update_post_meta($postId, '_reals_tiktok_disable_stitch', $disableStitch);
        update_post_meta($postId, '_reals_tiktok_brand_organic', $brandOrganic);
        update_post_meta($postId, '_reals_tiktok_brand_content', $brandContent);
        update_post_meta($postId, '_reals_tiktok_music_consent', $musicConsent);

        $format = FormatDetector::detect($postId);
        Logger::log(0, 'info', "Studio publish post=$postId format=$format accounts=" . implode(',', $valid) . " video=$videoId");

        $opts = ['mode' => $mode, 'force' => true];
        if ($mode === Scheduler::MODE_EXACT && $exactAt !== '') {
            $opts['exact_at'] = str_replace('T', ' ', $exactAt);
        }

        try {
            $created = (new Scheduler())->schedulePost($postId, $valid, $opts);
        } catch (\Throwable $e) {
            Logger::log(0, 'error', 'Studio schedulePost: ' . $e->getMessage());
            wp_send_json_error(['message' => 'Chyba plánování: ' . $e->getMessage()]);
        }

        $n = is_array($created) ? count($created) : 0;
        if ($n === 0) {
            wp_send_json_error([
                'message' => 'Nebyl vytvořen žádný job. Zkontrolujte aktivní účty a Action Scheduler. Formát: ' . $format,
                'post_id' => $postId,
                'format'  => $format,
            ]);
        }

        wp_send_json_success([
            'message' => sprintf(
                /* translators: 1: job count 2: format */
                __('Naplánováno jobů: %1$d (formát: %2$s).', 'reals-social'),
                $n,
                $format
            ),
            'post_id' => $postId,
            'jobs'    => $created,
            'count'   => $n,
            'format'  => $format,
            'edit'    => get_edit_post_link($postId, 'raw'),
        ]);
    }


    /** Inline SVG 16×16 pro hlavičku platformy. */
    private static function networkIconSvg(string $network): string
    {
        $svgs = [
            'tiktok' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M19.59 6.69a4.83 4.83 0 0 1-3.77-4.25V2h-3.45v13.67a2.89 2.89 0 0 1-5.2 1.74 2.89 2.89 0 0 1 2.31-4.64 2.93 2.93 0 0 1 .88.13V9.4a6.84 6.84 0 0 0-1-.05A6.33 6.33 0 0 0 5 20.1a6.34 6.34 0 0 0 10.86-4.43v-7a8.16 8.16 0 0 0 4.77 1.52v-3.4a4.85 4.85 0 0 1-1-.1z"/></svg>',
            'instagram' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2.163c3.204 0 3.584.012 4.85.07 3.252.148 4.771 1.691 4.919 4.919.058 1.265.069 1.645.069 4.849 0 3.205-.012 3.584-.069 4.849-.149 3.225-1.664 4.771-4.919 4.919-1.266.058-1.644.07-4.85.07-3.204 0-3.584-.012-4.849-.07-3.26-.149-4.771-1.699-4.919-4.92-.058-1.265-.07-1.644-.07-4.849 0-3.204.013-3.583.07-4.849.149-3.227 1.664-4.771 4.919-4.919 1.266-.057 1.645-.069 4.849-.069zm0-2.163c-3.259 0-3.667.014-4.947.072-4.358.2-6.78 2.618-6.98 6.98-.059 1.281-.073 1.689-.073 4.948 0 3.259.014 3.668.072 4.948.2 4.358 2.618 6.78 6.98 6.98 1.281.058 1.689.072 4.948.072 3.259 0 3.668-.014 4.948-.072 4.354-.2 6.782-2.618 6.979-6.98.059-1.28.073-1.689.073-4.948 0-3.259-.014-3.667-.072-4.947-.196-4.354-2.617-6.78-6.979-6.98-1.281-.059-1.69-.073-4.949-.073zm0 5.838c-3.403 0-6.162 2.759-6.162 6.162s2.759 6.163 6.162 6.163 6.162-2.759 6.162-6.163c0-3.403-2.759-6.162-6.162-6.162zm0 10.162c-2.209 0-4-1.79-4-4 0-2.209 1.791-4 4-4s4 1.791 4 4c0 2.21-1.791 4-4 4zm6.406-11.845c-.796 0-1.441.645-1.441 1.44s.645 1.44 1.441 1.44c.795 0 1.439-.645 1.439-1.44s-.644-1.44-1.439-1.44z"/></svg>',
            'facebook' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M22.675 0h-21.35c-.732 0-1.325.593-1.325 1.325v21.351c0 .731.593 1.324 1.325 1.324h11.495v-9.294h-3.128v-3.622h3.128v-2.671c0-3.1 1.893-4.788 4.659-4.788 1.325 0 2.463.099 2.795.143v3.24l-1.918.001c-1.504 0-1.795.715-1.795 1.763v2.313h3.587l-.467 3.622h-3.12v9.293h6.116c.73 0 1.323-.593 1.323-1.325v-21.35c0-.732-.593-1.325-1.325-1.325z"/></svg>',
            'linkedin' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M19 3a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h14m-.5 15.5v-5.3a3.26 3.26 0 0 0-3.26-3.26c-.85 0-1.84.52-2.28 1.3v-1.11h-2.79v8.37h2.79v-4.93c0-.77.62-1.4 1.39-1.4a1.4 1.4 0 0 1 1.4 1.4v4.93h2.75M6.88 8.56a1.68 1.68 0 0 0 1.68-1.68c0-.93-.75-1.69-1.68-1.69a1.69 1.69 0 0 0-1.69 1.69c0 .93.76 1.68 1.69 1.68m1.39 9.94v-8.37H5.5v8.37h2.77z"/></svg>',
        ];
        return $svgs[$network] ?? '';
    }

    /**
     * Posledních N publikovaných WP příspěvků pro režim Článek.
     * @return list<array{id:int,title:string,excerpt:string,url:string,thumb:string}>
     */
    private static function recentPostsForStudio(int $limit = 20): array
    {
        $q = new \WP_Query([
            'post_type'              => ['post'],
            'post_status'            => 'publish',
            'posts_per_page'         => max(1, min(50, $limit)),
            'orderby'                => 'date',
            'order'                  => 'DESC',
            'no_found_rows'          => true,
            'update_post_meta_cache' => true,
            'update_post_term_cache' => false,
        ]);
        $out = [];
        foreach ($q->posts as $post) {
            if (!$post instanceof \WP_Post) {
                continue;
            }
            $excerpt = $post->post_excerpt !== ''
                ? $post->post_excerpt
                : wp_trim_words(wp_strip_all_tags($post->post_content), 30, '…');
            $thumb = '';
            $tid = (int) get_post_thumbnail_id($post);
            if ($tid > 0) {
                $u = wp_get_attachment_image_url($tid, 'medium_large');
                $thumb = is_string($u) ? $u : '';
            }
            $out[] = [
                'id'      => (int) $post->ID,
                'title'   => get_the_title($post),
                'excerpt' => html_entity_decode(wp_strip_all_tags($excerpt), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'url'     => (string) get_permalink($post),
                'thumb'   => $thumb,
            ];
        }
        return $out;
    }


    /**
     * HTML fragment .rs-job-list (bez obalu <ul>).
     * @param list<array<string,mixed>> $jobs
     * @param list<array<string,mixed>> $accounts
     */
    private static function renderJobListHtml(array $jobs, array $accounts = []): string
    {
        if ($accounts === []) {
            $accounts = (new AccountRepository())->active();
        }
        ob_start();
        if ($jobs === []) {
            echo '<li class="rs-job-empty">' . esc_html__('Fronta je prázdná.', 'reals-social') . '</li>';
        }
        foreach ($jobs as $job) {
            $st = (string) ($job['status'] ?? '');
            $title = get_the_title((int) ($job['post_id'] ?? 0));
            if ($title === '') {
                $title = '#' . (int) ($job['post_id'] ?? 0);
            }
            $net = self::networkForAccount((int) ($job['account_id'] ?? 0), $accounts);
            echo '<li class="rs-job">';
            echo '<div class="rs-job-top">';
            echo '<span class="rs-job-title">' . esc_html(wp_html_excerpt($title, 40, '…')) . '</span>';
            echo '<span class="rs-badge rs-badge-' . esc_attr($st) . '">' . esc_html(self::statusLabel($st)) . '</span>';
            echo '</div>';
            echo '<div class="rs-job-meta">';
            echo '<span>' . esc_html($net !== '' ? $net : '—') . '</span>';
            echo '<span>' . esc_html((string) ($job['format'] ?? '')) . '</span>';
            if (!empty($job['scheduled_at'])) {
                echo '<span>' . esc_html((string) $job['scheduled_at']) . ' UTC</span>';
            }
            echo '</div></li>';
        }
        return (string) ob_get_clean();
    }

    /**
     * Posledních N jobů (bez úpravy JobRepository).
     * @return list<array<string,mixed>>
     */
    private static function recentJobs(int $limit = 5): array
    {
        global $wpdb;
        $t = Schema::table('jobs');
        $limit = max(1, min(5, $limit));
        // phpcs:ignore WordPress.DB.PreparedSQL
        $rows = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM $t ORDER BY id DESC LIMIT %d", $limit),
            ARRAY_A
        );
        return is_array($rows) ? $rows : [];
    }

    /** @param list<array<string,mixed>> $accounts */
    private static function networkForAccount(int $accountId, array $accounts): string
    {
        foreach ($accounts as $a) {
            if ((int) ($a['id'] ?? 0) === $accountId) {
                return (string) ($a['network'] ?? '');
            }
        }
        $row = (new AccountRepository())->find($accountId);
        return $row ? (string) ($row['network'] ?? '') : '';
    }

    private static function statusLabel(string $status): string
    {
        return match ($status) {
            JobRepository::STATUS_PENDING, JobRepository::STATUS_QUEUED => __('Čeká', 'reals-social'),
            JobRepository::STATUS_PROCESSING => __('Zpracování', 'reals-social'),
            JobRepository::STATUS_POLLING    => __('Polling', 'reals-social'),
            JobRepository::STATUS_PUBLISHED  => __('Publikováno', 'reals-social'),
            JobRepository::STATUS_FAILED     => __('Chyba', 'reals-social'),
            JobRepository::STATUS_CANCELLED  => __('Zrušeno', 'reals-social'),
            default => $status,
        };
    }

    private static function extractHashtags(string $caption): string
    {
        if (preg_match_all('/#([\p{L}\p{N}_]+)/u', $caption, $m)) {
            return implode(' ', array_map(static fn (string $t): string => '#' . $t, $m[1]));
        }
        return '';
    }
}
