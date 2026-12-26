<?php
declare(strict_types=1);

namespace Reals\Network;

use Reals\Media\ImageConverter;

use Reals\Auth\TokenRefresher;
use Reals\Logging\Logger;
use Reals\Media\FormatDetector;
use Reals\Settings\Options;

/**
 * Publikování na TikTok (Content Posting API v2).
 *
 * - Video: Direct Post (PULL_FROM_URL / FILE_UPLOAD)
 * - Photo Mode: media_type=PHOTO, 2–35 obrázků
 *
 * Status polling přes checkPublishStatus() – připraveno pro PollJob.
 */
class TikTokPublisher implements PublisherInterface
{
    private const API_BASE = 'https://open.tiktokapis.com';

    public function __construct(
        private readonly HttpClient $http = new HttpClient(),
    ) {}

    /** @param array<string,mixed> $job @param array<string,mixed> $account */
    public function publish(array $job, array $account): PublishResult
    {
        $token = TokenRefresher::getValidToken($account);
        if ($token === null || $token === '') {
            throw new ApiException('Chybí platný TikTok token.', 401, 'token_missing', false);
        }

        $format  = (string) ($job['format'] ?? FormatDetector::FORMAT_VIDEO);
        $caption = (string) ($job['caption'] ?? '');
        $jobId   = (int) ($job['id'] ?? 0);
        $postId  = (int) ($job['post_id'] ?? 0);
        $payload = is_array($job['payload'] ?? null) ? $job['payload'] : [];
        $payload = $this->mergePostTikTokSettings($payload, $postId);

        // Creator info – povinné pro validaci privacy/interaction flags.
        $creator = $this->queryCreatorInfo($token, $jobId);

        if (array_key_exists('can_post', $creator) && !(bool) $creator['can_post']) {
            throw new ApiException(
                'TikTok: tento účet teď nemůže publikovat (limit postů). Zkuste to později.',
                0,
                'tt_can_post_false',
                true
            );
        }
        $maxDur = (int) ($creator['max_video_post_duration_sec'] ?? 0);
        if ($format === FormatDetector::FORMAT_VIDEO && $maxDur > 0) {
            $dur = (float) ($payload['duration_sec'] ?? 0);
            if ($dur > 0 && $dur > $maxDur + 0.5) {
                throw new ApiException(
                    sprintf('TikTok: video je delší (%ss) než povolené maximum creatora (%ss).', (string) $dur, (string) $maxDur),
                    0,
                    'tt_duration_exceeded',
                    false
                );
            }
        }

        Logger::log($jobId, 'info', "TT publish start format=$format");

        return match ($format) {
            FormatDetector::FORMAT_CAROUSEL => $this->initPhotoPost($token, $caption, $payload, $creator, $jobId),
            FormatDetector::FORMAT_IMAGE    => throw new ApiException(
                'TikTok Photo Mode vyžaduje 2–35 obrázků. Jeden obrázek na TikTok neodešlete – přidejte další snímek nebo použijte video.',
                0,
                'tt_single_image',
                false
            ),
            default                         => $this->initVideoPost($token, $caption, $payload, $creator, $jobId),
        };
    }

    /**
     * GET creator_info/query – privacy options a povolené interakce.
     * @return array<string,mixed>
     */
    public function queryCreatorInfo(string $token, int $jobId = 0): array
    {
        $body = $this->http->request(
            'POST',
            self::API_BASE . '/v2/post/publish/creator_info/query/',
            [],
            null,
            ['Authorization' => 'Bearer ' . $token],
            null,
            null,
            30
        );
        // TikTok v2: data je v "data"
        $data = is_array($body['data'] ?? null) ? $body['data'] : $body;
        Logger::log($jobId, 'debug', 'TT creator_info ok', [
            'privacy_level_options' => $data['privacy_level_options'] ?? [],
            'comment_disabled'      => $data['comment_disabled'] ?? null,
        ]);
        return $data;
    }

    /**
     * Direct Post video – PULL_FROM_URL (preferováno) nebo FILE_UPLOAD init.
     * @param array<string,mixed> $payload  video_url | video_path+file_size, privacy_level?
     * @param array<string,mixed> $creator
     */
    private function initVideoPost(string $token, string $caption, array $payload, array $creator, int $jobId): PublishResult
    {
        $privacy = $this->resolvePrivacy($payload, $creator);
        $postInfo = $this->buildPostInfo($caption, $privacy, $creator, $payload);

        $videoUrl  = (string) ($payload['video_url'] ?? '');
        $videoPath = (string) ($payload['video_path'] ?? '');
        $fileSize  = (int) ($payload['file_size'] ?? 0);

        $source = [];
        if ($videoUrl !== '') {
            $source = [
                'source_info' => [
                    'source'    => 'PULL_FROM_URL',
                    'video_url' => $videoUrl,
                ],
            ];
        } elseif ($videoPath !== '' && is_readable($videoPath)) {
            $fileSize = $fileSize > 0 ? $fileSize : (int) filesize($videoPath);
            $source = [
                'source_info' => [
                    'source'        => 'FILE_UPLOAD',
                    'video_size'    => $fileSize,
                    'chunk_size'    => $fileSize, // single chunk
                    'total_chunk_count' => 1,
                ],
            ];
        } else {
            throw new ApiException('TikTok video vyžaduje video_url nebo video_path.', 0, 'missing_video', false);
        }

        $body = $this->http->postJson(
            self::API_BASE . '/v2/post/publish/video/init/',
            array_merge(['post_info' => $postInfo], $source),
            ['Authorization' => 'Bearer ' . $token],
            60
        );

        $data = is_array($body['data'] ?? null) ? $body['data'] : $body;
        $publishId = (string) ($data['publish_id'] ?? '');
        $uploadUrl = (string) ($data['upload_url'] ?? '');

        if ($publishId === '') {
            throw new ApiException('TikTok video/init nevrátil publish_id.', 0, 'no_publish_id', false);
        }

        // FILE_UPLOAD → nahrát binární data
        if ($uploadUrl !== '' && $videoPath !== '' && is_readable($videoPath)) {
            $binary = file_get_contents($videoPath);
            if ($binary === false) {
                throw new ApiException('Nelze načíst video pro TikTok upload.', 0, 'file_read', false);
            }
            $this->http->request(
                'PUT',
                $uploadUrl,
                [],
                null,
                [
                    'Content-Type'   => 'video/mp4',
                    'Content-Length' => (string) $fileSize,
                    'Content-Range'  => 'bytes 0-' . ($fileSize - 1) . '/' . $fileSize,
                ],
                null,
                $binary,
                300
            );
            Logger::log($jobId, 'debug', "TT FILE_UPLOAD done publish_id=$publishId");
        }

        Logger::log($jobId, 'info', "TT video init publish_id=$publishId – čeká na polling");
        return new PublishResult(
            PublishResult::STATUS_PROCESSING,
            null,
            null,
            null,
            ['publish_id' => $publishId, 'upload_url' => $uploadUrl ?: null]
        );
    }

    /**
     * Photo Mode (carousel 2–35).
     * @param array<string,mixed> $payload  image_urls: list<string>
     * @param array<string,mixed> $creator
     */
    private function initPhotoPost(string $token, string $caption, array $payload, array $creator, int $jobId): PublishResult
    {
        $urls = $this->resolvePhotoUrls($payload, $jobId);
        if (count($urls) < 2) {
            throw new ApiException('TikTok Photo Mode vyžaduje 2–35 obrázků (attachment_ids).', 0, 'invalid_payload', false);
        }
        $urls = array_values(array_slice($urls, 0, 35));

        $privacy = $this->resolvePrivacy($payload, $creator);
        $postInfo = $this->buildPhotoPostInfo($caption, $privacy, $creator, $payload);

        $body = $this->http->postJson(
            self::API_BASE . '/v2/post/publish/content/init/',
            [
                'post_info'   => $postInfo,
                'source_info' => [
                    'source'            => 'PULL_FROM_URL',
                    'photo_cover_index' => (int) ($payload['photo_cover_index'] ?? 0),
                    'photo_images'      => $urls,
                ],
                'post_mode'   => 'DIRECT_POST',
                'media_type'  => 'PHOTO',
            ],
            ['Authorization' => 'Bearer ' . $token],
            60
        );

        $data = is_array($body['data'] ?? null) ? $body['data'] : $body;
        $publishId = (string) ($data['publish_id'] ?? '');
        if ($publishId === '') {
            throw new ApiException('TikTok content/init (PHOTO) nevrátil publish_id.', 0, 'no_publish_id', false);
        }

        Logger::log($jobId, 'info', "TT photo init publish_id=$publishId – čeká na polling");
        return new PublishResult(
            PublishResult::STATUS_PROCESSING,
            null,
            null,
            null,
            ['publish_id' => $publishId, 'media_type' => 'PHOTO']
        );
    }

    /**
     * Polling stavu publikování.
     * @return array{status:string, fail_reason?:string, publicaly_available_post_id?:list<string>}
     */
    public function checkPublishStatus(string $publishId, array $account): array
    {
        $token = TokenRefresher::getValidToken($account);
        if ($token === null) {
            throw new ApiException('Chybí token pro TT polling.', 401, 'token_missing', false);
        }

        $body = $this->http->postJson(
            self::API_BASE . '/v2/post/publish/status/fetch/',
            ['publish_id' => $publishId],
            ['Authorization' => 'Bearer ' . $token]
        );

        $data = is_array($body['data'] ?? null) ? $body['data'] : $body;
        return [
            'status'      => (string) ($data['status'] ?? ''),
            'fail_reason' => isset($data['fail_reason']) ? (string) $data['fail_reason'] : null,
            'post_ids'    => $data['publicaly_available_post_id'] ?? $data['publicly_available_post_id'] ?? [],
        ];
    }

    /**
     * Dokončí polling: PUBLISH_COMPLETE → published, FAILED → failed, jinak null (ještě běží).
     */
    public function finalizePublish(string $publishId, array $account, int $jobId = 0): ?PublishResult
    {
        $st = $this->checkPublishStatus($publishId, $account);
        $status = strtoupper($st['status']);

        if ($status === 'PUBLISH_COMPLETE') {
            $postIds = is_array($st['post_ids']) ? $st['post_ids'] : [];
            $remoteId = isset($postIds[0]) ? (string) $postIds[0] : $publishId;
            Logger::log($jobId, 'info', "TT published remote_id=$remoteId");
            return new PublishResult(
                PublishResult::STATUS_PUBLISHED,
                $remoteId,
                null,
                null,
                ['publish_id' => $publishId, 'post_ids' => $postIds]
            );
        }

        if (in_array($status, ['FAILED', 'PUBLISH_FAILED'], true)) {
            $msg = $st['fail_reason'] ?? "TikTok status=$status";
            Logger::log($jobId, 'error', $msg);
            return new PublishResult(PublishResult::STATUS_FAILED, null, null, null, ['publish_id' => $publishId], $msg);
        }

        // PROCESSING_UPLOAD, PROCESSING_DOWNLOAD, SEND_TO_USER_INBOX, …
        return null;
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $creator
     */
    private function resolvePrivacy(array $payload, array $creator): string
    {
        $requested = (string) ($payload['privacy_level'] ?? '');
        $allowed   = $creator['privacy_level_options'] ?? null;

        // Guidelines: uživatel musí privacy zvolit ručně (žádný tichý default v UX).
        // Backend: prázdná hodnota = chyba, ne automatické SELF_ONLY.
        if ($requested === '') {
            throw new ApiException(
                'TikTok: zvolte úroveň soukromí (privacy_level).',
                0,
                'privacy_required',
                false
            );
        }

        if (is_array($allowed) && $allowed !== []) {
            if (in_array($requested, $allowed, true)) {
                return $requested;
            }
            throw new ApiException(
                'TikTok: zvolená privacy není pro tento účet povolena: ' . $requested,
                0,
                'privacy_not_allowed',
                false
            );
        }

        return $requested;
    }

    /**
     * Per-post meta (_reals_tiktok_*) má přednost před globálními defaults.
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function mergePostTikTokSettings(array $payload, int $postId): array
    {
        $defaults = Options::defaults();

        if ($postId > 0) {
            $priv = get_post_meta($postId, '_reals_tiktok_privacy', true);
            if (is_string($priv) && $priv !== '') {
                $payload['privacy_level'] = $priv;
            }
            $dc = get_post_meta($postId, '_reals_tiktok_disable_comment', true);
            if ($dc !== '' && $dc !== null) {
                $payload['disable_comment'] = (int) $dc;
            }
            $dd = get_post_meta($postId, '_reals_tiktok_disable_duet', true);
            if ($dd !== '' && $dd !== null) {
                $payload['disable_duet'] = (int) $dd;
            }
        }

        // privacy_level nech prázdné → resolvePrivacy vyžaduje explicitní volbu (audit UX).
        if (!array_key_exists('disable_comment', $payload)) {
            $payload['disable_comment'] = (int) ($defaults['tiktok_disable_comment'] ?? 0);
        }
        if (!array_key_exists('disable_duet', $payload)) {
            $payload['disable_duet'] = (int) ($defaults['tiktok_disable_duet'] ?? 0);
        }

        return $payload;
    }

    /**
     * @param array<string,mixed> $creator
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function buildPostInfo(string $caption, string $privacy, array $creator, array $payload): array
    {
        $disableComment = !empty($payload['disable_comment'])
            || !empty($creator['comment_disabled']);

        // disable_duet z post meta / payload; creator.duet_disabled = účet nemá duety vůbec.
        $disableDuet = !empty($payload['disable_duet'])
            || !empty($creator['duet_disabled']);

        $disableStitch = !empty($payload['disable_stitch'])
            || !empty($creator['stitch_disabled']);

        $info = [
            'title'           => $caption,
            'privacy_level'   => $privacy,
            'disable_duet'    => (bool) $disableDuet,
            'disable_comment' => (bool) $disableComment,
            'disable_stitch'  => (bool) $disableStitch,
        ];

        // Commercial content disclosure (Direct Post audit UX).
        $brandOrganic = !empty($payload['brand_organic_toggle']);
        $brandContent = !empty($payload['brand_content_toggle']);
        if ($brandOrganic || $brandContent) {
            $info['brand_organic_toggle'] = (bool) $brandOrganic;
            $info['brand_content_toggle'] = (bool) $brandContent;
        }

        return $info;
    }

    /**
     * @param array<string,mixed> $payload
     * @return list<string>
     */
    private function resolvePhotoUrls(array $payload, int $jobId): array
    {
        $ids = $payload['attachment_ids'] ?? [];
        if (is_array($ids) && $ids !== []) {
            $urls = [];
            foreach ($ids as $id) {
                $jpeg = ImageConverter::toJpeg((int) $id, $jobId);
                if ($jpeg === null) {
                    continue;
                }
                $url = $this->pathToPublicUrl($jpeg);
                if ($url !== null) {
                    $urls[] = $url;
                }
            }
            if ($urls !== []) {
                return $urls;
            }
        }
        if (!empty($payload['image_urls']) && is_array($payload['image_urls'])) {
            return array_values(array_map('strval', $payload['image_urls']));
        }
        return [];
    }

    private function pathToPublicUrl(string $path): ?string
    {
        $upload = wp_upload_dir();
        if (!empty($upload['error'])) {
            return null;
        }
        $basedir = trailingslashit($upload['basedir']);
        $baseurl = trailingslashit($upload['baseurl']);
        if (str_starts_with($path, $basedir)) {
            return $baseurl . ltrim(substr($path, strlen($basedir)), '/');
        }
        $url = wp_get_attachment_url(attachment_url_to_postid($path) ?: 0);
        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * Photo posts: title (max ~90) + description; bez disable_duet/stitch.
     * @param array<string,mixed> $creator
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function buildPhotoPostInfo(string $caption, string $privacy, array $creator, array $payload): array
    {
        $title = $caption;
        // Titulek: první řádek / max 90 znaků (TikTok photo).
        $nl = strpos($title, "\n");
        if ($nl !== false) {
            $title = substr($title, 0, $nl);
        }
        if (function_exists('mb_substr')) {
            $title = mb_substr($title, 0, 90, 'UTF-8');
        } else {
            $title = substr($title, 0, 90);
        }
        $title = trim($title);

        $info = [
            'title'         => $title,
            'description'   => $caption,
            'privacy_level' => $privacy,
        ];
        $disableComment = !empty($payload['disable_comment'])
            || !empty($creator['comment_disabled']);
        $info['disable_comment'] = (bool) $disableComment;
        return $info;
    }

}
