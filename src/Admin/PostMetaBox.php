<?php
declare(strict_types=1);

namespace Reals\Admin;

use Reals\Logging\Logger;

use Reals\Accounts\AccountRepository;
use Reals\Jobs\JobRepository;
use Reals\Jobs\Scheduler;
use Reals\Media\CaptionTemplate;
use Reals\Media\FormatDetector;
use Reals\PostType\RealsPostType;

/**
 * Meta box v editoru příspěvku (reals / post): média, popisky, účty, plánování.
 */
final class PostMetaBox
{
    public const BOX_ID   = 'reals_social_box';
    public const NONCE    = 'reals_meta_box';
    public const ACTION   = 'reals_save_meta';

    public static function register(): void
    {
        add_action('add_meta_boxes', [self::class, 'addBoxes']);
        add_action('save_post', [self::class, 'save'], 20, 2);
        add_action('transition_post_status', [self::class, 'onPublish'], 20, 3);
        foreach (RealsPostType::supportedPostTypes() as $type) {
            add_action('rest_after_insert_' . $type, [self::class, 'onRestAfterInsert'], 20, 3);
        }
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        add_action('admin_post_reals_retry_job', [self::class, 'handleRetry']);
        add_action('admin_post_reals_send_selected', [self::class, 'handleSendSelected']);
        add_action('wp_ajax_reals_send_selected', [self::class, 'ajaxSendSelected']);
        add_action('admin_post_reals_cancel_job', [self::class, 'handleCancelJob']);
    }

    public static function addBoxes(): void
    {
        foreach (RealsPostType::supportedPostTypes() as $type) {
            add_meta_box(
                self::BOX_ID,
                __('Reals Social – Publikování', 'reals-social'),
                [self::class, 'render'],
                $type,
                'normal',
                'high'
            );
        }
    }

    public static function assets(string $hook): void
    {
        if (!in_array($hook, ['post.php', 'post-new.php'], true)) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen === null || !in_array($screen->post_type, RealsPostType::supportedPostTypes(), true)) {
            return;
        }

        wp_enqueue_media();
        wp_enqueue_style(
            'reals-meta-box',
            REALS_URL . 'assets/css/meta-box.css',
            [],
            REALS_VERSION
        );
        wp_enqueue_style(
            'reals-preview',
            REALS_URL . 'assets/css/preview.css',
            ['reals-meta-box'],
            REALS_VERSION
        );
        wp_enqueue_script(
            'reals-meta-box',
            REALS_URL . 'assets/js/meta-box.js',
            ['jquery'],
            REALS_VERSION,
            true
        );
        wp_enqueue_script(
            'reals-preview',
            REALS_URL . 'assets/js/preview.js',
            ['jquery', 'reals-meta-box'],
            REALS_VERSION,
            true
        );
        wp_localize_script('reals-meta-box', 'realsMeta', [
            'igMax'      => FormatDetector::IG_CAROUSEL_MAX,
            'ttMax'      => FormatDetector::TT_PHOTO_MAX,
            'igChars'    => CaptionTemplate::IG_MAX_CHARS,
            'ttChars'    => CaptionTemplate::TT_VIDEO_MAX,
            'ajaxUrl'    => admin_url('admin-ajax.php'),
            'ajaxNonce'  => wp_create_nonce('reals_send_selected'),
            'postId'     => (int) (isset($_GET['post']) ? absint($_GET['post']) : (isset($GLOBALS['post']) && $GLOBALS['post'] instanceof \WP_Post ? (int) $GLOBALS['post']->ID : 0)),
            'fbChars'    => CaptionTemplate::FB_MAX_CHARS,
            'i18n'       => [
                'video'     => __('Detekováno: Krátké video (Reels / TikTok)', 'reals-social'),
                'carousel'  => __('Detekováno: Prezentace', 'reals-social'),
                'article'   => __('Detekováno: Článek / odkaz', 'reals-social'),
                'image'     => __('Detekováno: Jeden obrázek', 'reals-social'),
                'selectVideo' => __('Vybrat video', 'reals-social'),
                'selectImages'=> __('Vybrat obrázky', 'reals-social'),
                'remove'    => __('Odebrat', 'reals-social'),
            ],
        ]);
        $accountsMap = [];
        foreach ((new AccountRepository())->all() as $acc) {
            $accountsMap[(int) $acc['id']] = [
                'name'    => (string) ($acc['label'] ?? ''),
                'network' => (string) ($acc['network'] ?? ''),
                'status'  => (string) ($acc['status'] ?? ''),
                'avatar'  => '',
            ];
        }
        $defaults = \Reals\Settings\Options::defaults();
        wp_localize_script('reals-preview', 'realsPreview', [
            'restUrl'          => esc_url_raw(rest_url('reals/v1/preview')),
            'nonce'            => wp_create_nonce('wp_rest'),
            'siteName'         => (string) get_bloginfo('name'),
            'accounts'         => $accountsMap,
            'captionTemplate'  => (string) ($defaults['caption_template'] ?? "{title}\n\n{excerpt}\n\n{url}\n\n{hashtags}"),
            'defaultHashtags'  => (string) ($defaults['default_hashtags'] ?? ''),
            'postId'           => 0, // doplní se při enqueue přes post – viz níže
        ]);
    }

    public static function render(\WP_Post $post): void
    {
        wp_nonce_field(self::NONCE, 'reals_meta_nonce');
        if (isset($_GET['reals_sent'])) {
            $n = absint($_GET['reals_sent']);
            echo '<div class="notice notice-success is-dismissible"><p>';
            if ($n === 0) {
                echo esc_html__('Nebyl vytvořen žádný nový job. Účet může být neaktivní, job už existuje ve frontě, nebo Action Scheduler není dostupný. Zkontrolujte Reals → Fronta a Diagnostiku.', 'reals-social');
            } else {
                echo esc_html(sprintf(
                    /* translators: %d jobs created */
                    _n('Naplánován %d job pro vybrané účty.', 'Naplánováno %d jobů pro vybrané účty.', $n, 'reals-social'),
                    $n
                ));
            }
            echo '</p></div>';
        }

        $videoId  = (int) get_post_meta($post->ID, '_reals_video_id', true);
        $slides   = get_post_meta($post->ID, '_reals_slides', true);
        $slideIds = is_array($slides) ? array_values(array_filter(array_map('absint', $slides))) : [];
        $hashtags = (string) get_post_meta($post->ID, '_reals_hashtags', true);
        $capFb    = (string) get_post_meta($post->ID, '_reals_caption_facebook', true);
        $capIg    = (string) get_post_meta($post->ID, '_reals_caption_instagram', true);
        $capTt    = (string) get_post_meta($post->ID, '_reals_caption_tiktok', true);
        $mode     = (string) get_post_meta($post->ID, '_reals_schedule_mode', true) ?: Scheduler::MODE_IMMEDIATE;
        $delay    = (int) get_post_meta($post->ID, '_reals_schedule_delay', true) ?: 30;
        $exact    = (string) get_post_meta($post->ID, '_reals_schedule_exact', true);
        $selected = get_post_meta($post->ID, '_reals_account_ids', true);
        $selected = is_array($selected) ? array_map('intval', $selected) : [];

        $format = FormatDetector::detect($post->ID);
        $accounts = (new AccountRepository())->all();

        $videoLabel = '';
        if ($videoId > 0) {
            $videoLabel = basename((string) get_attached_file($videoId)) ?: ('#' . $videoId);
        }

        echo '<div class="reals-meta-box">';

        // --- Formát ---
        echo '<div class="reals-format-badge" id="reals-format-badge" data-format="' . esc_attr($format) . '">';
        echo esc_html(self::formatLabel($format, count($slideIds)));
        echo '</div>';

        // --- Video ---
        echo '<div class="reals-section"><h4>' . esc_html__('Krátké video', 'reals-social') . '</h4>';
        echo '<input type="hidden" name="_reals_video_id" id="reals_video_id" value="' . esc_attr((string) $videoId) . '">';
        echo '<p class="reals-video-label" id="reals_video_label">' . esc_html($videoLabel !== '' ? $videoLabel : __('Žádné video', 'reals-social')) . '</p>';
        echo '<button type="button" class="button" id="reals_pick_video">' . esc_html__('Vybrat video', 'reals-social') . '</button> ';
        echo '<button type="button" class="button" id="reals_clear_video"' . ($videoId ? '' : ' style="display:none"') . '>' . esc_html__('Odebrat', 'reals-social') . '</button>';
        $delVideo = (int) get_post_meta($post->ID, \Reals\Media\MediaCleanup::META_DELETE_VIDEO, true);
        echo '<p style="margin-top:10px"><label><input type="checkbox" name="_reals_delete_video_after_publish" value="1"'
            . checked($delVideo, 1, false) . '> '
            . esc_html__('Po úspěšném nahrání na všechny vybrané sítě smazat video z WordPress knihovny médií', 'reals-social')
            . '</label></p>';
        echo '<p class="description">' . esc_html__('Smazání proběhne až když jsou všechny video joby ve stavu Publikováno (ne při částečném selhání). Soubor se odstraní z disku i z databáze (wp_delete_attachment).', 'reals-social') . '</p>';
        echo '</div>';

        // --- Galerie ---
        echo '<div class="reals-section"><h4>' . esc_html__('Prezentace (galerie)', 'reals-social') . '</h4>';
        echo '<input type="hidden" name="_reals_slides" id="reals_slides" value="' . esc_attr(implode(',', $slideIds)) . '">';
        echo '<div class="reals-slides-preview" id="reals_slides_preview">';
        foreach ($slideIds as $sid) {
            $thumb = wp_get_attachment_image_url($sid, 'thumbnail');
            $full  = wp_get_attachment_image_url($sid, 'medium') ?: wp_get_attachment_url($sid);
            if ($thumb || $full) {
                echo '<img src="' . esc_url($thumb ?: $full) . '" data-id="' . esc_attr((string) $sid) . '" data-url="' . esc_url($full ?: $thumb) . '" alt="">';
            }
        }
        echo '</div>';
        echo '<p class="description"><span id="reals_slide_count">' . count($slideIds) . '</span> '
            . esc_html__('slajdů', 'reals-social')
            . ' · IG max ' . (int) FormatDetector::IG_CAROUSEL_MAX
            . ' · TikTok max ' . (int) FormatDetector::TT_PHOTO_MAX . '</p>';
        echo '<button type="button" class="button" id="reals_pick_slides">' . esc_html__('Vybrat obrázky', 'reals-social') . '</button> ';
        echo '<button type="button" class="button" id="reals_clear_slides"' . ($slideIds ? '' : ' style="display:none"') . '>' . esc_html__('Vymazat', 'reals-social') . '</button>';
        echo '</div>';

        // --- Hashtagy ---
        echo '<div class="reals-section"><h4>' . esc_html__('Hashtagy', 'reals-social') . '</h4>';
        echo '<input type="text" class="widefat" name="_reals_hashtags" id="reals_hashtags" value="' . esc_attr($hashtags) . '" placeholder="#cestovani #praha">';
        echo '</div>';

        // --- Individuální popisky ---
        echo '<details class="reals-section"><summary><strong>' . esc_html__('Individuální popisky pro sítě', 'reals-social') . '</strong></summary>';
        foreach ([
            'facebook'  => ['label' => 'Facebook', 'value' => $capFb, 'max' => CaptionTemplate::FB_MAX_CHARS],
            'instagram' => ['label' => 'Instagram', 'value' => $capIg, 'max' => CaptionTemplate::IG_MAX_CHARS],
            'tiktok'    => ['label' => 'TikTok', 'value' => $capTt, 'max' => CaptionTemplate::TT_VIDEO_MAX],
            'linkedin'  => ['label' => 'LinkedIn', 'value' => (string) get_post_meta($post->ID, '_reals_caption_linkedin', true), 'max' => CaptionTemplate::LI_MAX_CHARS],
        ] as $net => $cfg) {
            $len = mb_strlen($cfg['value']);
            echo '<p><label for="reals_cap_' . esc_attr($net) . '">' . esc_html($cfg['label']) . '</label>';
            echo '<textarea class="widefat reals-caption" name="_reals_caption_' . esc_attr($net) . '" id="reals_cap_' . esc_attr($net) . '" rows="3" data-max="' . (int) $cfg['max'] . '">' . esc_textarea($cfg['value']) . '</textarea>';
            echo '<span class="reals-char-count"><span class="cnt">' . (int) $len . '</span> / ' . (int) $cfg['max'] . '</span></p>';
        }
        echo '</details>';

        // --- Účty + stav jobů ---
        echo '<div class="reals-section"><h4>' . esc_html__('Cílové účty a stav odeslání', 'reals-social') . '</h4>';
        if ($accounts === []) {
            echo '<p class="description">' . esc_html__('Žádné připojené účty. Přejděte do Reals → Nastavení.', 'reals-social') . '</p>';
        } else {
            $jobsByAcc = (new JobRepository())->latestByAccountForPost((int) $post->ID);
            $tz = wp_timezone();
            echo '<table class="widefat striped reals-account-status"><thead><tr>';
            echo '<th></th><th>' . esc_html__('Účet', 'reals-social') . '</th>';
            echo '<th>' . esc_html__('Stav', 'reals-social') . '</th><th>' . esc_html__('Akce', 'reals-social') . '</th>';
            echo '</tr></thead><tbody>';
            foreach ($accounts as $acc) {
                $id     = (int) $acc['id'];
                $active = ($acc['status'] ?? '') === 'active';
                $job    = $jobsByAcc[$id] ?? null;
                $st     = $job ? (string) $job['status'] : '';
                // Default check: selected meta OR never sent
                $checked = $active && (in_array($id, $selected, true) || $job === null);
                $label  = sprintf('%s (%s)', $acc['label'] ?? '', strtoupper((string) ($acc['network'] ?? '')));
                echo '<tr>';
                echo '<td><input type="checkbox" name="_reals_account_ids[]" value="' . esc_attr((string) $id) . '"'
                    . checked($checked, true, false)
                    . disabled(!$active, true, false) . '></td>';
                echo '<td>' . esc_html($label);
                if (!$active) {
                    echo ' <span class="reals-badge reals-badge-warn">' . esc_html__('vypršel', 'reals-social') . '</span>';
                }
                echo '</td><td>';
                if (!$job) {
                    echo '<span class="reals-badge reals-badge-pending">' . esc_html__('Zatím neodesláno', 'reals-social') . '</span>';
                } elseif (in_array($st, ['pending', 'queued', 'processing', 'polling'], true)) {
                    $when = (string) ($job['scheduled_at'] ?? '');
                    try {
                        $when = (new \DateTimeImmutable($when, new \DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d H:i');
                    } catch (\Exception) {
                    }
                    echo '<span class="reals-badge reals-badge-' . esc_attr($st) . '">' . esc_html($st) . '</span>';
                    echo ' <small>' . esc_html($when) . '</small>';
                } elseif ($st === 'published') {
                    echo '<span class="reals-badge reals-badge-published">' . esc_html__('Publikováno', 'reals-social') . '</span>';
                    if (!empty($job['updated_at'])) {
                        echo ' <small>' . esc_html((string) $job['updated_at']) . ' UTC</small>';
                    }
                    if (!empty($job['remote_url'])) {
                        echo ' <a href="' . esc_url((string) $job['remote_url']) . '" target="_blank" rel="noopener">↗</a>';
                    }
                } elseif ($st === 'failed') {
                    echo '<span class="reals-badge reals-badge-failed">' . esc_html__('Chyba', 'reals-social') . '</span>';
                    if (!empty($job['last_error_msg'])) {
                        echo '<br><small>' . esc_html((string) $job['last_error_msg']) . '</small>';
                    }
                } else {
                    echo '<span class="reals-badge">' . esc_html($st) . '</span>';
                }
                echo '</td><td>';
                if ($job && in_array($st, ['pending', 'queued', 'polling'], true) && current_user_can('edit_post', $post->ID)) {
                    $cu = wp_nonce_url(
                        admin_url('admin-post.php?action=reals_cancel_job&job_id=' . (int) $job['id'] . '&post_id=' . (int) $post->ID),
                        'reals_cancel_' . (int) $job['id']
                    );
                    echo '<a class="button button-small" href="' . esc_url($cu) . '">' . esc_html__('Zrušit', 'reals-social') . '</a> ';
                }
                if ($job && $st === 'failed' && current_user_can('edit_post', $post->ID)) {
                    $ru = wp_nonce_url(
                        admin_url('admin-post.php?action=reals_retry_job&job_id=' . (int) $job['id'] . '&post_id=' . (int) $post->ID),
                        'reals_retry_' . (int) $job['id']
                    );
                    echo '<a class="button button-small" href="' . esc_url($ru) . '">' . esc_html__('Opakovat', 'reals-social') . '</a>';
                }
                if ($job && $st === 'published') {
                    echo '<span class="description">' . esc_html__('Zaškrtněte a použijte „Odeslat na vybrané účty“ pro repost', 'reals-social') . '</span>';
                }
                echo '</td></tr>';
            }
            echo '</tbody></table>';
            echo '<p class="description">' . esc_html__('Zaškrtněte účty a použijte tlačítko níže pro doposlání nebo repost. Běžné „Aktualizovat“ znovu neodesílá již publikované účty.', 'reals-social') . '</p>';
        }
        echo '</div>';

        // --- Plánování ---
        echo '<div class="reals-section"><h4>' . esc_html__('Plánování', 'reals-social') . '</h4>';
        $modes = [
            Scheduler::MODE_IMMEDIATE => __('Ihned po publikování', 'reals-social'),
            Scheduler::MODE_SLOT      => __('Nejbližší volný denní slot', 'reals-social'),
            Scheduler::MODE_DELAY     => __('S pevným zpožděním', 'reals-social'),
            Scheduler::MODE_EXACT     => __('V přesný čas', 'reals-social'),
            'none'                    => __('Nepublikovat automaticky', 'reals-social'),
        ];
        foreach ($modes as $val => $lab) {
            echo '<label class="reals-mode"><input type="radio" name="_reals_schedule_mode" value="' . esc_attr($val) . '"' . checked($mode, $val, false) . '> ' . esc_html($lab) . '</label><br>';
        }
        echo '<p class="reals-delay-wrap" style="' . ($mode === Scheduler::MODE_DELAY ? '' : 'display:none') . '">';
        echo '<label>' . esc_html__('Zpoždění (minuty)', 'reals-social') . ' ';
        echo '<input type="number" name="_reals_schedule_delay" min="1" max="10080" value="' . esc_attr((string) $delay) . '"></label></p>';
        echo '<p class="reals-exact-wrap" style="' . ($mode === Scheduler::MODE_EXACT ? '' : 'display:none') . '">';
        echo '<label>' . esc_html__('Datum a čas', 'reals-social') . ' ';
        echo '<input type="datetime-local" name="_reals_schedule_exact" value="' . esc_attr($exact) . '"></label></p>';
        $liLink = get_post_meta($post->ID, '_reals_li_link_in_comment', true);
        if ($liLink === '' || $liLink === false) {
            $liLink = !empty(\Reals\Settings\Options::defaults()['linkedin_link_in_comment']) ? '1' : '0';
        }
        echo '<p><label><input type="checkbox" name="_reals_li_link_in_comment" value="1"' . checked((string) $liLink, '1', false) . '> '
            . esc_html__('LinkedIn: odkaz článku do 1. komentáře (vyšší dosah)', 'reals-social') . '</label></p>';
        echo '<p class="reals-send-actions" style="margin-top:12px">';
        echo '<button type="button" class="button button-primary" id="reals_send_selected">';
        echo esc_html__('Odeslat na vybrané účty', 'reals-social');
        echo '</button> ';
        echo '<span id="reals_send_status" class="description" style="margin-left:8px"></span>';
        echo '<p class="description"> ' . esc_html__('Uloží meta a naplánuje joby pro zaškrtnuté účty (funguje i v blokovém editoru). Běžné „Aktualizovat“ znovu neodesílá již hotové účty.', 'reals-social') . '</p>';
        # Keep hidden submit for classic fallback
                echo '</p>';
        echo '</div>';

        // --- Live Social Preview ---
        echo '<div class="reals-section reals-preview-wrap" id="reals-preview-wrap">';
        echo '<h4>' . esc_html__('Náhled příspěvku na sítích', 'reals-social') . '</h4>';
        echo '<div class="reals-preview-tabs">';
        foreach (['instagram' => 'Instagram', 'facebook' => 'Facebook', 'tiktok' => 'TikTok', 'linkedin' => 'LinkedIn'] as $net => $lab) {
            $cls = $net === 'instagram' ? ' is-active' : '';
            echo '<button type="button" class="' . esc_attr(trim($cls)) . '" data-network="' . esc_attr($net) . '">' . esc_html($lab) . '</button>';
        }
        echo '</div>';
        echo '<div class="reals-preview-body">';
        echo '<div class="reals-preview-stage" id="reals-preview-stage"><div class="rsp-empty">' . esc_html__('Načítám náhled…', 'reals-social') . '</div></div>';
        echo '<div class="reals-preview-meta" id="reals-preview-meta"></div>';
        echo '</div></div>';

        // --- Stav jobů u příspěvku ---
        self::renderJobStatus($post->ID);

        echo '</div>';
    }

    private static function renderJobStatus(int $postId): void
    {
        global $wpdb;
        $t = \Reals\Database\Schema::table('jobs');
        // phpcs:ignore WordPress.DB.PreparedSQL
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $t WHERE post_id = %d ORDER BY id DESC LIMIT 20",
            $postId
        ), ARRAY_A);
        if (!is_array($rows) || $rows === []) {
            return;
        }

        $repo = new AccountRepository();
        echo '<div class="reals-section"><h4>' . esc_html__('Stav odeslání', 'reals-social') . '</h4>';
        echo '<table class="widefat striped reals-job-status"><thead><tr>';
        echo '<th>' . esc_html__('Účet', 'reals-social') . '</th>';
        echo '<th>' . esc_html__('Formát', 'reals-social') . '</th>';
        echo '<th>' . esc_html__('Stav', 'reals-social') . '</th>';
        echo '<th></th></tr></thead><tbody>';
        foreach ($rows as $job) {
            $acc = $repo->find((int) $job['account_id']);
            $name = $acc ? ($acc['label'] . ' (' . $acc['network'] . ')') : '#' . $job['account_id'];
            $status = (string) $job['status'];
            echo '<tr>';
            echo '<td>' . esc_html($name) . '</td>';
            echo '<td>' . esc_html((string) $job['format']) . '</td>';
            echo '<td><span class="reals-badge reals-badge-' . esc_attr($status) . '">' . esc_html($status) . '</span>';
            if ($status === 'failed' && !empty($job['last_error_msg'])) {
                echo '<br><small>' . esc_html((string) $job['last_error_msg']) . '</small>';
            }
            if (!empty($job['remote_url'])) {
                echo ' <a href="' . esc_url((string) $job['remote_url']) . '" target="_blank" rel="noopener">↗</a>';
            }
            echo '</td><td>';
            if ($status === 'failed' && current_user_can('edit_post', $postId)) {
                $url = wp_nonce_url(
                    admin_url('admin-post.php?action=reals_retry_job&job_id=' . (int) $job['id'] . '&post_id=' . $postId),
                    'reals_retry_' . (int) $job['id']
                );
                echo '<a class="button button-small" href="' . esc_url($url) . '">' . esc_html__('Znovu odeslat', 'reals-social') . '</a>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    public static function save(int $postId, \WP_Post $post): void
    {
        if (!isset($_POST['reals_meta_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash((string) $_POST['reals_meta_nonce'])), self::NONCE)) {
            return;
        }
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (!current_user_can('edit_post', $postId)) {
            return;
        }
        if (!in_array($post->post_type, RealsPostType::supportedPostTypes(), true)) {
            return;
        }

        $videoId = absint($_POST['_reals_video_id'] ?? 0);
        update_post_meta($postId, '_reals_video_id', $videoId);

        $slidesRaw = sanitize_text_field(wp_unslash((string) ($_POST['_reals_slides'] ?? '')));
        $slideIds  = array_values(array_filter(array_map('absint', $slidesRaw !== '' ? explode(',', $slidesRaw) : [])));
        $slideIds  = array_slice($slideIds, 0, 35);
        update_post_meta($postId, '_reals_slides', $slideIds);

        update_post_meta($postId, '_reals_hashtags', sanitize_text_field(wp_unslash((string) ($_POST['_reals_hashtags'] ?? ''))));

        foreach (['facebook', 'instagram', 'tiktok', 'linkedin'] as $net) {
            $key = '_reals_caption_' . $net;
            update_post_meta($postId, $key, sanitize_textarea_field(wp_unslash((string) ($_POST[$key] ?? ''))));
        }

        $mode = sanitize_key((string) ($_POST['_reals_schedule_mode'] ?? Scheduler::MODE_IMMEDIATE));
        update_post_meta($postId, '_reals_schedule_mode', $mode);
        update_post_meta($postId, '_reals_schedule_delay', absint($_POST['_reals_schedule_delay'] ?? 30));
        update_post_meta($postId, '_reals_schedule_exact', sanitize_text_field(wp_unslash((string) ($_POST['_reals_schedule_exact'] ?? ''))));

        $accountIds = array_values(array_filter(array_map('absint', (array) ($_POST['_reals_account_ids'] ?? []))));
        update_post_meta($postId, '_reals_account_ids', $accountIds);
        update_post_meta($postId, '_reals_li_link_in_comment', isset($_POST['_reals_li_link_in_comment']) ? 1 : 0);
        update_post_meta(
            $postId,
            \Reals\Media\MediaCleanup::META_DELETE_VIDEO,
            isset($_POST['_reals_delete_video_after_publish']) ? 1 : 0
        );

        // Plánování po uložení meta.
        // Auto (Ihned/slot/…): při každém save publikovaného postu, ale Scheduler::hasActive
        //   přeskočí účty, které už job mají → žádný repost při úpravě textu.
        // Manual (Odeslat na vybrané): force=true.
        $manual = isset($_POST['reals_manual_send']) && (string) $_POST['reals_manual_send'] === '1';
        $statusOk = in_array($post->post_status, ['publish', 'future'], true);
        $canPublishSocial = self::canPublishSocial();

        if ($statusOk && $accountIds !== [] && $canPublishSocial) {
            $pending = (string) get_post_meta($postId, '_reals_autopost_pending', true) !== '';
            $autoMode = ($mode !== 'none' && $mode !== '');
            // Auto i bez pending (Gutenberg často neprojde transition+pending spolehlivě).
            $doSchedule = $manual || $autoMode || $pending;
            if ($doSchedule && ($manual || $autoMode)) {
                $schedMode = !$autoMode ? Scheduler::MODE_IMMEDIATE : $mode;
                $opts = [
                    'mode'  => $schedMode,
                    'force' => (bool) $manual,
                ];
                if ($schedMode === Scheduler::MODE_DELAY) {
                    $opts['delay_seconds'] = absint($_POST['_reals_schedule_delay'] ?? 30) * 60;
                }
                if ($schedMode === Scheduler::MODE_EXACT) {
                    $exact = str_replace('T', ' ', sanitize_text_field(wp_unslash((string) ($_POST['_reals_schedule_exact'] ?? ''))));
                    $opts['exact_at'] = $exact;
                }
                try {
                    $created = (new Scheduler())->schedulePost($postId, $accountIds, $opts);
                    $n = is_array($created) ? count($created) : 0;
                    add_filter('redirect_post_location', static function (string $loc) use ($n, $manual): string {
                        $loc = add_query_arg('reals_sent', $n, $loc);
                        if ($manual) {
                            $loc = add_query_arg('reals_manual', '1', $loc);
                        }
                        return $loc;
                    });
                    if ($n === 0) {
                        Logger::log(0, 'warning', "schedulePost vrátil 0 jobů post=$postId accounts=" . implode(',', $accountIds) . ' force=' . ($manual ? '1' : '0'));
                    }
                    // Auto-flag spotřebován (i když 0 jobů – hasActive / neaktivní účet).
                    if ($pending && !$manual) {
                        delete_post_meta($postId, '_reals_autopost_pending');
                    }
                } catch (\Throwable $e) {
                    if (function_exists('error_log')) {
                        error_log('Reals schedulePost: ' . $e->getMessage());
                    }
                    Logger::log(0, 'error', 'schedulePost exception: ' . $e->getMessage());
                }
            }
        } elseif ($manual && !$canPublishSocial) {
            add_filter('redirect_post_location', static function (string $loc): string {
                return add_query_arg('reals_need_cap', '1', $loc);
            });
        } elseif ($manual && !$statusOk) {
            add_filter('redirect_post_location', static function (string $loc): string {
                return add_query_arg('reals_need_publish', '1', $loc);
            });
        } elseif ($manual && $accountIds === []) {
            add_filter('redirect_post_location', static function (string $loc): string {
                return add_query_arg('reals_need_accounts', '1', $loc);
            });
        }
    }

    /**
     * Jen označí, že příspěvek právě přešel na publish – plánování dělá save() po meta.
     */
    public static function onPublish(string $newStatus, string $oldStatus, \WP_Post $post): void
    {
        if ($newStatus !== 'publish' || $oldStatus === 'publish') {
            return;
        }
        if (!in_array($post->post_type, RealsPostType::supportedPostTypes(), true)) {
            return;
        }

        $postId = (int) $post->ID;
        $mode = (string) get_post_meta($postId, '_reals_schedule_mode', true);
        if ($mode === 'none') {
            return;
        }

        // Gutenberg: meta box přijde až v dalším requestu → pending flag.
        // Cron (future→publish): save_post s formulářem neběží → zkusit ihned z meta.
        update_post_meta($postId, '_reals_autopost_pending', (string) time());

        $accountIds = get_post_meta($postId, '_reals_account_ids', true);
        $accountIds = is_array($accountIds) ? array_values(array_filter(array_map('absint', $accountIds))) : [];
        if ($accountIds === []) {
            return;
        }
        if ($mode === '') {
            $mode = Scheduler::MODE_IMMEDIATE;
        }

        self::runAutopost($postId, $accountIds, $mode, false);
    }

    /**
     * REST after insert – Gutenberg uloží meta až po transition_post_status.
     */
    public static function onRestAfterInsert(\WP_Post $post, \WP_REST_Request $request, bool $creating): void
    {
        if ($post->post_status !== 'publish') {
            return;
        }
        if (!in_array($post->post_type, RealsPostType::supportedPostTypes(), true)) {
            return;
        }
        if (!self::canPublishSocial()) {
            return;
        }
        $postId = (int) $post->ID;
        $mode = (string) get_post_meta($postId, '_reals_schedule_mode', true);
        if ($mode === 'none') {
            delete_post_meta($postId, '_reals_autopost_pending');
            return;
        }
        if ($mode === '') {
            $mode = Scheduler::MODE_IMMEDIATE;
        }
        // Meta z REST body (pokud přišla v tom samém requestu).
        $meta = $request->get_param('meta');
        if (is_array($meta)) {
            if (isset($meta['_reals_account_ids']) && is_array($meta['_reals_account_ids'])) {
                $accountIds = array_values(array_filter(array_map('absint', $meta['_reals_account_ids'])));
                update_post_meta($postId, '_reals_account_ids', $accountIds);
            }
            if (!empty($meta['_reals_schedule_mode'])) {
                $mode = sanitize_key((string) $meta['_reals_schedule_mode']);
                update_post_meta($postId, '_reals_schedule_mode', $mode);
            }
            if (isset($meta['_reals_video_id'])) {
                update_post_meta($postId, '_reals_video_id', absint($meta['_reals_video_id']));
            }
            if (isset($meta['_reals_slides']) && is_array($meta['_reals_slides'])) {
                update_post_meta($postId, '_reals_slides', array_slice(array_values(array_filter(array_map('absint', $meta['_reals_slides']))), 0, 35));
            }
        }
        $accountIds = get_post_meta($postId, '_reals_account_ids', true);
        $accountIds = is_array($accountIds) ? array_values(array_filter(array_map('absint', $accountIds))) : [];
        if ($accountIds === []) {
            // Meta box se uloží až v následujícím requestu – pending pro save().
            update_post_meta($postId, '_reals_autopost_pending', (string) time());
            return;
        }
        self::runAutopost($postId, $accountIds, $mode, false);
    }

    /**
     * @param list<int> $accountIds
     */
    private static function runAutopost(int $postId, array $accountIds, string $mode, bool $force): void
    {
        $opts = ['mode' => $mode === '' ? Scheduler::MODE_IMMEDIATE : $mode, 'force' => $force];
        if ($opts['mode'] === Scheduler::MODE_DELAY) {
            $opts['delay_seconds'] = max(1, (int) get_post_meta($postId, '_reals_schedule_delay', true)) * 60;
        }
        if ($opts['mode'] === Scheduler::MODE_EXACT) {
            $opts['exact_at'] = (string) get_post_meta($postId, '_reals_schedule_exact', true);
        }
        try {
            (new Scheduler())->schedulePost($postId, $accountIds, $opts);
        } catch (\Throwable $e) {
            if (function_exists('error_log')) {
                error_log('Reals autopost: ' . $e->getMessage());
            }
            Logger::log(0, 'error', 'autopost: ' . $e->getMessage());
            return;
        }
        delete_post_meta($postId, '_reals_autopost_pending');
    }


    public static function canPublishSocial(): bool
    {
        return current_user_can('reals_publish_social')
            || current_user_can('manage_options')
            || current_user_can('edit_others_posts');
    }


    /**
     * AJAX odeslání – spolehlivé v Gutenbergu (nezávisí na klasickém save_post).
     */
    public static function ajaxSendSelected(): void
    {
        if (!check_ajax_referer('reals_send_selected', 'nonce', false)) {
            wp_send_json_error(['message' => 'Neplatný nonce.'], 403);
        }
        $postId = absint($_POST['post_id'] ?? 0);
        if ($postId <= 0 || !current_user_can('edit_post', $postId)) {
            wp_send_json_error(['message' => 'Nedostatečná oprávnění.'], 403);
        }
        if (!self::canPublishSocial()) {
            wp_send_json_error(['message' => 'Chybí oprávnění reals_publish_social (kontaktujte admina).'], 403);
        }
        $post = get_post($postId);
        if ($post === null || !in_array($post->post_type, RealsPostType::supportedPostTypes(), true)) {
            wp_send_json_error(['message' => 'Neplatný příspěvek.'], 400);
        }
        if (!in_array($post->post_status, ['publish', 'future'], true)) {
            wp_send_json_error(['message' => 'Příspěvek musí být publikovaný (nebo naplánovaný). Nejdřív klikněte na Publikovat.'], 400);
        }

        // Ulož meta z editoru
        $videoId = absint($_POST['_reals_video_id'] ?? 0);
        update_post_meta($postId, '_reals_video_id', $videoId);
        $slidesRaw = sanitize_text_field(wp_unslash((string) ($_POST['_reals_slides'] ?? '')));
        $slideIds  = array_values(array_filter(array_map('absint', $slidesRaw !== '' ? explode(',', $slidesRaw) : [])));
        update_post_meta($postId, '_reals_slides', array_slice($slideIds, 0, 35));
        update_post_meta($postId, '_reals_hashtags', sanitize_text_field(wp_unslash((string) ($_POST['_reals_hashtags'] ?? ''))));
        foreach (['facebook', 'instagram', 'tiktok', 'linkedin'] as $net) {
            $key = '_reals_caption_' . $net;
            update_post_meta($postId, $key, sanitize_textarea_field(wp_unslash((string) ($_POST[$key] ?? ''))));
        }
        $mode = sanitize_key((string) ($_POST['_reals_schedule_mode'] ?? Scheduler::MODE_IMMEDIATE));
        if ($mode === '' || $mode === 'none') {
            $mode = Scheduler::MODE_IMMEDIATE;
        }
        update_post_meta($postId, '_reals_schedule_mode', $mode);
        update_post_meta($postId, '_reals_schedule_delay', absint($_POST['_reals_schedule_delay'] ?? 30));
        update_post_meta($postId, '_reals_schedule_exact', sanitize_text_field(wp_unslash((string) ($_POST['_reals_schedule_exact'] ?? ''))));
        $accountIds = array_values(array_filter(array_map('absint', (array) ($_POST['_reals_account_ids'] ?? []))));
        update_post_meta($postId, '_reals_account_ids', $accountIds);
        update_post_meta($postId, '_reals_li_link_in_comment', isset($_POST['_reals_li_link_in_comment']) && (string) $_POST['_reals_li_link_in_comment'] === '1' ? 1 : 0);
        update_post_meta(
            $postId,
            \Reals\Media\MediaCleanup::META_DELETE_VIDEO,
            isset($_POST['_reals_delete_video_after_publish']) && (string) $_POST['_reals_delete_video_after_publish'] === '1' ? 1 : 0
        );

        if ($accountIds === []) {
            wp_send_json_error(['message' => 'Zaškrtněte alespoň jeden účet.']);
        }

        $format = FormatDetector::detect($postId);
        Logger::log(0, 'info', "AJAX send post=$postId format=$format accounts=" . implode(',', $accountIds) . " video=$videoId");

        $opts = ['mode' => $mode, 'force' => true];
        if ($mode === Scheduler::MODE_DELAY) {
            $opts['delay_seconds'] = absint($_POST['_reals_schedule_delay'] ?? 30) * 60;
        }
        if ($mode === Scheduler::MODE_EXACT) {
            $opts['exact_at'] = str_replace('T', ' ', sanitize_text_field(wp_unslash((string) ($_POST['_reals_schedule_exact'] ?? ''))));
        }

        try {
            $created = (new Scheduler())->schedulePost($postId, $accountIds, $opts);
        } catch (\Throwable $e) {
            Logger::log(0, 'error', 'AJAX schedulePost: ' . $e->getMessage());
            wp_send_json_error(['message' => 'Chyba plánování: ' . $e->getMessage()]);
        }

        $n = is_array($created) ? count($created) : 0;
        if ($n === 0) {
            Logger::log(0, 'warning', "AJAX schedulePost vrátil 0 jobů post=$postId");
            wp_send_json_error([
                'message' => 'Nebyl vytvořen žádný job. Zkontrolujte: účet active, Action Scheduler, Diagnostiku. Formát: ' . $format,
                'format'  => $format,
                'accounts'=> $accountIds,
            ]);
        }

        wp_send_json_success([
            'message' => sprintf('Naplánováno jobů: %d (formát: %s).', $n, $format),
            'jobs'    => $created,
            'format'  => $format,
            'count'   => $n,
        ]);
    }

    public static function handleSendSelected(): void
    {
        $postId = absint($_POST['post_id'] ?? 0);
        if ($postId <= 0 || !isset($_POST['reals_meta_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash((string) $_POST['reals_meta_nonce'])), self::NONCE)) {
            wp_die(esc_html__('Neplatný požadavek.', 'reals-social'), 403);
        }
        if (!current_user_can('edit_post', $postId)) {
            wp_die(esc_html__('Nedostatečná oprávnění.', 'reals-social'), 403);
        }
        if (!self::canPublishSocial()) {
            wp_die(esc_html__('Nemáte oprávnění publikovat na sociální sítě.', 'reals-social'), 403);
        }
        $post = get_post($postId);
        if ($post === null || !in_array($post->post_type, RealsPostType::supportedPostTypes(), true)) {
            wp_die(esc_html__('Neplatný příspěvek.', 'reals-social'), 400);
        }

        $videoId = absint($_POST['_reals_video_id'] ?? 0);
        update_post_meta($postId, '_reals_video_id', $videoId);
        $slidesRaw = sanitize_text_field(wp_unslash((string) ($_POST['_reals_slides'] ?? '')));
        $slideIds  = array_values(array_filter(array_map('absint', $slidesRaw !== '' ? explode(',', $slidesRaw) : [])));
        update_post_meta($postId, '_reals_slides', array_slice($slideIds, 0, 35));
        update_post_meta($postId, '_reals_hashtags', sanitize_text_field(wp_unslash((string) ($_POST['_reals_hashtags'] ?? ''))));
        foreach (['facebook', 'instagram', 'tiktok', 'linkedin'] as $net) {
            $key = '_reals_caption_' . $net;
            update_post_meta($postId, $key, sanitize_textarea_field(wp_unslash((string) ($_POST[$key] ?? ''))));
        }
        $mode = sanitize_key((string) ($_POST['_reals_schedule_mode'] ?? Scheduler::MODE_IMMEDIATE));
        if ($mode === 'none') {
            $mode = Scheduler::MODE_IMMEDIATE;
        }
        update_post_meta($postId, '_reals_schedule_mode', $mode);
        update_post_meta($postId, '_reals_schedule_delay', absint($_POST['_reals_schedule_delay'] ?? 30));
        update_post_meta($postId, '_reals_schedule_exact', sanitize_text_field(wp_unslash((string) ($_POST['_reals_schedule_exact'] ?? ''))));

        $accountIds = array_values(array_filter(array_map('absint', (array) ($_POST['_reals_account_ids'] ?? []))));
        update_post_meta($postId, '_reals_account_ids', $accountIds);
        update_post_meta($postId, '_reals_li_link_in_comment', isset($_POST['_reals_li_link_in_comment']) ? 1 : 0);
        update_post_meta(
            $postId,
            \Reals\Media\MediaCleanup::META_DELETE_VIDEO,
            isset($_POST['_reals_delete_video_after_publish']) ? 1 : 0
        );

        $opts = ['mode' => $mode, 'force' => true];
        if ($mode === Scheduler::MODE_DELAY) {
            $opts['delay_seconds'] = absint($_POST['_reals_schedule_delay'] ?? 30) * 60;
        }
        if ($mode === Scheduler::MODE_EXACT) {
            $opts['exact_at'] = str_replace('T', ' ', sanitize_text_field(wp_unslash((string) ($_POST['_reals_schedule_exact'] ?? ''))));
        }

        $created = [];
        if ($accountIds !== []) {
            try {
                $created = (new Scheduler())->schedulePost($postId, $accountIds, $opts);
            } catch (\Throwable $e) {
                if (function_exists('error_log')) {
                    error_log('Reals send selected: ' . $e->getMessage());
                }
            }
        }

        $redirect = get_edit_post_link($postId, 'raw') ?: admin_url();
        $redirect = add_query_arg(['reals_sent' => count($created)], $redirect);
        wp_safe_redirect($redirect);
        exit;
    }

    public static function handleCancelJob(): void
    {
        $jobId  = absint($_GET['job_id'] ?? 0);
        $postId = absint($_GET['post_id'] ?? 0);
        if ($jobId <= 0 || !isset($_GET['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash((string) $_GET['_wpnonce'])), 'reals_cancel_' . $jobId)) {
            wp_die(esc_html__('Neplatný požadavek.', 'reals-social'), 403);
        }
        if (!current_user_can('edit_post', $postId)) {
            wp_die(esc_html__('Nedostatečná oprávnění.', 'reals-social'), 403);
        }
        $job = (new JobRepository())->find($jobId);
        if ($job === null || (int) $job['post_id'] !== $postId) {
            wp_die(esc_html__('Job nepatří k tomuto příspěvku.', 'reals-social'), 403);
        }
        (new Scheduler())->cancelJob($jobId);
        wp_safe_redirect(get_edit_post_link($postId, 'raw') ?: admin_url());
        exit;
    }

    public static function handleRetry(): void
    {
        $jobId  = absint($_GET['job_id'] ?? 0);
        $postId = absint($_GET['post_id'] ?? 0);
        if ($jobId <= 0 || !isset($_GET['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash((string) $_GET['_wpnonce'])), 'reals_retry_' . $jobId)) {
            wp_die(esc_html__('Neplatný požadavek.', 'reals-social'), 403);
        }
        if (!current_user_can('edit_post', $postId)) {
            wp_die(esc_html__('Nedostatečná oprávnění.', 'reals-social'), 403);
        }
        $job = (new JobRepository())->find($jobId);
        if ($job === null || (int) $job['post_id'] !== $postId) {
            wp_die(esc_html__('Job nepatří k tomuto příspěvku.', 'reals-social'), 403);
        }
        (new Scheduler())->retryJob($jobId);
        wp_safe_redirect(get_edit_post_link($postId, 'raw') ?: admin_url());
        exit;
    }

    private static function formatLabel(string $format, int $slides): string
    {
        return match ($format) {
            FormatDetector::FORMAT_VIDEO    => __('Detekováno: Krátké video (Reels / TikTok)', 'reals-social'),
            FormatDetector::FORMAT_CAROUSEL => sprintf(
                /* translators: %d number of slides */
                __('Detekováno: Prezentace (%d slajdů)', 'reals-social'),
                $slides
            ),
            default => __('Detekováno: Článek / odkaz', 'reals-social'),
        };
    }
}
