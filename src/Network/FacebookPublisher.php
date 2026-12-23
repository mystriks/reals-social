<?php
declare(strict_types=1);

namespace Reals\Network;

use Reals\Auth\TokenRefresher;
use Reals\Logging\Logger;
use Reals\Media\ImageConverter;
use Reals\Media\FormatDetector;
use Reals\Media\MediaValidator;

/**
 * Publikování na Facebook Page (Graph API).
 *
 * Formáty:
 *  - article  → POST /{page-id}/feed (message + link)
 *  - carousel → multiphoto (unpublished photos → attached_media)
 *  - video    → video_reels (3-fázový upload)
 */
class FacebookPublisher implements PublisherInterface
{
    public function __construct(
        private readonly HttpClient $http = new HttpClient(),
    ) {}

    /** @param array<string,mixed> $job @param array<string,mixed> $account */
    public function publish(array $job, array $account): PublishResult
    {
        $token = TokenRefresher::getValidToken($account);
        if ($token === null || $token === '') {
            throw new ApiException('Chybí platný Facebook token.', 401, 'token_missing', false);
        }

        $pageId = (string) ($account['external_id'] ?? '');
        if ($pageId === '') {
            throw new ApiException('Chybí external_id (Page ID).', 0, 'missing_page_id', false);
        }

        $format  = (string) ($job['format'] ?? FormatDetector::FORMAT_ARTICLE);
        $caption = (string) ($job['caption'] ?? '');
        $jobId   = (int) ($job['id'] ?? 0);
        $payload = is_array($job['payload'] ?? null) ? $job['payload'] : [];

        Logger::log($jobId, 'info', "FB publish start format=$format page=$pageId");

        return match ($format) {
            FormatDetector::FORMAT_VIDEO    => $this->publishVideo($pageId, $token, $caption, $payload, $jobId),
            FormatDetector::FORMAT_CAROUSEL => $this->publishMultiphoto($pageId, $token, $caption, $payload, $jobId),
            FormatDetector::FORMAT_IMAGE    => $this->publishSingleImageJob($pageId, $token, $caption, $payload, $jobId),
            default                         => $this->publishFeed($pageId, $token, $caption, $payload, $jobId),
        };
    }

    /**
     * Klasický příspěvek / odkaz.
     * @param array<string,mixed> $payload  očekává link?, image_url?
     */
    private function publishFeed(string $pageId, string $token, string $caption, array $payload, int $jobId): PublishResult
    {
        $params = [
            'message'      => $caption,
            'access_token' => $token,
        ];
        if (!empty($payload['link'])) {
            $params['link'] = (string) $payload['link'];
        }

        // Jeden obrázek jako photo post, pokud není link.
        if (empty($payload['link'])) {
            $url = $this->resolveImageUrl($payload, $jobId);
            if ($url !== null) {
                return $this->publishSinglePhoto($pageId, $token, $caption, $url, $jobId);
            }
        }

        $body = $this->http->postForm(MetaApi::url($pageId . '/feed'), $params);
        $id   = (string) ($body['id'] ?? '');
        if ($id === '') {
            throw new ApiException('Facebook feed nevrátil id příspěvku.', 0, 'no_id', false);
        }

        Logger::log($jobId, 'info', "FB feed published id=$id");
        return new PublishResult(
            PublishResult::STATUS_PUBLISHED,
            $id,
            'https://www.facebook.com/' . $id,
        );
    }

    /** @param array<string,mixed> $payload */
    private function publishSingleImageJob(string $pageId, string $token, string $caption, array $payload, int $jobId): PublishResult
    {
        $url = $this->resolveImageUrl($payload, $jobId);
        if ($url === null || $url === '') {
            throw new ApiException('Facebook: chybí obrázek pro single photo post.', 0, 'missing_image', false);
        }
        return $this->publishSinglePhoto($pageId, $token, $caption, $url, $jobId);
    }

    private function publishSinglePhoto(string $pageId, string $token, string $caption, string $imageUrl, int $jobId): PublishResult
    {
        $body = $this->http->postForm(MetaApi::url($pageId . '/photos'), [
            'url'          => $imageUrl,
            'caption'      => $caption,
            'published'    => 'true',
            'access_token' => $token,
        ]);
        $id = (string) ($body['id'] ?? $body['post_id'] ?? '');
        if ($id === '') {
            throw new ApiException('Facebook photos nevrátil id.', 0, 'no_id', false);
        }
        Logger::log($jobId, 'info', "FB photo published id=$id");
        return new PublishResult(PublishResult::STATUS_PUBLISHED, $id, null);
    }

    /**
     * Multiphoto: unpublished photos → attached_media na feed.
     * @param array<string,mixed> $payload  image_urls: list<string>
     */
    private function publishMultiphoto(string $pageId, string $token, string $caption, array $payload, int $jobId): PublishResult
    {
        $urls = $this->resolveImageUrls($payload, $jobId);
        if (count($urls) < 2) {
            throw new ApiException('Multiphoto vyžaduje alespoň 2 obrázky.', 0, 'invalid_payload', false);
        }
        $urls = array_values(array_slice($urls, 0, 10));

        $mediaFbids = [];
        foreach ($urls as $i => $url) {
            $res = $this->http->postForm(MetaApi::url($pageId . '/photos'), [
                'url'          => $url,
                'published'    => 'false',
                'access_token' => $token,
            ]);
            $fbid = (string) ($res['id'] ?? '');
            if ($fbid === '') {
                throw new ApiException("Nepodařilo se nahrát photo #$i.", 0, 'photo_upload_failed', false);
            }
            $mediaFbids[] = $fbid;
            Logger::log($jobId, 'debug', "FB unpublished photo #$i id=$fbid");
        }

        $form = [
            'message'      => $caption,
            'access_token' => $token,
        ];
        foreach ($mediaFbids as $i => $fbid) {
            $form["attached_media[$i]"] = wp_json_encode(['media_fbid' => $fbid]);
        }

        $body = $this->http->postForm(MetaApi::url($pageId . '/feed'), $form);
        $id   = (string) ($body['id'] ?? '');
        if ($id === '') {
            throw new ApiException('Facebook multiphoto feed nevrátil id.', 0, 'no_id', false);
        }

        Logger::log($jobId, 'info', 'FB multiphoto published id=' . $id);
        return new PublishResult(PublishResult::STATUS_PUBLISHED, $id, 'https://www.facebook.com/' . $id);
    }


    /**
     * Video: Reels (≤90 s) nebo klasické Page video (delší).
     * @param array<string,mixed> $payload
     */
    private function publishVideo(string $pageId, string $token, string $caption, array $payload, int $jobId): PublishResult
    {
        $duration = null;
        $path = (string) ($payload['video_path'] ?? '');
        $attId = (int) ($payload['attachment_id'] ?? 0);
        if ($attId > 0) {
            $meta = wp_get_attachment_metadata($attId);
            if (is_array($meta) && isset($meta['length']) && is_numeric($meta['length'])) {
                $duration = (float) $meta['length'];
            }
        }
        if ($duration === null && $path !== '' && is_readable($path)) {
            // best-effort from payload flag
            if (!empty($payload['duration_s']) && is_numeric($payload['duration_s'])) {
                $duration = (float) $payload['duration_s'];
            }
        }
        $asReel = $duration === null || $duration <= MediaValidator::FB_REELS_DURATION_MAX;
        if (!$asReel) {
            Logger::log($jobId, 'info', sprintf('FB: délka %.0fs > 90s → Page video (ne Reels)', $duration));
            return $this->publishPageVideo($pageId, $token, $caption, $payload, $jobId);
        }
        return $this->publishReel($pageId, $token, $caption, $payload, $jobId);
    }

    /**
     * Klasické video na Page: POST /{page-id}/videos (file_url nebo upload).
     * @param array<string,mixed> $payload
     */
    private function publishPageVideo(string $pageId, string $token, string $caption, array $payload, int $jobId): PublishResult
    {
        $videoUrl = (string) ($payload['video_url'] ?? '');
        $params = [
            'description'  => $caption,
            'access_token' => $token,
            'published'    => 'true',
        ];
        if ($videoUrl !== '') {
            $params['file_url'] = $videoUrl;
            $body = $this->http->postForm(MetaApi::url($pageId . '/videos'), $params);
        } else {
            $path = (string) ($payload['video_path'] ?? '');
            if ($path === '' || !is_readable($path)) {
                throw new ApiException('Chybí video_url/video_path pro FB Page video.', 0, 'missing_video', false);
            }
            // Multipart file upload
            $body = $this->http->postMultipart(
                MetaApi::url($pageId . '/videos'),
                [
                    'description'  => $caption,
                    'access_token' => $token,
                    'published'    => 'true',
                ],
                ['source' => $path]
            );
        }
        $id = (string) ($body['id'] ?? '');
        if ($id === '') {
            throw new ApiException('Facebook /videos nevrátil id.', 0, 'no_id', false);
        }
        Logger::log($jobId, 'info', "FB page video published id=$id");
        return new PublishResult(
            PublishResult::STATUS_PUBLISHED,
            $id,
            'https://www.facebook.com/' . $id,
        );
    }

    /**
     * Facebook Reels – 3-fázový upload na /{page-id}/video_reels.
     * @param array<string,mixed> $payload  video_path|video_url, file_size?
     */
    private function publishReel(string $pageId, string $token, string $caption, array $payload, int $jobId): PublishResult
    {
        $videoPath = (string) ($payload['video_path'] ?? '');
        $videoUrl  = (string) ($payload['video_url'] ?? '');
        $fileSize  = (int) ($payload['file_size'] ?? 0);

        if ($videoPath !== '' && is_readable($videoPath)) {
            $fileSize = $fileSize > 0 ? $fileSize : (int) filesize($videoPath);
        } elseif ($videoUrl === '') {
            throw new ApiException('Chybí video_path nebo video_url pro FB Reels.', 0, 'missing_video', false);
        }

        // 1) start
        $start = $this->http->postForm(MetaApi::url($pageId . '/video_reels'), [
            'upload_phase' => 'start',
            'access_token' => $token,
        ]);
        $videoId   = (string) ($start['video_id'] ?? '');
        $uploadUrl = (string) ($start['upload_url'] ?? '');
        if ($videoId === '' || $uploadUrl === '') {
            throw new ApiException('FB Reels start nevrátil video_id/upload_url.', 0, 'reels_start_failed', false);
        }
        Logger::log($jobId, 'debug', "FB Reels start video_id=$videoId");

        // 2) upload binary or file_url
        if ($videoPath !== '' && is_readable($videoPath)) {
            $binary = file_get_contents($videoPath);
            if ($binary === false) {
                throw new ApiException('Nelze načíst video soubor.', 0, 'file_read', false);
            }
            $this->http->request(
                'POST',
                $uploadUrl,
                [],
                null,
                [
                    'Authorization' => 'OAuth ' . $token,
                    'offset'        => '0',
                    'file_size'     => (string) $fileSize,
                    'Content-Type'  => 'application/octet-stream',
                ],
                null,
                $binary,
                300 // dlouhý timeout pro upload
            );
        } else {
            // file_url varianta (Meta stáhne video sama)
            $this->http->request(
                'POST',
                $uploadUrl,
                [],
                [
                    'file_url' => $videoUrl,
                ],
                [
                    'Authorization' => 'OAuth ' . $token,
                ],
                null,
                null,
                120
            );
        }
        Logger::log($jobId, 'debug', "FB Reels upload done video_id=$videoId");

        // 3) finish
        $finish = $this->http->postForm(MetaApi::url($pageId . '/video_reels'), [
            'upload_phase' => 'finish',
            'video_id'     => $videoId,
            'video_state'  => 'PUBLISHED',
            'description'  => $caption,
            'access_token' => $token,
        ]);

        $success = !empty($finish['success']) || !empty($finish['id']);
        if (!$success && empty($finish['video_id'])) {
            // některé odpovědi vrací jen {success:true}
            Logger::log($jobId, 'warning', 'FB Reels finish odpověď bez explicitního success', ['body' => $finish]);
        }

        Logger::log($jobId, 'info', "FB Reels published video_id=$videoId");
        return new PublishResult(
            PublishResult::STATUS_PUBLISHED,
            $videoId,
            null,
            null,
            ['video_id' => $videoId]
        );
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function resolveImageUrl(array $payload, int $jobId): ?string
    {
        $id = (int) ($payload['attachment_id'] ?? 0);
        if ($id > 0) {
            $jpeg = ImageConverter::toJpeg($id, $jobId);
            if ($jpeg !== null) {
                $url = $this->pathToUrl($jpeg);
                if ($url !== null) {
                    return $url;
                }
            }
            $u = wp_get_attachment_url($id);
            return is_string($u) && $u !== '' ? $u : null;
        }
        if (!empty($payload['image_url'])) {
            return (string) $payload['image_url'];
        }
        return null;
    }

    /**
     * @param array<string,mixed> $payload
     * @return list<string>
     */
    private function resolveImageUrls(array $payload, int $jobId): array
    {
        $ids = $payload['attachment_ids'] ?? [];
        $out = [];
        if (is_array($ids) && $ids !== []) {
            foreach ($ids as $id) {
                $id = (int) $id;
                if ($id <= 0) {
                    continue;
                }
                $jpeg = ImageConverter::toJpeg($id, $jobId);
                if ($jpeg !== null) {
                    $url = $this->pathToUrl($jpeg);
                    if ($url !== null) {
                        $out[] = $url;
                        continue;
                    }
                }
                $u = wp_get_attachment_url($id);
                if (is_string($u) && $u !== '') {
                    $out[] = $u;
                }
            }
            return $out;
        }
        $urls = $payload['image_urls'] ?? [];
        return is_array($urls) ? array_values(array_map('strval', $urls)) : [];
    }

    private function pathToUrl(string $path): ?string
    {
        $upload = wp_upload_dir();
        if (!empty($upload['error'])) {
            return null;
        }
        $base = trailingslashit($upload['basedir']);
        $urlBase = trailingslashit($upload['baseurl']);
        if (str_starts_with($path, $base)) {
            return $urlBase . ltrim(substr($path, strlen($base)), '/');
        }
        return null;
    }

}
