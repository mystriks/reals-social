<?php
declare(strict_types=1);

namespace Reals\Admin;

use Reals\Accounts\AccountRepository;
use Reals\Media\CaptionTemplate;
use Reals\Media\FormatDetector;
use Reals\PostType\RealsPostType;

/**
 * REST endpoint pro živý náhled popisků (CaptionTemplate) a formátu.
 * GET/POST /wp-json/reals/v1/preview
 */
final class PreviewController
{
    public static function register(): void
    {
        add_action('rest_api_init', [self::class, 'routes']);
    }

    public static function routes(): void
    {
        register_rest_route('reals/v1', '/preview', [
            'methods'             => ['GET', 'POST'],
            'callback'            => [self::class, 'handle'],
            'permission_callback' => static function (): bool {
                return current_user_can('edit_posts');
            },
            'args'                => [
                'post_id'  => ['type' => 'integer', 'required' => true, 'minimum' => 1],
                'network'  => ['type' => 'string', 'required' => false, 'default' => 'instagram'],
                'title'    => ['type' => 'string', 'required' => false],
                'excerpt'  => ['type' => 'string', 'required' => false],
                'hashtags' => ['type' => 'string', 'required' => false],
                'caption'  => ['type' => 'string', 'required' => false],
                'format'   => ['type' => 'string', 'required' => false],
                'video_id' => ['type' => 'integer', 'required' => false],
                'slides'   => ['type' => 'string', 'required' => false],
            ],
        ]);
    }

    /**
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function handle(\WP_REST_Request $request)
    {
        $postId = (int) $request->get_param('post_id');
        if ($postId <= 0 || !current_user_can('edit_post', $postId)) {
            return new \WP_Error('forbidden', 'Nedostatečná oprávnění.', ['status' => 403]);
        }

        $post = get_post($postId);
        if ($post === null || !in_array($post->post_type, RealsPostType::supportedPostTypes(), true)) {
            return new \WP_Error('invalid_post', 'Neplatný příspěvek.', ['status' => 400]);
        }

        $network = strtolower((string) ($request->get_param('network') ?: 'instagram'));
        if (!in_array($network, ['facebook', 'instagram', 'tiktok', 'linkedin'], true)) {
            $network = 'instagram';
        }

        // Detekce formátu z parametrů (draft stav v editoru) nebo z meta.
        $videoId = (int) ($request->get_param('video_id') ?? get_post_meta($postId, '_reals_video_id', true));
        $slidesRaw = $request->get_param('slides');
        if ($slidesRaw === null || $slidesRaw === '') {
            $slidesMeta = get_post_meta($postId, '_reals_slides', true);
            $slideIds = is_array($slidesMeta) ? $slidesMeta : [];
        } else {
            $slideIds = array_values(array_filter(array_map('absint', explode(',', (string) $slidesRaw))));
        }

        $formatParam = (string) ($request->get_param('format') ?? '');
        $format = match (true) {
            $formatParam !== ''   => $formatParam,
            $videoId > 0          => FormatDetector::FORMAT_VIDEO,
            count($slideIds) >= 2 => FormatDetector::FORMAT_CAROUSEL,
            count($slideIds) === 1 => FormatDetector::FORMAT_IMAGE,
            default               => FormatDetector::FORMAT_ARTICLE,
        };

        $title = $request->get_param('title');
        $title = is_string($title) && $title !== '' ? $title : (string) $post->post_title;

        $excerpt = $request->get_param('excerpt');
        if (!is_string($excerpt) || $excerpt === '') {
            $excerpt = $post->post_excerpt !== ''
                ? $post->post_excerpt
                : wp_trim_words(wp_strip_all_tags($post->post_content), 40, '…');
        }

        $hashtags = $request->get_param('hashtags');
        $hashtags = is_string($hashtags) ? $hashtags : (string) get_post_meta($postId, '_reals_hashtags', true);

        $customCaption = $request->get_param('caption');
        $customCaption = is_string($customCaption) ? $customCaption : (string) get_post_meta($postId, '_reals_caption_' . $network, true);

        // Dočasně nastav meta pro CaptionTemplate (bez zápisu do DB – použijeme přímé sestavení).
        $caption = self::buildCaptionPreview(
            $postId,
            $network,
            $format,
            $title,
            $excerpt,
            $hashtags,
            $customCaption
        );

        $limit = CaptionTemplate::charLimit($network, $format);
        $len   = function_exists('mb_strlen') ? mb_strlen($caption, 'UTF-8') : strlen($caption);

        // Media URLs pro náhled (server attachment URLs; client may also send image_urls).
        $media = self::mediaPreview($videoId, $slideIds, $postId, $format);
        $clientUrls = $request->get_param('image_urls');
        if (is_array($clientUrls) && $clientUrls !== []) {
            $safe = [];
            foreach ($clientUrls as $u) {
                if (!is_string($u) || $u === '') {
                    continue;
                }
                $u = esc_url_raw($u);
                if ($u !== '') {
                    $safe[] = $u;
                }
            }
            if ($safe !== []) {
                if (count($safe) >= 2 || $format === FormatDetector::FORMAT_CAROUSEL) {
                    $media = ['type' => 'carousel', 'images' => $safe];
                } elseif ($format === FormatDetector::FORMAT_ARTICLE) {
                    $media['thumb'] = $safe[0];
                }
            }
        }

        // Účty pro hlavičku náhledu.
        $accounts = [];
        $repo = new AccountRepository();
        foreach ($repo->all() as $acc) {
            if (($acc['network'] ?? '') !== $network) {
                continue;
            }
            $accounts[] = [
                'id'     => (int) $acc['id'],
                'label'  => (string) ($acc['label'] ?? ''),
                'status' => (string) ($acc['status'] ?? ''),
            ];
        }

        $warnings = [];
        if ($format === FormatDetector::FORMAT_CAROUSEL) {
            $n = count($slideIds);
            if ($network === 'instagram' && $n > FormatDetector::IG_CAROUSEL_MAX) {
                $warnings[] = sprintf(
                    'Instagram carousel ořízne na %d snímků (máte %d).',
                    FormatDetector::IG_CAROUSEL_MAX,
                    $n
                );
            }
            if ($network === 'tiktok' && $n > FormatDetector::TT_PHOTO_MAX) {
                $warnings[] = sprintf(
                    'TikTok Photo Mode max %d snímků (máte %d).',
                    FormatDetector::TT_PHOTO_MAX,
                    $n
                );
            }
        }

        return new \WP_REST_Response([
            'format'       => $format,
            'network'      => $network,
            'caption'      => $caption,
            'caption_len'  => $len,
            'caption_max'  => $limit,
            'title'        => $title,
            'media'        => $media,
            'accounts'     => $accounts,
            'site_name'    => (string) get_bloginfo('name'),
            'permalink'    => (string) get_permalink($postId),
            'warnings'     => $warnings,
        ], 200);
    }

    private static function buildCaptionPreview(
        int $postId,
        string $network,
        string $format,
        string $title,
        string $excerpt,
        string $hashtags,
        string $customCaption
    ): string {
        // Stejná logika jako CaptionTemplate::build() – individuální popisek má přednost,
        // jinak globální šablona {title}/{excerpt}/{url}/{hashtags}.
        $customCaption = trim($customCaption);
        $defaults = \Reals\Settings\Options::defaults();
        $template = $customCaption !== ''
            ? $customCaption
            : (string) ($defaults['caption_template'] ?? "{title}\n\n{excerpt}\n\n{url}\n\n{hashtags}");
        if (trim($template) === '') {
            $template = "{title}\n\n{excerpt}\n\n{url}\n\n{hashtags}";
        }

        $title   = html_entity_decode(trim($title), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $excerpt = html_entity_decode(trim($excerpt), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $url     = (string) get_permalink($postId);
        if ($url === '' || $url === false) {
            $url = home_url('/?p=' . $postId);
        }
        $tags = CaptionTemplate::formatHashtagString($hashtags);
        if ($tags === '' && !empty($defaults['default_hashtags'])) {
            $tags = CaptionTemplate::formatHashtagString((string) $defaults['default_hashtags']);
        }

        $caption = str_replace(
            ['{title}', '{excerpt}', '{url}', '{hashtags}'],
            [$title, $excerpt, $url, $tags],
            $template
        );

        $caption = preg_replace("/[ \t]+\n/", "\n", $caption) ?? $caption;
        $caption = preg_replace("/\n{3,}/", "\n\n", $caption) ?? $caption;
        $caption = trim($caption);
        $caption = CaptionTemplate::normalizeHashtags($caption);

        if ($network === 'instagram') {
            $caption = CaptionTemplate::stripUrls($caption);
        }

        $maxTags = match ($network) {
            'instagram' => CaptionTemplate::IG_MAX_HASHTAGS,
            'linkedin'  => CaptionTemplate::LI_MAX_HASHTAGS,
            default     => 100,
        };
        $caption = CaptionTemplate::limitHashtags($caption, $maxTags);

        $limit = CaptionTemplate::charLimit($network, $format);
        return CaptionTemplate::truncateAtWord($caption, $limit);
    }

    /**
     * @param list<int> $slideIds
     * @return array{type:string, video_url?:string, images?:list<string>, thumb?:string}
     */
    private static function mediaPreview(int $videoId, array $slideIds, int $postId, string $format): array
    {
        if ($format === FormatDetector::FORMAT_VIDEO && $videoId > 0) {
            $url = wp_get_attachment_url($videoId);
            $thumb = wp_get_attachment_image_url($videoId, 'medium')
                ?: wp_get_attachment_image_url($videoId, 'thumbnail');
            return [
                'type'      => 'video',
                'video_url' => is_string($url) ? $url : '',
                'thumb'     => is_string($thumb) ? $thumb : '',
            ];
        }

        if ($format === FormatDetector::FORMAT_CAROUSEL && $slideIds !== []) {
            $images = [];
            foreach (array_slice($slideIds, 0, 35) as $id) {
                $u = wp_get_attachment_image_url($id, 'medium_large')
                    ?: wp_get_attachment_image_url($id, 'medium')
                    ?: wp_get_attachment_image_url($id, 'large')
                    ?: wp_get_attachment_url($id);
                if (is_string($u) && $u !== '') {
                    $images[] = $u;
                }
            }
            return ['type' => 'carousel', 'images' => $images];
        }

        $thumbId = (int) get_post_thumbnail_id($postId);
        $thumb = $thumbId > 0 ? wp_get_attachment_image_url($thumbId, 'medium') : '';
        return [
            'type'  => 'article',
            'thumb' => is_string($thumb) ? $thumb : '',
        ];
    }
}
