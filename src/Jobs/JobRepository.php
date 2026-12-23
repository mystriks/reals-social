<?php
declare(strict_types=1);

namespace Reals\Jobs;

use Reals\Database\Schema;

/**
 * Přístup k tabulce reals_jobs.
 *
 * Stavy: pending | processing | polling | published | failed | cancelled
 */
final class JobRepository
{
    public const STATUS_PENDING     = 'pending';
    public const STATUS_PROCESSING  = 'processing';
    public const STATUS_POLLING     = 'polling';
    public const STATUS_PUBLISHED   = 'published';
    public const STATUS_FAILED      = 'failed';
    public const STATUS_CANCELLED   = 'cancelled';

    /** Alias pro starší kód (queued = pending). */
    public const STATUS_QUEUED = 'queued';

    /**
     * @param array{
     *   post_id:int, account_id:int, format:string, cycle?:int,
     *   scheduled_at:string, caption?:string, payload?:array<string,mixed>
     * } $data
     * @return int job ID (0 při duplicitě / chybě)
     */
    public function create(array $data): int
    {
        global $wpdb;
        $t   = Schema::table('jobs');
        $now = gmdate('Y-m-d H:i:s');

        $row = [
            'post_id'      => (int) $data['post_id'],
            'account_id'   => (int) $data['account_id'],
            'format'       => (string) $data['format'],
            'cycle'        => (int) ($data['cycle'] ?? 0),
            'status'       => self::STATUS_PENDING,
            'scheduled_at' => (string) $data['scheduled_at'],
            'attempts'     => 0,
            'poll_attempts'=> 0,
            'caption'      => $data['caption'] ?? null,
            'payload'      => isset($data['payload']) ? (wp_json_encode($data['payload']) ?: null) : null,
            'created_at'   => $now,
            'updated_at'   => $now,
        ];

        // Idempotence: unique (post_id, account_id, format, cycle)
        // phpcs:ignore WordPress.DB.PreparedSQL
        $existing = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $t WHERE post_id = %d AND account_id = %d AND format = %s AND cycle = %d",
            $row['post_id'],
            $row['account_id'],
            $row['format'],
            $row['cycle']
        ));
        if ($existing > 0) {
            return 0; // duplicita
        }

        $ok = $wpdb->insert($t, $row);
        return $ok ? (int) $wpdb->insert_id : 0;
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        global $wpdb;
        $t = Schema::table('jobs');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", $id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    /**
     * Atomický lock: pending|queued → processing.
     * @return bool true pokud tento proces job zamkl
     */
    public function claim(int $id): bool
    {
        global $wpdb;
        $t = Schema::table('jobs');
        $now = gmdate('Y-m-d H:i:s');
        // phpcs:ignore WordPress.DB.PreparedSQL
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE $t SET status = %s, attempts = attempts + 1, updated_at = %s
             WHERE id = %d AND status IN (%s, %s)",
            self::STATUS_PROCESSING,
            $now,
            $id,
            self::STATUS_PENDING,
            self::STATUS_QUEUED
        ));
        return $updated === 1;
    }

    /**
     * @param array<string,mixed> $fields
     */
    public function update(int $id, array $fields): void
    {
        global $wpdb;
        $fields['updated_at'] = gmdate('Y-m-d H:i:s');
        if (isset($fields['payload']) && is_array($fields['payload'])) {
            $fields['payload'] = wp_json_encode($fields['payload']) ?: null;
        }
        $wpdb->update(Schema::table('jobs'), $fields, ['id' => $id]);
    }

    public function setStatus(int $id, string $status, ?string $errorCode = null, ?string $errorMsg = null): void
    {
        $fields = ['status' => $status];
        if ($errorCode !== null) {
            $fields['last_error_code'] = substr($errorCode, 0, 64);
        }
        if ($errorMsg !== null) {
            $fields['last_error_msg'] = $errorMsg;
        }
        $this->update($id, $fields);
    }

    public function setAsActionId(int $id, int $actionId): void
    {
        $this->update($id, ['as_action_id' => $actionId]);
    }

    /** @return array<string,mixed> */
    public function payload(array $job): array
    {
        $p = json_decode((string) ($job['payload'] ?? ''), true);
        return is_array($p) ? $p : [];
    }

    /**
     * Existuje jakýkoli job pro post+účet (včetně failed/published).
     * Blokuje auto-schedule – znovu jen přes force/manual/retry.
     * Formát se záměrně nebere v úvahu (prevence duplicit článek+video).
     */
    public function hasActive(int $postId, int $accountId, string $format = ''): bool
    {
        global $wpdb;
        $t = Schema::table('jobs');
        // phpcs:ignore WordPress.DB.PreparedSQL
        $n = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $t WHERE post_id = %d AND account_id = %d",
            $postId,
            $accountId
        ));
        return $n > 0;
    }

    /**
     * Běží právě job ve frontě (pending/queued/processing/polling)?
     * Blokuje force/repost, aby nevznikla kolize. Bez filtru formátu.
     */
    public function hasInFlight(int $postId, int $accountId, string $format = ''): bool
    {
        global $wpdb;
        $t = Schema::table('jobs');
        // phpcs:ignore WordPress.DB.PreparedSQL
        $n = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $t
             WHERE post_id = %d AND account_id = %d
               AND status IN (%s, %s, %s, %s)",
            $postId,
            $accountId,
            self::STATUS_PENDING,
            self::STATUS_QUEUED,
            self::STATUS_PROCESSING,
            self::STATUS_POLLING
        ));
        return $n > 0;
    }

    /**
     * Nejnovější job pro post+account (libovolný format / cycle).
     * @return array<string,mixed>|null
     */
    public function latestForAccount(int $postId, int $accountId): ?array
    {
        global $wpdb;
        $t = Schema::table('jobs');
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $t WHERE post_id = %d AND account_id = %d ORDER BY id DESC LIMIT 1",
            $postId,
            $accountId
        ), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    /**
     * Mapa account_id → nejnovější job pro příspěvek.
     * @return array<int, array<string,mixed>>
     */
    public function latestByAccountForPost(int $postId): array
    {
        global $wpdb;
        $t = Schema::table('jobs');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT j.* FROM $t j
             INNER JOIN (
               SELECT account_id, MAX(id) AS mid FROM $t WHERE post_id = %d GROUP BY account_id
             ) x ON j.id = x.mid",
            $postId
        ), ARRAY_A);
        $out = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                $out[(int) $row['account_id']] = $row;
            }
        }
        return $out;
    }

    /**
     * Počet jobů naplánovaných na přesný UTC slot pro účet (obsazenost slotu).
     */
    public function countAtSlot(int $accountId, string $scheduledAtUtc): int
    {
        global $wpdb;
        $t = Schema::table('jobs');
        // phpcs:ignore WordPress.DB.PreparedSQL
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $t
             WHERE account_id = %d AND scheduled_at = %s
               AND status NOT IN (%s, %s)",
            $accountId,
            $scheduledAtUtc,
            self::STATUS_FAILED,
            self::STATUS_CANCELLED
        ));
    }

    /**
     * Další volný cycle pro retry / znovu sdílení.
     */
    public function nextCycle(int $postId, int $accountId, string $format): int
    {
        global $wpdb;
        $t = Schema::table('jobs');
        // phpcs:ignore WordPress.DB.PreparedSQL
        $max = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(cycle) FROM $t WHERE post_id = %d AND account_id = %d AND format = %s",
            $postId,
            $accountId,
            $format
        ));
        return $max + 1;
    }

    /**
     * Joby uvízlé v processing déle než $minutes minut → failed (nebo pending při $requeue).
     * @return int počet obnovených řádků
     */
    public function recoverStuckProcessing(int $minutes = 15, bool $requeue = false): int
    {
        global $wpdb;
        $t = Schema::table('jobs');
        $cutoff = gmdate('Y-m-d H:i:s', time() - max(1, $minutes) * 60);
        $newStatus = $requeue ? self::STATUS_PENDING : self::STATUS_FAILED;
        // phpcs:ignore WordPress.DB.PreparedSQL
        $sql = $wpdb->prepare(
            "UPDATE $t SET status = %s, last_error_msg = %s, updated_at = %s
             WHERE status = %s AND updated_at < %s",
            $newStatus,
            'Auto-recover: stuck in processing',
            gmdate('Y-m-d H:i:s'),
            self::STATUS_PROCESSING,
            $cutoff
        );
        $n = $wpdb->query($sql);
        return is_int($n) ? $n : 0;
    }
}
