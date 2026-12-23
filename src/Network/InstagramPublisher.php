<?php
declare(strict_types=1);

namespace Reals\Network;

use Reals\Auth\TokenRefresher;
use Reals\Logging\Logger;
use Reals\Media\FormatDetector;
use Reals\Media\ImageConverter;

/**
 * Publikování na Instagram Business/Creator (Graph API).
 *
 * Všechny obrázky procházejí ImageConverter::toJpegForNetwork().
 * Video (Reels) a carousel kontejnery vyžadují asynchronní polling
 * (checkContainerStatus → publishContainer) – připraveno pro PollJob.
 */
class InstagramPublisher implements PublisherInterface
{
    public function __construct(
        private readonly HttpClient $http = new HttpClient(),
    ) {}

    /** @param array<string,mixed> $job @param array<string,mixed> $account */
    public function publish(array $job, array $account): PublishResult
    {
        $token = TokenRefresher::getValidToken($account);
        if ($token === null || $token === '') {
            throw new ApiException('Chybí platný Instagram token.', 401, 'token_missing', false);
        }

        $igUserId = (string) ($account['external_id'] ?? '');
        if ($igUserId === '') {
            throw new ApiException('Chybí external_id (IG User ID).', 0, 'missing_ig_user', false);
        }

        $format  = (string) ($job['format'] ?? FormatDetector::FORMAT_ARTICLE);
        $caption = (string) ($job['caption'] ?? '');
        $jobId   = (int) ($job['id'] ?? 0);
        $payload = is_array($job['payload'] ?? null) ? $job['payload'] : [];

        // Denní limit (best-effort; při chybě pokračujeme).
        $this->assertPublishingQuota($igUserId, $token, $jobId);

        Logger::log($jobId, 'info', "IG publish start format=$format user=$igUserId");

        return match ($format) {
            FormatDetector::FORMAT_VIDEO    => $this->createReelsContainer($igUserId, $token, $caption, $payload, $jobId),
            FormatDetector::FORMAT_CAROUSEL => $this->createCarouselContainer($igUserId, $token, $caption, $payload, $jobId),
            FormatDetector::FORMAT_IMAGE    => $this->publishSingleImage($igUserId, $token, $caption, $payload, $jobId),
            default                         => $this->publishSingleImage($igUserId, $token, $caption, $payload, $jobId),
        };
    }

    /**
     * Kontrola zbývající kvóty (max ~100 / 24 h).
     * Při překročení vyhodí transient ApiException.
     */
    public function assertPublishingQuota(string $igUserId, string $token, int $jobId = 0): void
    {
        try {
            $body = $this->http->request('GET', MetaApi::url($igUserId . '/content_publishing_limit'), [
                'fields'       => 'quota_usage,config',
                'access_token' => $token,
            ]);
            $data = $body['data'][0] ?? null;
            if (!is_array($data)) {
                return;
            }
            $usage  = (int) ($data['quota_usage'] ?? 0);
            $config = $data['config'] ?? [];
            $quota  = (int) ($config['quota_total'] ?? 100);
            Logger::log($jobId, 'debug', "IG quota usage=$usage/$quota");
            if ($usage >= $quota) {
                throw new ApiException(
                    "Instagram denní limit publikování vyčerpán ($usage/$quota).",
                    429,
                    'content_publishing_limit',
                    true
                );
            }
        } catch (ApiException $e) {
            if ($e->apiCode() === 'content_publishing_limit') {
                throw $e;
            }
            // Ostatní chyby (scope, …) jen zalogujeme – neblokujeme publikování.
            Logger::log($jobId, 'warning', 'IG quota check selhal: ' . $e->getMessage(), [], $e->httpCode(), $e->apiCode());
        }
    }

    /**
     * Jednotlivý obrázek: container → okamžité media_publish.
     * @param array<string,mixed> $payload  image_url | attachment_id
     */
    private function publishSingleImage(string $igUserId, string $token, string $caption, array $payload, int $jobId): PublishResult
    {
        $imageUrl = $this->resolveImageUrl($payload, $jobId);
        $container = $this->http->postForm(MetaApi::url($igUserId . '/media'), [
            'image_url'    => $imageUrl,
            'caption'      => $caption,
            'access_token' => $token,
        ]);
        $containerId = (string) ($container['id'] ?? '');
        if ($containerId === '') {
            throw new ApiException('IG media container nevrátil id.', 0, 'no_container', false);
        }

        // Uložit container_id přes PublishJob (polling) dřív než media_publish –
        // při timeoutu po publish by jinak vznikl duplicitní příspěvek.
        Logger::log($jobId, 'info', "IG image container id=$containerId – dokončí PollJob");
        return new PublishResult(
            PublishResult::STATUS_PROCESSING,
            null,
            null,
            $containerId,
            ['phase' => 'ig_image_container']
        );
    }

    /**
     * Carousel: item containers → parent CAROUSEL → PROCESSING (poll později).
     * @param array<string,mixed> $payload  image_urls: list<string> | attachment_ids: list<int>
     */
    private function createCarouselContainer(string $igUserId, string $token, string $caption, array $payload, int $jobId): PublishResult
    {
        $urls = $this->resolveImageUrls($payload, $jobId);
        if (count($urls) < 2) {
            throw new ApiException('IG Carousel vyžaduje alespoň 2 obrázky.', 0, 'invalid_payload', false);
        }
        $urls = array_values(array_slice($urls, 0, 10)); // IG limit 10

        $children = [];
        foreach ($urls as $i => $url) {
            $item = $this->http->postForm(MetaApi::url($igUserId . '/media'), [
                'image_url'         => $url,
                'is_carousel_item'  => 'true',
                'access_token'      => $token,
            ]);
            $cid = (string) ($item['id'] ?? '');
            if ($cid === '') {
                throw new ApiException("IG carousel item #$i nevrátil id.", 0, 'no_container', false);
            }
            $children[] = $cid;
            Logger::log($jobId, 'debug', "IG carousel item #$i id=$cid");
        }

        $parent = $this->http->postForm(MetaApi::url($igUserId . '/media'), [
            'media_type'   => 'CAROUSEL',
            'children'     => implode(',', $children),
            'caption'      => $caption,
            'access_token' => $token,
        ]);
        $containerId = (string) ($parent['id'] ?? '');
        if ($containerId === '') {
            throw new ApiException('IG carousel parent nevrátil id.', 0, 'no_container', false);
        }

        Logger::log($jobId, 'info', "IG carousel container created id=$containerId – čeká na polling");
        return new PublishResult(
            PublishResult::STATUS_PROCESSING,
            null,
            null,
            $containerId,
            ['children' => $children, 'media_type' => 'CAROUSEL']
        );
    }

    /**
     * Reels: container s video_url → PROCESSING (poll → publishContainer).
     * @param array<string,mixed> $payload  video_url (veřejná HTTPS URL)
     */
    private function createReelsContainer(string $igUserId, string $token, string $caption, array $payload, int $jobId): PublishResult
    {
        $videoUrl = (string) ($payload['video_url'] ?? '');
        if ($videoUrl === '') {
            throw new ApiException('IG Reels vyžaduje video_url (veřejná HTTPS URL).', 0, 'missing_video_url', false);
        }

        $container = $this->http->postForm(MetaApi::url($igUserId . '/media'), [
            'media_type'    => 'REELS',
            'video_url'     => $videoUrl,
            'caption'       => $caption,
            'share_to_feed' => 'true',
            'access_token'  => $token,
        ]);
        $containerId = (string) ($container['id'] ?? '');
        if ($containerId === '') {
            throw new ApiException('IG Reels container nevrátil id.', 0, 'no_container', false);
        }

        Logger::log($jobId, 'info', "IG Reels container created id=$containerId – čeká na polling");
        return new PublishResult(
            PublishResult::STATUS_PROCESSING,
            null,
            null,
            $containerId,
            ['media_type' => 'REELS']
        );
    }

    /**
     * Polling stavu kontejneru (volat z PollJob).
     * @return array{status_code:string, status?:string, error?:string}
     */
    public function checkContainerStatus(string $containerId, array $account): array
    {
        $token = TokenRefresher::getValidToken($account);
        if ($token === null) {
            throw new ApiException('Chybí token pro IG polling.', 401, 'token_missing', false);
        }

        $body = $this->http->request('GET', MetaApi::url($containerId), [
            'fields'       => 'status_code,status',
            'access_token' => $token,
        ]);

        return [
            'status_code' => (string) ($body['status_code'] ?? ''),
            'status'      => isset($body['status']) ? (string) $body['status'] : null,
        ];
    }

    /**
     * Publikuje hotový kontejner (status_code === FINISHED).
     */
    public function publishContainer(string $igUserId, string $token, string $containerId, int $jobId = 0): PublishResult
    {
        $body = $this->http->postForm(MetaApi::url($igUserId . '/media_publish'), [
            'creation_id'  => $containerId,
            'access_token' => $token,
        ]);
        $mediaId = (string) ($body['id'] ?? '');
        if ($mediaId === '') {
            throw new ApiException('IG media_publish nevrátil id.', 0, 'no_media_id', false);
        }

        Logger::log($jobId, 'info', "IG published media_id=$mediaId");
        return new PublishResult(
            PublishResult::STATUS_PUBLISHED,
            $mediaId,
            null,
            $containerId
        );
    }

    /**
     * Dokončí polling: pokud FINISHED → publish, pokud ERROR/EXPIRED → fail.
     * @return PublishResult|null  null = ještě zpracovává (IN_PROGRESS)
     */
    public function finalizeContainer(string $containerId, array $account, int $jobId = 0): ?PublishResult
    {
        $status = $this->checkContainerStatus($containerId, $account);
        $code   = strtoupper($status['status_code']);

        if ($code === 'FINISHED') {
            $token = TokenRefresher::getValidToken($account);
            $igUserId = (string) ($account['external_id'] ?? '');
            if ($token === null || $igUserId === '') {
                throw new ApiException('Chybí token/IG user pro finalize.', 401, 'token_missing', false);
            }
            return $this->publishContainer($igUserId, $token, $containerId, $jobId);
        }

        if (in_array($code, ['ERROR', 'EXPIRED'], true)) {
            $msg = $status['status'] ?? "IG container status=$code";
            Logger::log($jobId, 'error', $msg);
            return new PublishResult(PublishResult::STATUS_FAILED, null, null, $containerId, [], $msg);
        }

        // IN_PROGRESS / PUBLISHED / jiné – ještě čekat
        return null;
    }

    /** Smaže cache JPEG soubory po jobu (volitelné; ImageConverter::cleanup je globální). */
    public static function cleanupJobCache(int $jobId = 0): int
    {
        // Globální úklid starších než 1 h – job-specific tracking by vyžadoval mapování hash→job.
        return ImageConverter::cleanup(3600);
    }

    /** @param array<string,mixed> $payload */
    private function resolveImageUrl(array $payload, int $jobId): string
    {
        // Preferovat attachment_id → ImageConverter (WebP/AVIF/PNG → JPEG).
        $attId = (int) ($payload['attachment_id'] ?? 0);
        if ($attId > 0) {
            $jpeg = ImageConverter::toJpegForNetwork($attId, 'instagram', $jobId);
            if ($jpeg !== null) {
                $url = $this->pathToPublicUrl($jpeg);
                if ($url !== null) {
                    return $url;
                }
            }
        }
        // Fallback: přímá URL jen pokud je už JPEG-kompatibilní cesta z converteru v payloadu.
        if (!empty($payload['image_url'])) {
            return (string) $payload['image_url'];
        }
        throw new ApiException('Chybí attachment_id / image_url pro IG.', 0, 'missing_image', false);
    }

    /**
     * @param array<string,mixed> $payload
     * @return list<string>
     */
    private function resolveImageUrls(array $payload, int $jobId): array
    {
        $ids = $payload['attachment_ids'] ?? [];
        if (is_array($ids) && $ids !== []) {
            $urls = [];
            foreach ($ids as $id) {
                $jpeg = ImageConverter::toJpegForNetwork((int) $id, 'instagram', $jobId);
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
        // Legacy payload s hotovými URL (starší joby).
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
        if (!str_starts_with($path, $basedir)) {
            return null;
        }
        return $baseurl . ltrim(substr($path, strlen($basedir)), '/');
    }
}
