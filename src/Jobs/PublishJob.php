<?php
declare(strict_types=1);

namespace Reals\Jobs;

use Reals\Accounts\AccountRepository;
use Reals\Logging\Logger;
use Reals\Media\CaptionTemplate;
use Reals\Media\FormatDetector;
use Reals\Media\ImageConverter;
use Reals\Media\MediaCleanup;
use Reals\Media\MediaValidator;
use Reals\Media\VideoOptimizer;
use Reals\Network\ApiException;
use Reals\Network\FacebookPublisher;
use Reals\Network\InstagramPublisher;
use Reals\Network\PublisherInterface;
use Reals\Network\PublishResult;
use Reals\Network\TikTokPublisher;
use Reals\Network\LinkedInPublisher;

/**
 * Zpracování odeslání jobu na pozadí (Action Scheduler hook).
 */
final class PublishJob
{
    public const MAX_ATTEMPTS = 3;

    /** Backoff v sekundách pro pokus 1, 2, 3. */
    public const RETRY_DELAYS = [120, 600, 1800]; // 2 min, 10 min, 30 min

    /**
     * Entry point pro Action Scheduler: as_schedule_single_action(..., ['job_id' => N]).
     * @param int|array{job_id?:int} $arg
     */
    public static function handle(int|array $arg = 0): void
    {
        $jobId = is_array($arg) ? (int) ($arg['job_id'] ?? 0) : (int) $arg;
        if ($jobId <= 0) {
            return;
        }
        (new self())->run($jobId);
    }

    public function run(int $jobId): void
    {
        $jobs = new JobRepository();
        $job  = $jobs->find($jobId);
        if ($job === null) {
            return;
        }

        // Již hotové / zrušené.
        if (in_array($job['status'], [
            JobRepository::STATUS_PUBLISHED,
            JobRepository::STATUS_CANCELLED,
            JobRepository::STATUS_POLLING,
        ], true)) {
            return;
        }

        // Atomický lock pending → processing.
        if (!$jobs->claim($jobId)) {
            Logger::log($jobId, 'debug', 'PublishJob: claim selhal (už processing nebo ne pending).');
            return;
        }

        $job = $jobs->find($jobId) ?? $job;
        $accounts = new AccountRepository();
        $account  = $accounts->find((int) $job['account_id']);

        if ($account === null || ($account['status'] ?? '') !== 'active') {
            $jobs->setStatus($jobId, JobRepository::STATUS_FAILED, 'account_inactive', 'Účet není aktivní.');
            Logger::log($jobId, 'error', 'Účet neaktivní / nenalezen.');
            return;
        }

        $format  = (string) $job['format'];
        $postId  = (int) $job['post_id'];
        $payload = $jobs->payload($job);
        $caption = (string) ($job['caption'] ?? '');
        if ($caption === '') {
            $caption = CaptionTemplate::build($postId, (string) $account['network'], $format);
        }

        // Validace médií (+ případný faststart remux).
        try {
            $this->validateMedia($format, $payload, (string) $account['network'], $jobId);
            if ($this->lastPayloadOverride !== null) {
                $payload = $this->lastPayloadOverride;
                $this->lastPayloadOverride = null;
            }
        } catch (ApiException $e) {
            $jobs->setStatus($jobId, JobRepository::STATUS_FAILED, $e->apiCode(), $e->getMessage());
            Logger::log($jobId, 'error', 'Validace médií: ' . $e->getMessage(), [], $e->httpCode(), $e->apiCode());
            ImageConverter::cleanup(3600);
            return;
        }

        $publisher = $this->resolvePublisher((string) $account['network']);
        if ($publisher === null) {
            $jobs->setStatus($jobId, JobRepository::STATUS_FAILED, 'unknown_network', 'Neznámá síť.');
            return;
        }

        try {
            $result = $publisher->publish([
                'id'      => $jobId,
                'post_id' => $postId,
                'format'  => $format,
                'caption' => $caption,
                'payload' => $payload,
            ], $account);

            $this->handleResult($jobs, $jobId, $result, $account);
        } catch (ApiException $e) {
            $this->handleException($jobs, $accounts, $jobId, $job, $account, $e);
        } catch (\Throwable $e) {
            $jobs->setStatus($jobId, JobRepository::STATUS_FAILED, 'exception', $e->getMessage());
            Logger::log($jobId, 'error', 'Neočekávaná chyba: ' . $e->getMessage());
            ImageConverter::cleanup(3600);
        }
    }

    private function handleResult(JobRepository $jobs, int $jobId, PublishResult $result, array $account): void
    {
        if ($result->needsPolling()) {
            $meta = $result->meta;
            $containerId = $result->containerId
                ?? ($meta['publish_id'] ?? null)
                ?? ($meta['container_id'] ?? null);

            $jobs->update($jobId, [
                'status'       => JobRepository::STATUS_POLLING,
                'container_id' => $containerId !== null ? (string) $containerId : null,
                'payload'      => array_merge(
                    $jobs->payload($jobs->find($jobId) ?? []),
                    ['poll_meta' => $meta]
                ),
            ]);
            Scheduler::schedulePoll($jobId, 15);
            Logger::log($jobId, 'info', 'PublishJob: čeká na polling container=' . (string) $containerId);
            return;
        }

        if ($result->isPublished()) {
            $jobs->update($jobId, [
                'status'     => JobRepository::STATUS_PUBLISHED,
                'remote_id'  => $result->remoteId,
                'remote_url' => $result->publicUrl,
            ]);
            Logger::log($jobId, 'info', 'Publikováno remote_id=' . (string) $result->remoteId);
            $jobRow = $jobs->find($jobId);
            MediaCleanup::maybeDeleteVideoAfterSuccess((int) ($jobRow['post_id'] ?? 0), $jobId);
            $this->cleanup($account);
            return;
        }

        // failed
        $jobs->setStatus($jobId, JobRepository::STATUS_FAILED, 'publish_failed', $result->errorMessage ?? 'Publikování selhalo.');
        Logger::log($jobId, 'error', $result->errorMessage ?? 'PublishResult failed');
        $this->cleanup($account);
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $account
     */
    private function handleException(
        JobRepository $jobs,
        AccountRepository $accounts,
        int $jobId,
        array $job,
        array $account,
        ApiException $e
    ): void {
        Logger::log($jobId, 'error', $e->getMessage(), [], $e->httpCode(), $e->apiCode());

        if ($e->isAuthError()) {
            $accounts->setStatus((int) $account['id'], 'expired');
            $jobs->setStatus($jobId, JobRepository::STATUS_FAILED, $e->apiCode(), $e->getMessage());
            $this->cleanup($account);
            return;
        }

        if ($e->isTransient()) {
            $attempts = (int) ($job['attempts'] ?? 1);
            if ($attempts < self::MAX_ATTEMPTS) {
                $delay = self::RETRY_DELAYS[$attempts - 1] ?? 1800;
                $jobs->setStatus($jobId, JobRepository::STATUS_PENDING, $e->apiCode(), $e->getMessage());
                Scheduler::scheduleRetry($jobId, $delay);
                Logger::log($jobId, 'warning', "Transient chyba – retry #$attempts za {$delay}s");
                return;
            }
        }

        $jobs->setStatus($jobId, JobRepository::STATUS_FAILED, $e->apiCode(), $e->getMessage());
        $this->cleanup($account);
    }

    /** @param array<string,mixed> $payload */
    private function validateMedia(string $format, array $payload, string $network, int $jobId): void
    {
        if ($format === FormatDetector::FORMAT_VIDEO) {
            $attId = (int) ($payload['attachment_id'] ?? 0);
            $path = (string) ($payload['video_path'] ?? '');
            if ($path === '' && $attId > 0) {
                $p = get_attached_file($attId);
                $path = is_string($p) ? $p : '';
            }
            if ($path !== '' && is_readable($path) && !MediaValidator::hasFaststartMoov($path)) {
                $fixed = VideoOptimizer::ensureFaststart($path, $jobId);
                if ($fixed !== null && $fixed !== $path) {
                    // Uprav payload jobu pro publisher (v paměti i v DB).
                    $payload['video_path'] = $fixed;
                    $payload['file_size'] = (int) filesize($fixed);
                    global $wpdb;
                    // Aktualizace payloadu probíhá volajícím – vrátíme přes referenci nelze;
                    // publisher bere z job row. Uložíme.
                    $this->persistPayloadPath($jobId, $payload);
                } elseif ($fixed === null) {
                    throw new ApiException(
                        'Video nemá moov atom na začátku (chybí faststart) a automatická oprava (ffmpeg) selhala nebo není dostupná. Převeďte video: ffmpeg -i in.mp4 -c copy -movflags +faststart out.mp4',
                        0,
                        'media_invalid',
                        false
                    );
                }
            }
            if ($attId > 0) {
                $v = MediaValidator::validateVideo($attId, $network);
                // Po optimalizaci zkontroluj faststart na aktuální cestě
                $checkPath = (string) ($payload['video_path'] ?? $path);
                if ($checkPath !== '' && MediaValidator::hasFaststartMoov($checkPath)) {
                    $v['errors'] = array_values(array_filter(
                        $v['errors'],
                        static fn (string $e): bool => !str_contains($e, 'faststart') && !str_contains($e, 'moov')
                    ));
                    $v['ok'] = $v['errors'] === [];
                }
                if (!$v['ok']) {
                    throw new ApiException(implode(' ', $v['errors']), 0, 'media_invalid', false);
                }
                foreach ($v['warnings'] as $w) {
                    Logger::log($jobId, 'warning', $w);
                }
            }
            return;
        }

        if ($format === FormatDetector::FORMAT_IMAGE) {
            $attId = (int) ($payload['attachment_id'] ?? 0);
            if ($attId > 0) {
                $v = MediaValidator::validateImage($attId, $network);
                if (!$v['ok']) {
                    throw new ApiException(implode(' ', $v['errors']), 0, 'media_invalid', false);
                }
            }
            return;
        }

        if ($format === FormatDetector::FORMAT_CAROUSEL) {
            $ids = $payload['attachment_ids'] ?? [];
            if (is_array($ids)) {
                foreach ($ids as $id) {
                    $v = MediaValidator::validateImage((int) $id, $network);
                    if (!$v['ok']) {
                        throw new ApiException(implode(' ', $v['errors']), 0, 'media_invalid', false);
                    }
                }
            }
        }
    }

    /** @param array<string,mixed> $payload */
    private function persistPayloadPath(int $jobId, array $payload): void
    {
        global $wpdb;
        $t = \Reals\Database\Schema::table('jobs');
        $wpdb->update(
            $t,
            [
                'payload'    => wp_json_encode($payload),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['id' => $jobId]
        );
        // PublishJob reads payload from local variable – caller must merge.
        // Store on instance for publish() reuse.
        $this->lastPayloadOverride = $payload;
    }

    /** @var array<string,mixed>|null */
    private ?array $lastPayloadOverride = null;

    private function resolvePublisher(string $network): ?PublisherInterface
    {
        return match (strtolower($network)) {
            'facebook'  => new FacebookPublisher(),
            'instagram' => new InstagramPublisher(),
            'tiktok'    => new TikTokPublisher(),
            'linkedin'  => new LinkedInPublisher(),
            default     => null,
        };
    }

    /** @param array<string,mixed> $account */
    private function cleanup(array $account): void
    {
        if (($account['network'] ?? '') === 'instagram') {
            InstagramPublisher::cleanupJobCache();
        } else {
            ImageConverter::cleanup(3600);
        }
    }
}
