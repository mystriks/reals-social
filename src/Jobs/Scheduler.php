<?php
declare(strict_types=1);

namespace Reals\Jobs;

use Reals\Media\ImageConverter;

use Reals\Accounts\AccountRepository;
use Reals\Logging\Logger;
use Reals\Media\CaptionTemplate;
use Reals\Media\FormatDetector;
use Reals\Slots\SlotRepository;

/**
 * Plánování publikování: immediate / delay / exact / slot.
 */
final class Scheduler
{
    public const MODE_IMMEDIATE = 'immediate';
    public const MODE_DELAY     = 'delay';
    public const MODE_EXACT     = 'exact';
    public const MODE_SLOT      = 'slot';

    public const HOOK_RECOVER = 'reals_recover_stuck_jobs';
    public const HOOK_PUBLISH = 'reals_publish_job';
    public const HOOK_POLL    = 'reals_poll_job';

    /** Max. jobů na jeden slot (account + čas). */
    public const SLOT_CAPACITY = 1;

    public function __construct(
        private readonly JobRepository $jobs = new JobRepository(),
        private readonly AccountRepository $accounts = new AccountRepository(),
        private readonly SlotRepository $slots = new SlotRepository(),
    ) {}

    public static function register(): void
    {
        add_action(self::HOOK_RECOVER, [self::class, 'recoverStuck']);
        add_action(self::HOOK_PUBLISH, [PublishJob::class, 'handle'], 10, 1);
        add_action(self::HOOK_POLL, [PollJob::class, 'handle'], 10, 1);
    }

    /**
     * Naplánuje publikování příspěvku na vybrané účty.
     *
     * @param int   $postId
     * @param list<int> $accountIds
     * @param array{
     *   mode?: string,
     *   delay_seconds?: int,
     *   exact_at?: string,   // 'Y-m-d H:i:s' v časové zóně webu
     *   force?: bool,        // true = nový cycle i při existujícím jobu
     *   caption_override?: array<string,string>, // network => caption
     *   payload?: array<string,mixed>
     * } $opts
     * @return list<int> ID vytvořených jobů
     */
    public function schedulePost(int $postId, array $accountIds, array $opts = []): array
    {
        $mode   = (string) ($opts['mode'] ?? self::MODE_IMMEDIATE);
        $force  = !empty($opts['force']);
        $format = FormatDetector::detect($postId);
        $created = [];

        foreach ($accountIds as $accountId) {
            $accountId = (int) $accountId;
            $account   = $this->accounts->find($accountId);
            if ($account === null) {
                Logger::log(0, 'warning', "Scheduler: účet #$accountId neexistuje, přeskočen.");
                continue;
            }
            if (($account['status'] ?? '') !== 'active') {
                Logger::log(0, 'warning', 'Scheduler: účet #' . $accountId . ' status=' . ($account['status'] ?? '?') . ' – přeskočen (musí být active).');
                continue;
            }

            if (!$force && $this->jobs->hasActive($postId, $accountId, $format)) {
                Logger::log(0, 'info', "Scheduler: aktivní/publikovaný job pro post=$postId account=$accountId format=$format – přeskočeno (auto).");
                continue;
            }

            // Force/repost: nekolidovat s jobem právě ve frontě.
            if ($force && $this->jobs->hasInFlight($postId, $accountId, $format)) {
                Logger::log(0, 'info', "Scheduler: in-flight job pro post=$postId account=$accountId – force přeskočen.");
                continue;
            }

            $cycle = ($force || $this->jobs->hasActive($postId, $accountId, $format))
                ? $this->jobs->nextCycle($postId, $accountId, $format)
                : 0;

            $scheduledAt = $this->resolveScheduledAt($mode, $opts, $accountId);
            $network     = (string) ($account['network'] ?? '');
            $caption     = $opts['caption_override'][$network]
                ?? CaptionTemplate::build($postId, $network, $format);

            $payload = is_array($opts['payload'] ?? null) ? $opts['payload'] : [];
            $payload = array_merge($payload, $this->buildMediaPayload($postId, $format));
            // TikTok audit fields from post meta.
            foreach (['privacy_level' => '_reals_tiktok_privacy', 'disable_comment' => '_reals_tiktok_disable_comment', 'disable_duet' => '_reals_tiktok_disable_duet', 'disable_stitch' => '_reals_tiktok_disable_stitch'] as $pk => $mk) {
                $v = get_post_meta($postId, $mk, true);
                if ($v !== '' && $v !== null) {
                    $payload[$pk] = $pk === 'privacy_level' ? (string) $v : (int) $v;
                }
            }
            $payload['brand_organic_toggle'] = (int) get_post_meta($postId, '_reals_tiktok_brand_organic', true);
            $payload['brand_content_toggle'] = (int) get_post_meta($postId, '_reals_tiktok_brand_content', true);
            $payload['li_link_in_comment'] = (int) get_post_meta($postId, '_reals_li_link_in_comment', true);
            if (!array_key_exists('li_link_in_comment', $payload) || $payload['li_link_in_comment'] === 0) {
                // 0 may mean unset – default from options when empty string meta
                $raw = get_post_meta($postId, '_reals_li_link_in_comment', true);
                if ($raw === '' || $raw === false) {
                    $payload['li_link_in_comment'] = !empty(\Reals\Settings\Options::defaults()['linkedin_link_in_comment']) ? 1 : 0;
                }
            }

            $jobId = $this->jobs->create([
                'post_id'      => $postId,
                'account_id'   => $accountId,
                'format'       => $format,
                'cycle'        => $cycle,
                'scheduled_at' => $scheduledAt,
                'caption'      => $caption,
                'payload'      => $payload,
            ]);

            if ($jobId <= 0) {
                global $wpdb;
                $dbErr = is_object($wpdb) ? (string) ($wpdb->last_error ?? '') : '';
                Logger::log(0, 'error', "Scheduler: create() vrátil 0 pro post=$postId account=$accountId format=$format cycle=$cycle" . ($dbErr !== '' ? " db=$dbErr" : ' (duplicita nebo DB chyba)'));
                continue;
            }

            $this->enqueueAction($jobId, $scheduledAt);
            $created[] = $jobId;
            Logger::log($jobId, 'info', "Job naplánován mode=$mode at=$scheduledAt format=$format");
        }

        return $created;
    }

    /**
     * Ruční retry failed jobu (nový cycle nebo reset pending).
     */
    public function retryJob(int $jobId): bool
    {
        $job = $this->jobs->find($jobId);
        if ($job === null) {
            return false;
        }
        if (!in_array($job['status'], [JobRepository::STATUS_FAILED, JobRepository::STATUS_CANCELLED], true)) {
            // Už běží / je naplánovaný – jen znovu zařadit pokud pending.
            if (in_array($job['status'], [JobRepository::STATUS_PENDING, JobRepository::STATUS_QUEUED], true)) {
                $this->enqueueAction($jobId, (string) $job['scheduled_at']);
                return true;
            }
            return false;
        }

        // Nový job se stejným post/account/format, vyšší cycle.
        $newId = $this->jobs->create([
            'post_id'      => (int) $job['post_id'],
            'account_id'   => (int) $job['account_id'],
            'format'       => (string) $job['format'],
            'cycle'        => $this->jobs->nextCycle((int) $job['post_id'], (int) $job['account_id'], (string) $job['format']),
            'scheduled_at' => gmdate('Y-m-d H:i:s'),
            'caption'      => $job['caption'] ?? null,
            'payload'      => $this->jobs->payload($job),
        ]);
        if ($newId <= 0) {
            return false;
        }
        $this->enqueueAction($newId, gmdate('Y-m-d H:i:s'));
        Logger::log($newId, 'info', "Retry job #$jobId → nový job #$newId");
        return true;
    }

    public function cancelJob(int $jobId): bool
    {
        $job = $this->jobs->find($jobId);
        if ($job === null) {
            return false;
        }
        if (in_array($job['status'], [JobRepository::STATUS_PUBLISHED, JobRepository::STATUS_CANCELLED], true)) {
            return false;
        }
        $this->jobs->setStatus($jobId, JobRepository::STATUS_CANCELLED);
        if (!empty($job['as_action_id']) && function_exists('as_unschedule_action')) {
            // Action Scheduler neumožňuje snadno unschedule podle ID; zrušíme podle hook+args.
            as_unschedule_action(self::HOOK_PUBLISH, ['job_id' => $jobId], \Reals\Plugin::AS_GROUP);
            as_unschedule_action(self::HOOK_POLL, ['job_id' => $jobId], \Reals\Plugin::AS_GROUP);
        }
        Logger::log($jobId, 'info', 'Job zrušen.');
        return true;
    }

    /**
     * Najde nejbližší volný denní slot pro účet (UTC datetime string).
     * Prohledává až 14 dní dopředu.
     */
    public function nextFreeSlot(int $accountId, ?\DateTimeImmutable $from = null): ?string
    {
        $tz = wp_timezone();
        $from = $from ?? new \DateTimeImmutable('now', $tz);

        $allSlots = $this->slots->all();
        // Preferuj sloty pro konkrétní účet, pak globální (account_id = 0).
        $relevant = array_values(array_filter(
            $allSlots,
            static fn(array $s): bool =>
                !empty($s['active'])
                && ((int) $s['account_id'] === $accountId || (int) $s['account_id'] === 0)
        ));
        if ($relevant === []) {
            return null;
        }

        // Řazení: specifické účty dříve než globální, pak time_of_day.
        usort($relevant, static function (array $a, array $b) use ($accountId): int {
            $sa = (int) $a['account_id'] === $accountId ? 0 : 1;
            $sb = (int) $b['account_id'] === $accountId ? 0 : 1;
            if ($sa !== $sb) {
                return $sa <=> $sb;
            }
            return strcmp((string) $a['time_of_day'], (string) $b['time_of_day']);
        });

        for ($dayOffset = 0; $dayOffset < 14; $dayOffset++) {
            $day = $from->modify("+{$dayOffset} days");
            // PHP: 1=Po … 7=Ne → bit: Po=1, Út=2, … Ne=64
            $n = (int) $day->format('N'); // 1–7
            $bit = 1 << ($n - 1);

            foreach ($relevant as $slot) {
                $mask = (int) $slot['weekdays'];
                if (($mask & $bit) === 0) {
                    continue;
                }
                $time = (string) $slot['time_of_day']; // HH:MM
                [$hh, $mm] = array_map('intval', explode(':', $time));
                $candidateLocal = $day->setTime($hh, $mm, 0);

                // Přeskočit časy v minulosti (jen pro dnešek).
                if ($candidateLocal < $from) {
                    continue;
                }

                $candidateUtc = $candidateLocal->setTimezone(new \DateTimeZone('UTC'));
                $utcStr = $candidateUtc->format('Y-m-d H:i:s');

                // Obsazenost: joby pro tento účet na stejný UTC čas.
                if ($this->jobs->countAtSlot($accountId, $utcStr) >= self::SLOT_CAPACITY) {
                    continue;
                }
                return $utcStr;
            }
        }
        return null;
    }

    /**
     * @param array<string,mixed> $opts
     */
    private function resolveScheduledAt(string $mode, array $opts, int $accountId): string
    {
        $tz = wp_timezone();
        $nowUtc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return match ($mode) {
            self::MODE_DELAY => $nowUtc
                ->modify('+' . max(0, (int) ($opts['delay_seconds'] ?? 0)) . ' seconds')
                ->format('Y-m-d H:i:s'),

            self::MODE_EXACT => $this->exactToUtc((string) ($opts['exact_at'] ?? ''), $tz),

            self::MODE_SLOT => $this->nextFreeSlot($accountId)
                ?? $nowUtc->format('Y-m-d H:i:s'),

            default => $nowUtc->format('Y-m-d H:i:s'), // immediate
        };
    }

    private function exactToUtc(string $localDatetime, \DateTimeZone $tz): string
    {
        if ($localDatetime === '') {
            return gmdate('Y-m-d H:i:s');
        }
        try {
            $local = new \DateTimeImmutable($localDatetime, $tz);
            return $local->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Exception) {
            return gmdate('Y-m-d H:i:s');
        }
    }

    private function enqueueAction(int $jobId, string $scheduledAtUtc): void
    {
        if (!function_exists('as_schedule_single_action') && !function_exists('as_enqueue_async_action')) {
            Logger::log($jobId, 'error', 'Action Scheduler není dostupný.');
            return;
        }

        $ts = strtotime($scheduledAtUtc . ' UTC');
        if ($ts === false) {
            $ts = time();
        }

        $args = ['job_id' => $jobId];
        $group = \Reals\Plugin::AS_GROUP;

        // Pokud je čas teď nebo v minulosti → async.
        if ($ts <= time() + 5) {
            if (function_exists('as_enqueue_async_action')) {
                $actionId = as_enqueue_async_action(self::HOOK_PUBLISH, $args, $group);
            } else {
                $actionId = as_schedule_single_action(time(), self::HOOK_PUBLISH, $args, $group);
            }
        } else {
            $actionId = as_schedule_single_action($ts, self::HOOK_PUBLISH, $args, $group);
        }

        if (is_int($actionId) && $actionId > 0) {
            $this->jobs->setAsActionId($jobId, $actionId);
        }
    }

    /**
     * Základní media payload z post meta (publisher očekává image_urls / video_url / attachment ids).
     * @return array<string,mixed>
     */
    private function buildMediaPayload(int $postId, string $format): array
    {
        $payload = [];
        if ($format === FormatDetector::FORMAT_VIDEO) {
            $videoId = (int) get_post_meta($postId, '_reals_video_id', true);
            if ($videoId > 0) {
                $payload['attachment_id'] = $videoId;
                $path = get_attached_file($videoId);
                if (is_string($path) && $path !== '') {
                    $payload['video_path'] = $path;
                    $payload['file_size']  = (int) filesize($path);
                    // Volitelná délka z attachment meta (pro creator_info max duration).
                    $len = (float) get_post_meta($videoId, '_reals_video_duration', true);
                    if ($len <= 0) {
                        $len = (float) get_post_meta($videoId, 'length', true);
                    }
                    if ($len > 0) {
                        $payload['duration_sec'] = $len;
                    }
                }
                $url = wp_get_attachment_url($videoId);
                if (is_string($url) && $url !== '') {
                    $payload['video_url'] = $url;
                }
            }
        } elseif ($format === FormatDetector::FORMAT_CAROUSEL) {
            $slides = get_post_meta($postId, '_reals_slides', true);
            $ids = is_array($slides) ? array_values(array_filter(array_map('absint', $slides))) : [];
            $payload['attachment_ids'] = $ids;
        } elseif ($format === FormatDetector::FORMAT_IMAGE) {
            $imgId = FormatDetector::singleImageId($postId);
            if ($imgId > 0) {
                $payload['attachment_id'] = $imgId;
            }
        } else {
            $thumbId = (int) get_post_thumbnail_id($postId);
            if ($thumbId > 0) {
                $payload['attachment_id'] = $thumbId;
            }
            $articleUrl = (string) get_post_meta($postId, '_reals_article_url', true);
            $permalink = $articleUrl !== '' ? $articleUrl : get_permalink($postId);
            if (is_string($permalink) && $permalink !== '') {
                $payload['link'] = $permalink;
            }
        }
        return $payload;
    }

    /**
     * Naplánuje PollJob (volá PublishJob / PollJob).
     */
    public static function schedulePoll(int $jobId, int $delaySeconds = 15): void
    {
        if (!function_exists('as_schedule_single_action')) {
            return;
        }
        as_schedule_single_action(
            time() + max(5, $delaySeconds),
            self::HOOK_POLL,
            ['job_id' => $jobId],
            \Reals\Plugin::AS_GROUP
        );
    }

    /**
     * Naplánuje retry PublishJob s backoffem.
     */
    public static function scheduleRetry(int $jobId, int $delaySeconds): void
    {
        if (!function_exists('as_schedule_single_action')) {
            return;
        }
        $repo = new JobRepository();
        $repo->setStatus($jobId, JobRepository::STATUS_PENDING);
        as_schedule_single_action(
            time() + max(30, $delaySeconds),
            self::HOOK_PUBLISH,
            ['job_id' => $jobId],
            \Reals\Plugin::AS_GROUP
        );
    }

    public static function recoverStuck(): void
    {
        $n = (new JobRepository())->recoverStuckProcessing(15, false);
        if ($n > 0) {
            Logger::log(0, 'warning', "Recovered $n stuck processing jobs");
        }
        ImageConverter::cleanup(86400);
    }
}
