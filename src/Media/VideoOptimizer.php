<?php
declare(strict_types=1);

namespace Reals\Media;

use Reals\Logging\Logger;

/**
 * Rychlá úprava videa pro API (faststart / moov na začátku) přes ffmpeg.
 * Pouze remux (-c copy), bez re-encode – řádově vteřiny i u 100+ MB.
 */
final class VideoOptimizer
{
    /**
     * Zajistí faststart. Vrací cestu k použitelnému souboru (originál nebo cache).
     */
    public static function ensureFaststart(string $path, int $jobId = 0): ?string
    {
        if ($path === '' || !is_readable($path)) {
            return null;
        }
        if (MediaValidator::hasFaststartMoov($path)) {
            return $path;
        }

        $ffmpeg = self::ffmpegBinary();
        if ($ffmpeg === null) {
            Logger::log($jobId, 'warning', 'Video nemá faststart a ffmpeg není k dispozici – nelze automaticky opravit.');
            return null;
        }

        $cacheDir = self::cacheDir();
        if ($cacheDir === null) {
            return null;
        }

        $dest = $cacheDir . '/fs_' . md5($path . '|' . (string) filesize($path) . '|' . (string) filemtime($path)) . '.mp4';
        if (is_readable($dest) && MediaValidator::hasFaststartMoov($dest)) {
            return $dest;
        }

        $cmd = sprintf(
            '%s -y -i %s -c copy -movflags +faststart %s 2>&1',
            escapeshellarg($ffmpeg),
            escapeshellarg($path),
            escapeshellarg($dest)
        );
        $out = [];
        $code = 0;
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
        exec($cmd, $out, $code);
        if ($code !== 0 || !is_readable($dest)) {
            Logger::log($jobId, 'warning', 'ffmpeg faststart selhal code=' . $code . ' ' . implode(' ', array_slice($out, -3)));
            if (is_file($dest)) {
                @unlink($dest);
            }
            return null;
        }
        if (!MediaValidator::hasFaststartMoov($dest)) {
            Logger::log($jobId, 'warning', 'ffmpeg dokončil remux, ale moov stále není na začátku.');
            return $dest; // stále použitelné pro některé API
        }
        Logger::log($jobId, 'info', 'Video optimalizováno (faststart) → ' . basename($dest));
        return $dest;
    }

    public static function ffmpegBinary(): ?string
    {
        foreach (['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg', 'ffmpeg'] as $bin) {
            if ($bin === 'ffmpeg') {
                // only if which finds it – avoid open_basedir issues
                if (function_exists('shell_exec')) {
                    $which = @shell_exec('command -v ffmpeg 2>/dev/null');
                    if (is_string($which) && trim($which) !== '') {
                        return trim($which);
                    }
                }
                continue;
            }
            if (is_executable($bin)) {
                return $bin;
            }
        }
        return null;
    }

    private static function cacheDir(): ?string
    {
        $upload = wp_upload_dir();
        if (!empty($upload['error'])) {
            return null;
        }
        $dir = trailingslashit($upload['basedir']) . 'reals-social-cache/video';
        if (!is_dir($dir) && !wp_mkdir_p($dir)) {
            return null;
        }
        return $dir;
    }
}
