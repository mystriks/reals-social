<?php
declare(strict_types=1);

namespace Reals\Jobs;

use Reals\Accounts\AccountRepository;
use Reals\Logging\Logger;
use Reals\Media\ImageConverter;
use Reals\Media\MediaCleanup;
use Reals\Network\ApiException;
use Reals\Network\InstagramPublisher;
use Reals\Network\PublishResult;
use Reals\Network\TikTokPublisher;
use Reals\Network\LinkedInPublisher;

/**
 * Asynchronní polling stavu IG kontejneru / TikTok publish_id.
 */
final class PollJob
{
    public const MAX_POLLS = 15;

    /** Delay v sekundách podle čísla pokusu (1-based index). */
    public const POLL_DELAYS = [15, 30, 60, 60, 60, 60, 60, 90, 90, 90, 120, 120, 120, 120, 120];

    /**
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

        if ($job['status'] !== JobRepository::STATUS_POLLING) {
            Logger::log($jobId, 'debug', 'PollJob: status není polling (' . $job['status'] . ')');
            return;
        }

        $accounts = new AccountRepository();
        $account  = $accounts->find((int) $job['account_id']);
        if ($account === null || ($account['status'] ?? '') !== 'active') {
            $jobs->setStatus($jobId, JobRepository::STATUS_FAILED, 'account_inactive', 'Účet neaktivní během pollingu.');
            ImageConverter::cleanup(3600);
            return;
        }

        $pollAttempts = (int) ($job['poll_attempts'] ?? 0) + 1;
        $jobs->update($jobId, ['poll_attempts' => $pollAttempts]);

        $containerId = (string) ($job['container_id'] ?? '');
        if ($containerId === '') {
            // fallback z payload meta
            $payload = $jobs->payload($job);
            $containerId = (string) ($payload['poll_meta']['publish_id'] ?? $payload['poll_meta']['container_id'] ?? '');
        }

        if ($containerId === '') {
            $jobs->setStatus($jobId, JobRepository::STATUS_FAILED, 'missing_container', 'Chybí container_id / publish_id.');
            return;
        }

        $network = strtolower((string) ($account['network'] ?? ''));

        try {
            $result = match ($network) {
                'instagram' => (new InstagramPublisher())->finalizeContainer($containerId, $account, $jobId),
                'tiktok'    => (new TikTokPublisher())->finalizePublish($containerId, $account, $jobId),
                'linkedin'  => self::finalizeLinkedIn($containerId, $account, $job, $jobId),
                default     => new PublishResult(PublishResult::STATUS_FAILED, null, null, null, [], 'Polling není podporován pro síť ' . $network),
            };
        } catch (ApiException $e) {
            if ($e->isAuthError()) {
                $accounts->setStatus((int) $account['id'], 'expired');
                $jobs->setStatus($jobId, JobRepository::STATUS_FAILED, $e->apiCode(), $e->getMessage());
                Logger::log($jobId, 'error', 'Poll auth error: ' . $e->getMessage(), [], $e->httpCode(), $e->apiCode());
                ImageConverter::cleanup(3600);
                return;
            }
            if ($e->isTransient() && $pollAttempts < self::MAX_POLLS) {
                $this->reschedule($jobId, $pollAttempts);
                Logger::log($jobId, 'warning', 'Poll transient: ' . $e->getMessage());
                return;
            }
            $jobs->setStatus($jobId, JobRepository::STATUS_FAILED, $e->apiCode(), $e->getMessage());
            Logger::log($jobId, 'error', 'Poll failed: ' . $e->getMessage(), [], $e->httpCode(), $e->apiCode());
            ImageConverter::cleanup(3600);
            return;
        } catch (\Throwable $e) {
            $jobs->setStatus($jobId, JobRepository::STATUS_FAILED, 'exception', $e->getMessage());
            Logger::log($jobId, 'error', 'Poll exception: ' . $e->getMessage());
            ImageConverter::cleanup(3600);
            return;
        }

        // null = stále zpracovává
        if ($result === null) {
            if ($pollAttempts >= self::MAX_POLLS) {
                $jobs->setStatus($jobId, JobRepository::STATUS_FAILED, 'poll_timeout', 'Timeout pollingu (max ' . self::MAX_POLLS . ' pokusů).');
                Logger::log($jobId, 'error', 'Poll timeout po ' . $pollAttempts . ' pokusech.');
                ImageConverter::cleanup(3600);
                return;
            }
            $this->reschedule($jobId, $pollAttempts);
            Logger::log($jobId, 'debug', "Poll #$pollAttempts – stále zpracovává, další za chvíli.");
            return;
        }

        if ($result->isPublished()) {
            $jobs->update($jobId, [
                'status'     => JobRepository::STATUS_PUBLISHED,
                'remote_id'  => $result->remoteId,
                'remote_url' => $result->publicUrl,
            ]);
            Logger::log($jobId, 'info', 'Poll hotovo – published remote_id=' . (string) $result->remoteId);
            $jobRow = $jobs->find($jobId);
            MediaCleanup::maybeDeleteVideoAfterSuccess((int) ($jobRow['post_id'] ?? 0), $jobId);
            ImageConverter::cleanup(3600);
            return;
        }

        // failed
        $jobs->setStatus(
            $jobId,
            JobRepository::STATUS_FAILED,
            'poll_failed',
            $result->errorMessage ?? 'Zpracování na síti selhalo.'
        );
        Logger::log($jobId, 'error', $result->errorMessage ?? 'Poll result failed');
        ImageConverter::cleanup(3600);
    }

    private function reschedule(int $jobId, int $pollAttempts): void
    {
        $idx   = max(0, min($pollAttempts - 1, count(self::POLL_DELAYS) - 1));
        $delay = self::POLL_DELAYS[$idx];
        Scheduler::schedulePoll($jobId, $delay);
    }

    /**
     * @param array<string,mixed> $account
     * @param array<string,mixed> $job
     */
    private static function finalizeLinkedIn(string $videoUrn, array $account, array $job, int $jobId): ?\Reals\Network\PublishResult
    {
        $payload = [];
        if (!empty($job['payload'])) {
            $d = is_string($job['payload']) ? json_decode($job['payload'], true) : $job['payload'];
            $payload = is_array($d) ? $d : [];
        }
        $meta = is_array($payload['poll_meta'] ?? null) ? $payload['poll_meta'] : $payload;
        $personUrn = (string) ($meta['person_urn'] ?? '');
        if ($personUrn === '') {
            $m = is_string($account['meta'] ?? '') ? json_decode((string) $account['meta'], true) : ($account['meta'] ?? []);
            $personUrn = is_array($m) ? (string) ($m['person_urn'] ?? '') : '';
            if ($personUrn === '' && !empty($account['external_id'])) {
                $personUrn = 'urn:li:person:' . $account['external_id'];
            }
        }
        $caption = (string) ($job['caption'] ?? '');
        return (new LinkedInPublisher())->finalizeVideo($videoUrn, $account, $caption, $personUrn, $jobId);
    }
}
