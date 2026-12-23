<?php
declare(strict_types=1);

namespace Reals\Media;

use Reals\Database\Schema;
use Reals\Jobs\JobRepository;
use Reals\Logging\Logger;

/**
 * Po úspěšném publikování na všechny vybrané sítě volitelně smaže zdrojové video z WP.
 */
final class MediaCleanup
{
    public const META_DELETE_VIDEO = '_reals_delete_video_after_publish';

    /**
     * Volat po přechodu jobu do stavu published.
     * Video se maže jen když:
     *  - u příspěvku je zaškrtnuto smazání,
     *  - existuje _reals_video_id,
     *  - žádný job pro tento post (stejné video) už není pending/queued/processing/polling,
     *  - alespoň jeden video job je published,
     *  - žádný video job pro toto video není failed (jinak bysme smazali před opravou).
     */
    public static function maybeDeleteVideoAfterSuccess(int $postId, int $completedJobId = 0): void
    {
        if ($postId <= 0) {
            return;
        }
        if ((int) get_post_meta($postId, self::META_DELETE_VIDEO, true) !== 1) {
            return;
        }

        $videoId = (int) get_post_meta($postId, '_reals_video_id', true);
        if ($videoId <= 0) {
            return;
        }

        // Attachment už nemusí existovat.
        if (get_post($videoId) === null) {
            delete_post_meta($postId, '_reals_video_id');
            return;
        }

        global $wpdb;
        $t = Schema::table('jobs');
        // phpcs:ignore WordPress.DB.PreparedSQL
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, status, format, payload FROM $t WHERE post_id = %d ORDER BY id ASC",
            $postId
        ), ARRAY_A);

        if (!is_array($rows) || $rows === []) {
            return;
        }

        $hasPublishedVideo = false;
        $inFlight = false;
        $hasFailedVideo = false;

        foreach ($rows as $row) {
            if ((string) ($row['format'] ?? '') !== FormatDetector::FORMAT_VIDEO) {
                continue;
            }
            $payload = json_decode((string) ($row['payload'] ?? ''), true);
            $att = is_array($payload) ? (int) ($payload['attachment_id'] ?? 0) : 0;
            // Job bez attachment_id bereme jako „stejné“ video z meta.
            if ($att > 0 && $att !== $videoId) {
                continue;
            }

            $st = (string) ($row['status'] ?? '');
            if (in_array($st, [
                JobRepository::STATUS_PENDING,
                JobRepository::STATUS_QUEUED,
                JobRepository::STATUS_PROCESSING,
                JobRepository::STATUS_POLLING,
            ], true)) {
                $inFlight = true;
                break;
            }
            if ($st === JobRepository::STATUS_PUBLISHED) {
                $hasPublishedVideo = true;
            }
            if ($st === JobRepository::STATUS_FAILED) {
                $hasFailedVideo = true;
            }
        }

        if ($inFlight || !$hasPublishedVideo || $hasFailedVideo) {
            return;
        }

        $ok = wp_delete_attachment($videoId, true);
        if ($ok) {
            delete_post_meta($postId, '_reals_video_id');
            Logger::log($completedJobId, 'info', "Video attachment #$videoId smazáno po úspěšném nahrání na všechny sítě (post=$postId).");
        } else {
            Logger::log($completedJobId, 'warning', "Nepodařilo se smazat video attachment #$videoId (post=$postId).");
        }
    }
}
