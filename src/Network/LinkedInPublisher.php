<?php
declare(strict_types=1);

namespace Reals\Network;

use Reals\Auth\TokenRefresher;
use Reals\Logging\Logger;
use Reals\Media\FormatDetector;
use Reals\Media\ImageConverter;
use Reals\Settings\Options;

/**
 * LinkedIn osobní profil – REST /rest/posts (+ images/videos upload).
 * Hlavičky: Linkedin-Version, X-Restli-Protocol-Version: 2.0.0
 */
final class LinkedInPublisher implements PublisherInterface
{
    private const API = 'https://api.linkedin.com';
    private const CHUNK = 4 * 1024 * 1024; // 4 MB

    private HttpClient $http;

    public function __construct(?HttpClient $http = null)
    {
        $this->http = $http ?? new HttpClient();
    }

    public function publish(array $job, array $account): PublishResult
    {
        $jobId = (int) ($job['id'] ?? 0);
        $token = TokenRefresher::getValidToken($account);
        if ($token === null) {
            throw new ApiException('Chybí platný LinkedIn token.', 401, 'token_missing', false);
        }

        $personUrn = $this->personUrn($account);
        $format    = (string) ($job['format'] ?? FormatDetector::FORMAT_ARTICLE);
        $caption   = (string) ($job['caption'] ?? '');
        $payload   = [];
        if (!empty($job['payload'])) {
            $decoded = is_string($job['payload']) ? json_decode($job['payload'], true) : $job['payload'];
            $payload = is_array($decoded) ? $decoded : [];
        }

        return match ($format) {
            FormatDetector::FORMAT_VIDEO    => $this->publishVideo($token, $personUrn, $caption, $payload, $jobId),
            FormatDetector::FORMAT_CAROUSEL => $this->publishMultiImage($token, $personUrn, $caption, $payload, $jobId),
            FormatDetector::FORMAT_IMAGE    => $this->publishTextOrImage($token, $personUrn, $caption, $payload, $jobId),
            default                         => $this->publishTextOrImage($token, $personUrn, $caption, $payload, $jobId),
        };
    }

    /**
     * Polling stavu videa (AVAILABLE).
     * @param array<string,mixed> $account
     */
    public function checkVideoStatus(string $videoUrn, array $account): array
    {
        $token = TokenRefresher::getValidToken($account);
        if ($token === null) {
            throw new ApiException('Chybí token pro LI video poll.', 401, 'token_missing', false);
        }
        $path = '/rest/videos/' . rawurlencode($videoUrn);
        $body = $this->http->request('GET', self::API . $path, [], null, $this->headers($token));
        return [
            'status' => (string) ($body['status'] ?? $body['value']['status'] ?? ''),
            'raw'    => $body,
        ];
    }

    public function finalizeVideo(string $videoUrn, array $account, string $caption, string $personUrn, int $jobId = 0): ?PublishResult
    {
        $st = $this->checkVideoStatus($videoUrn, $account);
        $status = strtoupper($st['status']);
        if ($status === 'AVAILABLE' || $status === 'PROCESSING_COMPLETE') {
            $token = TokenRefresher::getValidToken($account);
            if ($token === null) {
                throw new ApiException('Chybí token.', 401, 'token_missing', false);
            }
            return $this->createPost($token, $personUrn, $caption, [
                'content' => [
                    'media' => [
                        'id' => $videoUrn,
                    ],
                ],
            ], $jobId);
        }
        if (in_array($status, ['FAILED', 'PROCESSING_FAILED'], true)) {
            return new PublishResult(PublishResult::STATUS_FAILED, null, null, $videoUrn, [], 'LinkedIn video status=' . $status);
        }
        return null; // still processing
    }

    // ------------------------------------------------------------------

    /** @param array<string,mixed> $payload */
    private function publishTextOrImage(string $token, string $personUrn, string $caption, array $payload, int $jobId): PublishResult
    {
        $attId = (int) ($payload['attachment_id'] ?? 0);
        $link  = (string) ($payload['link'] ?? '');
        $linkInComment = $this->linkInCommentEnabled($payload);

        $content = [];
        if ($attId > 0) {
            $imageUrn = $this->uploadImageFor($token, $personUrn, $attId, $jobId);
            $content['content'] = [
                'media' => ['id' => $imageUrn],
            ];
        }

        $commentary = $caption;
        if ($link !== '' && $linkInComment) {
            // Odkaz do 1. komentáře – v textu nechat čistý popisek (vyšší dosah).
            $commentary = $this->stripUrls($commentary);
        } elseif ($link !== '' && !$linkInComment && !str_contains($commentary, $link)) {
            $commentary = trim($commentary . "\n\n" . $link);
        }

        $result = $this->createPost($token, $personUrn, $commentary, $content, $jobId);

        if ($link !== '' && $linkInComment && $result->remoteId !== null && $result->remoteId !== '') {
            try {
                $this->postComment($token, $personUrn, $result->remoteId, $link, $jobId);
            } catch (\Throwable $e) {
                Logger::log($jobId, 'warning', 'LinkedIn komentář s odkazem selhal: ' . $e->getMessage());
            }
        }

        return $result;
    }

    /** @param array<string,mixed> $payload */
    private function publishMultiImage(string $token, string $personUrn, string $caption, array $payload, int $jobId): PublishResult
    {
        $ids = $payload['attachment_ids'] ?? [];
        if (!is_array($ids) || count($ids) < 2) {
            throw new ApiException('LinkedIn MultiImage vyžaduje 2–20 obrázků.', 0, 'invalid_payload', false);
        }
        $ids = array_slice(array_values(array_map('intval', $ids)), 0, 20);
        $images = [];
        foreach ($ids as $i => $id) {
            $urn = $this->uploadImageFor($token, $personUrn, $id, $jobId);
            $images[] = ['id' => $urn, 'altText' => 'Image ' . ($i + 1)];
            Logger::log($jobId, 'debug', "LI image #$i urn=$urn");
        }

        return $this->createPost($token, $personUrn, $caption, [
            'content' => [
                'multiImage' => [
                    'images' => $images,
                ],
            ],
        ], $jobId);
    }

    /** @param array<string,mixed> $payload */
    private function publishVideo(string $token, string $personUrn, string $caption, array $payload, int $jobId): PublishResult
    {
        $path = (string) ($payload['video_path'] ?? '');
        $attId = (int) ($payload['attachment_id'] ?? 0);
        if ($path === '' && $attId > 0) {
            $p = get_attached_file($attId);
            $path = is_string($p) ? $p : '';
        }
        if ($path === '' || !is_readable($path)) {
            throw new ApiException('LinkedIn: chybí soubor videa.', 0, 'missing_video', false);
        }

        $size = (int) filesize($path);
        if ($size <= 0) {
            throw new ApiException('LinkedIn: prázdný video soubor.', 0, 'empty_video', false);
        }

        $init = $this->http->request(
            'POST',
            self::API . '/rest/videos?action=initializeUpload',
            [],
            null,
            $this->headers($token),
            [
                'initializeUploadRequest' => [
                    'owner'           => $personUrn,
                    'fileSizeBytes'   => $size,
                    'uploadCaptions'  => false,
                    'uploadThumbnail' => false,
                ],
            ],
            null,
            60
        );

        $value = is_array($init['value'] ?? null) ? $init['value'] : $init;
        $videoUrn = (string) ($value['video'] ?? $value['videoUrn'] ?? '');
        $uploadInstructions = $value['uploadInstructions'] ?? [];
        if ($videoUrn === '' || !is_array($uploadInstructions) || $uploadInstructions === []) {
            throw new ApiException('LinkedIn video init nevrátil uploadInstructions.', 0, 'no_upload', false);
        }

        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new ApiException('Nelze otevřít video soubor.', 0, 'io', false);
        }

        $etags = [];
        try {
            foreach ($uploadInstructions as $part) {
                $uploadUrl = (string) ($part['uploadUrl'] ?? '');
                $first = (int) ($part['firstByte'] ?? 0);
                $last  = (int) ($part['lastByte'] ?? ($size - 1));
                $len   = $last - $first + 1;
                if ($uploadUrl === '' || $len <= 0) {
                    continue;
                }
                fseek($fh, $first);
                $chunk = fread($fh, $len);
                if ($chunk === false || $chunk === '') {
                    throw new ApiException('Čtení video chunku selhalo.', 0, 'io', true);
                }
                $put = $this->http->putBinary($uploadUrl, $chunk, [
                    'Content-Type' => 'application/octet-stream',
                ], 180);
                $etag = $put['etag'] ?? ('etag-' . count($etags));
                $etags[] = $etag;
                Logger::log($jobId, 'debug', 'LI video part uploaded etag=' . $etag);
            }
        } finally {
            fclose($fh);
        }

        // LinkedIn často vrací 200 s prázdným body – HttpClient to bere jako úspěch.
        $final = $this->http->request(
            'POST',
            self::API . '/rest/videos?action=finalizeUpload',
            [],
            null,
            $this->headers($token),
            [
                'finalizeUploadRequest' => [
                    'video'           => $videoUrn,
                    'uploadToken'     => (string) ($value['uploadToken'] ?? ''),
                    'uploadedPartIds' => array_values($etags),
                ],
            ],
            null,
            120
        );
        Logger::log($jobId, 'info', 'LI finalizeUpload ok http=' . (string) ($final['_http'] ?? '200') . " parts=" . count($etags));

        Logger::log($jobId, 'info', "LI video uploaded urn=$videoUrn – polling AVAILABLE");
        return new PublishResult(
            PublishResult::STATUS_PROCESSING,
            null,
            null,
            $videoUrn,
            [
                'video_urn'  => $videoUrn,
                'person_urn' => $personUrn,
                'phase'      => 'li_video',
            ]
        );
    }

    private function uploadImageFor(string $token, string $personUrn, int $attachmentId, int $jobId): string
    {
        $jpeg = ImageConverter::toJpeg($attachmentId, $jobId);
        $path = $jpeg;
        if ($path === null) {
            $p = get_attached_file($attachmentId);
            $path = is_string($p) ? $p : null;
        }
        if ($path === null || !is_readable($path)) {
            throw new ApiException('LinkedIn: nelze načíst obrázek #' . $attachmentId, 0, 'missing_image', false);
        }

        $bytes = file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            throw new ApiException('LinkedIn: prázdný obrázek.', 0, 'empty_image', false);
        }

        $init = $this->http->request(
            'POST',
            self::API . '/rest/images?action=initializeUpload',
            [],
            null,
            $this->headers($token),
            [
                'initializeUploadRequest' => [
                    'owner' => $personUrn,
                ],
            ]
        );

        $value = is_array($init['value'] ?? null) ? $init['value'] : $init;
        $imageUrn = (string) ($value['image'] ?? $value['imageUrn'] ?? '');
        $uploadUrl = (string) ($value['uploadUrl'] ?? '');
        if ($imageUrn === '' || $uploadUrl === '') {
            throw new ApiException('LinkedIn image init selhal.', 0, 'no_upload', false);
        }

        $this->http->putBinary($uploadUrl, $bytes, [
            'Content-Type' => 'image/jpeg',
        ], 120);

        Logger::log($jobId, 'debug', "LI image uploaded $imageUrn");
        return $imageUrn;
    }

    /**
     * @param array<string,mixed> $extra post body fields beyond author/commentary/visibility
     */
    private function createPost(string $token, string $personUrn, string $commentary, array $extra, int $jobId): PublishResult
    {
        $body = array_merge([
            'author'     => $personUrn,
            'commentary' => $commentary,
            'visibility' => 'PUBLIC',
            'distribution'=> [
                'feedDistribution' => 'MAIN_FEED',
                'targetEntities'   => [],
                'thirdPartyDistributionChannels' => [],
            ],
            'lifecycleState' => 'PUBLISHED',
            'isReshareDisabledByAuthor' => false,
        ], $extra);

        // HttpClient returns decoded JSON; LinkedIn also returns x-restli-id header – capture via raw request.
        $url = self::API . '/rest/posts';
        $args = [
            'method'  => 'POST',
            'timeout' => 60,
            'headers' => $this->headers($token),
            'body'    => wp_json_encode($body) ?: '{}',
        ];
        $res = wp_remote_request($url, $args);
        if (is_wp_error($res)) {
            throw new ApiException($res->get_error_message(), 0, (string) $res->get_error_code(), true);
        }
        $http = (int) wp_remote_retrieve_response_code($res);
        $raw  = (string) wp_remote_retrieve_body($res);
        $restliId = (string) wp_remote_retrieve_header($res, 'x-restli-id');
        if ($restliId === '') {
            $restliId = (string) wp_remote_retrieve_header($res, 'X-RestLi-Id');
        }

        if ($http >= 400) {
            $decoded = json_decode($raw, true);
            $msg = is_array($decoded)
                ? (string) ($decoded['message'] ?? $decoded['error'] ?? $raw)
                : $raw;
            throw new ApiException($msg !== '' ? $msg : ('LinkedIn HTTP ' . $http), $http, '', $http >= 500);
        }

        $remoteId = $restliId !== '' ? $restliId : null;
        Logger::log($jobId, 'info', 'LinkedIn published id=' . (string) $remoteId);

        return new PublishResult(
            PublishResult::STATUS_PUBLISHED,
            $remoteId,
            null,
            null,
            ['network' => 'linkedin']
        );
    }

    private function postComment(string $token, string $personUrn, string $postUrn, string $text, int $jobId): void
    {
        $encoded = rawurlencode($postUrn);
        $this->http->request(
            'POST',
            self::API . '/rest/socialActions/' . $encoded . '/comments',
            [],
            null,
            $this->headers($token),
            [
                'actor'   => $personUrn,
                'object'  => $postUrn,
                'message' => [
                    'text' => $text,
                ],
            ]
        );
        Logger::log($jobId, 'info', 'LinkedIn: odkaz odeslán do 1. komentáře');
    }

    /** @param array<string,string> */
    private function headers(string $token): array
    {
        $version = Options::linkedin()['api_version'] ?: '202610';
        return [
            'Authorization'              => 'Bearer ' . $token,
            'Linkedin-Version'           => $version,
            'X-Restli-Protocol-Version'  => '2.0.0',
            'Content-Type'               => 'application/json',
        ];
    }

    /** @param array<string,mixed> $account */
    private function personUrn(array $account): string
    {
        $meta = [];
        if (!empty($account['meta'])) {
            $m = is_string($account['meta']) ? json_decode($account['meta'], true) : $account['meta'];
            $meta = is_array($m) ? $m : [];
        }
        if (!empty($meta['person_urn'])) {
            return (string) $meta['person_urn'];
        }
        $ext = (string) ($account['external_id'] ?? '');
        return $ext !== '' ? 'urn:li:person:' . $ext : '';
    }

    /** @param array<string,mixed> $payload */
    private function linkInCommentEnabled(array $payload): bool
    {
        if (array_key_exists('li_link_in_comment', $payload)) {
            return !empty($payload['li_link_in_comment']);
        }
        return !empty(Options::defaults()['linkedin_link_in_comment']);
    }

    private function stripUrls(string $text): string
    {
        $out = preg_replace('#https?://\S+#i', '', $text);
        return trim(is_string($out) ? $out : $text);
    }
}
