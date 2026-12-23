<?php
declare(strict_types=1);

namespace Reals\Media;

use Reals\Logging\Logger;

/**
 * Validace médií před odesláním do API (existence, velikost, kodek, aspect ratio, moov atom).
 */
final class MediaValidator
{
    /** Max. velikost videa (MB) – bezpečná hranice pro Meta/TikTok upload. */
    public const MAX_VIDEO_MB = 1024;

    /** Max. velikost obrázku (MB). */
    public const MAX_IMAGE_MB = 30;

    public const IG_VIDEO_MAX_MB = 300;
    public const FB_REELS_MAX_MB = 1024;
    public const TT_VIDEO_MAX_MB = 287;

    public const IG_DURATION_MIN = 3;
    public const IG_DURATION_MAX = 900;   // 15 min
    public const FB_REELS_DURATION_MIN = 3;
    public const FB_REELS_DURATION_MAX = 90;
    /** Běžné Page video (ne Reels) – Graph API ~20 min. */
    public const FB_PAGE_VIDEO_DURATION_MIN = 1;
    public const FB_PAGE_VIDEO_DURATION_MAX = 1200;
    public const TT_DURATION_MIN = 3;
    public const TT_DURATION_MAX = 600;

    /** Preferovaný vertikální poměr pro Reels/TikTok (9:16 ± tolerance). */
    public const VERTICAL_RATIO = 9 / 16;
    public const VERTICAL_TOLERANCE = 0.08;

    /** Instagram feed/carousel aspect range (šířka:výška). */
    public const IG_RATIO_MIN = 4 / 5;   // 0.8
    public const IG_RATIO_MAX = 1.91;

    /**
     * @return array{ok:bool, errors:list<string>, warnings:list<string>, meta:array<string,mixed>}
     */
    public static function validateVideo(int $attachmentId, string $network = 'instagram'): array
    {
        $errors   = [];
        $warnings = [];
        $meta     = [];

        $path = self::resolvePath($attachmentId);
        if ($path === null) {
            return self::fail(['Soubor videa neexistuje nebo není čitelný.'], [], ['attachment_id' => $attachmentId]);
        }

        $size = filesize($path);
        if ($size === false || $size <= 0) {
            return self::fail(['Nelze zjistit velikost souboru videa.'], [], ['path' => $path]);
        }
        $meta['size_bytes'] = $size;
        $meta['size_mb']    = round($size / 1048576, 2);

        $net = strtolower($network);
        $maxMb = match ($net) {
            'instagram' => self::IG_VIDEO_MAX_MB,
            'facebook'  => self::FB_REELS_MAX_MB,
            'tiktok'    => self::TT_VIDEO_MAX_MB,
            default     => self::MAX_VIDEO_MB,
        };
        if ($size > $maxMb * 1048576) {
            $errors[] = sprintf('Video překračuje limit %d MB pro %s (má %.1f MB).', $maxMb, $network, $meta['size_mb']);
        }

        $duration = self::videoDurationSeconds($attachmentId, $path);
        if ($duration !== null) {
            $meta['duration_s'] = $duration;
            [$dMin, $dMax] = match ($net) {
                'instagram' => [self::IG_DURATION_MIN, self::IG_DURATION_MAX],
                // FB: Reels max 90 s; delší jde jako Page video – validujeme širší limit.
                'facebook'  => [self::FB_PAGE_VIDEO_DURATION_MIN, self::FB_PAGE_VIDEO_DURATION_MAX],
                'tiktok'    => [self::TT_DURATION_MIN, self::TT_DURATION_MAX],
                default     => [1, 3600],
            };
            if ($duration < $dMin || $duration > $dMax) {
                $errors[] = sprintf(
                    'Délka videa %.1f s je mimo limit %s (%d–%d s).',
                    $duration,
                    $network,
                    $dMin,
                    $dMax
                );
            } elseif ($net === 'facebook' && $duration > self::FB_REELS_DURATION_MAX) {
                $warnings[] = sprintf(
                    'Video má %.0f s – na Facebooku se odešle jako Page video (ne Reels, limit 90 s).',
                    $duration
                );
                $meta['fb_as_page_video'] = true;
            }
        } else {
            $warnings[] = 'Nepodařilo se zjistit délku videa.';
        }

        $mime = (string) get_post_mime_type($attachmentId);
        $meta['mime'] = $mime;
        $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $meta['ext'] = $ext;

        if (!in_array($ext, ['mp4', 'mov'], true) && !str_contains($mime, 'mp4') && !str_contains($mime, 'quicktime')) {
            $errors[] = 'Podporované formáty videa jsou MP4 a MOV.';
        }

        // Binární kontrola moov atomu (faststart).
        $moovOk = self::hasFaststartMoov($path);
        $meta['faststart'] = $moovOk;
        if (!$moovOk) {
            // Tvrdá chyba jen když nelze spolehnout na auto-opravu v PublishJob (ffmpeg).
            // Zde varování; PublishJob zavolá VideoOptimizer a případně selže znovu.
            $warnings[] = 'Video nemá moov atom na začátku (chybí faststart). Plugin se pokusí o automatickou opravu přes ffmpeg.';
            $meta['needs_faststart'] = true;
        }

        // Rozměry a aspect (pokud je k dispozici getID3 nebo ffprobe; fallback na WP metadata).
        $dims = self::videoDimensions($attachmentId, $path);
        if ($dims !== null) {
            $meta['width']  = $dims['width'];
            $meta['height'] = $dims['height'];
            $ratio = $dims['width'] > 0 ? $dims['height'] / $dims['width'] : 0;
            $meta['aspect'] = $ratio > 0 ? round($dims['width'] / $dims['height'], 3) : null;

            $isVertical = abs($ratio - (1 / self::VERTICAL_RATIO)) < self::VERTICAL_TOLERANCE
                || abs(($dims['height'] / max(1, $dims['width'])) - (16 / 9)) < 0.15;

            // Preferujeme 9:16 (height/width ≈ 1.777).
            $hOverW = $dims['height'] / max(1, $dims['width']);
            $meta['is_vertical_9_16'] = abs($hOverW - (16 / 9)) < 0.12;

            if (in_array(strtolower($network), ['instagram', 'tiktok'], true) && !$meta['is_vertical_9_16']) {
                $warnings[] = sprintf(
                    'Pro Reels/TikTok se doporučuje vertikální formát 9:16 (aktuálně %dx%d, poměr ≈ %.2f).',
                    $dims['width'],
                    $dims['height'],
                    $dims['width'] / max(1, $dims['height'])
                );
            }
        } else {
            $warnings[] = 'Nepodařilo se zjistit rozměry videa – aspect ratio nebyl ověřen.';
        }

        $streams = self::inspectVideoStreams($path);
        if ($streams !== null) {
            $meta['codec'] = $streams['video_codec'] ?? null;
            $meta['audio_codec'] = $streams['audio_codec'] ?? null;
            $meta['fps'] = $streams['fps'] ?? null;
            $meta['rotation'] = $streams['rotation'] ?? null;
            $meta['width'] = $meta['width'] ?? ($streams['width'] ?? null);
            $meta['height'] = $meta['height'] ?? ($streams['height'] ?? null);

            $vc = strtolower((string) ($streams['video_codec'] ?? ''));
            if ($vc !== '' && !in_array($vc, ['h264', 'avc1', 'hev1', 'h265', 'hevc'], true)) {
                $errors[] = sprintf('Nepodporovaný video kodek "%s" (očekáváno H.264/H.265).', $vc);
            }
            $ac = strtolower((string) ($streams['audio_codec'] ?? ''));
            if ($ac !== '' && !in_array($ac, ['aac', 'mp3', 'mp4a'], true)) {
                $warnings[] = sprintf('Audio kodek "%s" nemusí být podporován (doporučeno AAC).', $ac);
            }
            $fps = $streams['fps'] ?? null;
            if (is_numeric($fps)) {
                $fps = (float) $fps;
                if ($fps < 23 || $fps > 60) {
                    $warnings[] = sprintf('FPS %.1f je mimo doporučený rozsah 23–60.', $fps);
                }
            }
            $w = (int) ($streams['width'] ?? $meta['width'] ?? 0);
            $h = (int) ($streams['height'] ?? $meta['height'] ?? 0);
            if ($w > 0 && $h > 0) {
                if (min($w, $h) < 360) {
                    $errors[] = sprintf('Rozlišení %dx%d je příliš malé (min. 360 px na kratší straně).', $w, $h);
                }
                if (max($w, $h) > 4096) {
                    $errors[] = sprintf('Rozlišení %dx%d překračuje 4096 px.', $w, $h);
                }
            }
            $rot = (int) ($streams['rotation'] ?? 0);
            if ($rot !== 0 && abs($rot) % 180 !== 0) {
                $warnings[] = sprintf('Video má rotaci %d° – na sítích se může zobrazit špatně.', $rot);
            }
        } else {
            $warnings[] = 'Detailní kontrola kodeku/FPS (ffprobe) není k dispozici.';
        }

        return [
            'ok'       => $errors === [],
            'errors'   => $errors,
            'warnings' => $warnings,
            'meta'     => $meta,
        ];
    }

    /**
     * @return array{ok:bool, errors:list<string>, warnings:list<string>, meta:array<string,mixed>}
     */
    public static function validateImage(int $attachmentId, string $network = 'instagram'): array
    {
        $errors   = [];
        $warnings = [];
        $meta     = [];

        $path = self::resolvePath($attachmentId);
        if ($path === null) {
            return self::fail(['Soubor obrázku neexistuje nebo není čitelný.'], [], ['attachment_id' => $attachmentId]);
        }

        $size = filesize($path);
        if ($size === false || $size <= 0) {
            return self::fail(['Nelze zjistit velikost obrázku.'], [], ['path' => $path]);
        }
        $meta['size_bytes'] = $size;
        $meta['size_mb']    = round($size / 1048576, 2);

        if ($size > self::MAX_IMAGE_MB * 1048576) {
            $errors[] = sprintf('Obrázek překračuje limit %d MB.', self::MAX_IMAGE_MB);
        }

        $info = @getimagesize($path);
        if ($info === false) {
            return self::fail(['Soubor není platný obrázek (getimagesize selhalo).'], [], ['path' => $path]);
        }

        $width  = (int) $info[0];
        $height = (int) $info[1];
        $meta['width']  = $width;
        $meta['height'] = $height;
        $meta['mime']   = $info['mime'] ?? '';

        if ($width < 320 || $height < 320) {
            $warnings[] = 'Obrázek má nízké rozlišení (min. doporučeno 320 px na kratší straně).';
        }

        $ratio = $height > 0 ? $width / $height : 0;
        $meta['aspect'] = round($ratio, 3);

        $net = strtolower($network);
        if ($net === 'instagram') {
            if ($ratio < self::IG_RATIO_MIN - 0.02 || $ratio > self::IG_RATIO_MAX + 0.02) {
                $warnings[] = sprintf(
                    'Instagram preferuje poměr 4:5 až 1.91:1 (aktuálně %.2f). Mimo rozsah může dojít k oříznutí.',
                    $ratio
                );
            }
        } elseif ($net === 'tiktok') {
            // TikTok Photo Mode toleruje různé poměry, ale 9:16 / 1:1 / 4:5 jsou bezpečné.
            if ($ratio < 0.5 || $ratio > 2.0) {
                $warnings[] = sprintf('Neobvyklý poměr stran pro TikTok Photo Mode (%.2f).', $ratio);
            }
        }

        return [
            'ok'       => $errors === [],
            'errors'   => $errors,
            'warnings' => $warnings,
            'meta'     => $meta,
        ];
    }

    /**
     * Binární inspekce MP4: zjišťuje, zda se atom „moov“ vyskytuje před „mdat“.
     * Čte pouze hlavičku (prvních ~2 MB nebo do nalezení obou atomů).
     */
    public static function hasFaststartMoov(string $path): bool
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return false;
        }

        $moovPos = null;
        $mdatPos = null;
        $offset  = 0;
        $maxRead = 2 * 1024 * 1024; // 2 MB stačí pro typickou hlavičku

        try {
            while (!feof($fh) && $offset < $maxRead && ($moovPos === null || $mdatPos === null)) {
                $header = fread($fh, 8);
                if ($header === false || strlen($header) < 8) {
                    break;
                }
                $size = unpack('N', substr($header, 0, 4))[1];
                $type = substr($header, 4, 4);

                if ($size === 1) {
                    // 64-bit size
                    $ext = fread($fh, 8);
                    if ($ext === false || strlen($ext) < 8) {
                        break;
                    }
                    $hi = unpack('N', substr($ext, 0, 4))[1];
                    $lo = unpack('N', substr($ext, 4, 4))[1];
                    $size = ($hi << 32) + $lo;
                    $headerLen = 16;
                } elseif ($size === 0) {
                    // až do konce souboru
                    break;
                } else {
                    $headerLen = 8;
                }

                if ($type === 'moov' && $moovPos === null) {
                    $moovPos = $offset;
                } elseif ($type === 'mdat' && $mdatPos === null) {
                    $mdatPos = $offset;
                }

                // Posun na další box (mínus už přečtená hlavička).
                $skip = $size - $headerLen;
                if ($skip > 0) {
                    if (fseek($fh, $skip, SEEK_CUR) !== 0) {
                        break;
                    }
                }
                $offset += $size;
            }
        } finally {
            fclose($fh);
        }

        if ($moovPos === null) {
            return false; // moov nenalezen v prohledané části
        }
        if ($mdatPos === null) {
            // mdat ještě nepřišel → moov je pravděpodobně na začátku
            return true;
        }
        return $moovPos < $mdatPos;
    }

    /** @return array{width:int,height:int}|null */
    private static function videoDimensions(int $attachmentId, string $path): ?array
    {
        // WordPress attachment metadata (pokud bylo vyplněno při uploadu).
        $meta = wp_get_attachment_metadata($attachmentId);
        if (is_array($meta) && isset($meta['width'], $meta['height']) && (int) $meta['width'] > 0) {
            return ['width' => (int) $meta['width'], 'height' => (int) $meta['height']];
        }

        // Fallback: getID3, pokud je k dispozici (některé instalace WP ho mají).
        if (function_exists('wp_read_video_metadata')) {
            $info = wp_read_video_metadata($path);
            if (is_array($info) && !empty($info['width']) && !empty($info['height'])) {
                return ['width' => (int) $info['width'], 'height' => (int) $info['height']];
            }
        }

        return null;
    }

    private static function resolvePath(int $attachmentId): ?string
    {
        if ($attachmentId <= 0) {
            return null;
        }
        $path = get_attached_file($attachmentId);
        if (!is_string($path) || $path === '' || !is_readable($path)) {
            return null;
        }
        return $path;
    }

    /**
     * @param list<string> $errors
     * @param list<string> $warnings
     * @param array<string,mixed> $meta
     * @return array{ok:bool, errors:list<string>, warnings:list<string>, meta:array<string,mixed>}
     */
    private static function fail(array $errors, array $warnings = [], array $meta = []): array
    {
        return [
            'ok'       => false,
            'errors'   => $errors,
            'warnings' => $warnings,
            'meta'     => $meta,
        ];
    }


    /**
     * @return array{video_codec?:string,audio_codec?:string,fps?:float,width?:int,height?:int,rotation?:int}|null
     */
    private static function inspectVideoStreams(string $path): ?array
    {
        if (!function_exists('shell_exec')) {
            return null;
        }
        $ffprobe = null;
        foreach (['/usr/bin/ffprobe', '/usr/local/bin/ffprobe', 'ffprobe'] as $bin) {
            if ($bin === 'ffprobe' || is_executable($bin)) {
                $ffprobe = $bin;
                break;
            }
        }
        if ($ffprobe === null) {
            return null;
        }
        $cmd = sprintf(
            '%s -v quiet -print_format json -show_streams -show_format %s 2>/dev/null',
            escapeshellcmd($ffprobe) === $ffprobe ? $ffprobe : escapeshellarg($ffprobe),
            escapeshellarg($path)
        );
        // Prefer absolute path without shell metacharacters
        if ($ffprobe !== 'ffprobe' && is_executable($ffprobe)) {
            $cmd = escapeshellarg($ffprobe) . ' -v quiet -print_format json -show_streams -show_format ' . escapeshellarg($path) . ' 2>/dev/null';
        }
        $out = @shell_exec($cmd);
        if (!is_string($out) || $out === '') {
            return null;
        }
        $data = json_decode($out, true);
        if (!is_array($data) || empty($data['streams']) || !is_array($data['streams'])) {
            return null;
        }
        $result = [];
        foreach ($data['streams'] as $s) {
            if (!is_array($s)) {
                continue;
            }
            $type = (string) ($s['codec_type'] ?? '');
            if ($type === 'video' && empty($result['video_codec'])) {
                $result['video_codec'] = (string) ($s['codec_name'] ?? '');
                $result['width'] = (int) ($s['width'] ?? 0);
                $result['height'] = (int) ($s['height'] ?? 0);
                $rot = 0;
                if (isset($s['tags']['rotate']) && is_numeric($s['tags']['rotate'])) {
                    $rot = (int) $s['tags']['rotate'];
                }
                if (!empty($s['side_data_list']) && is_array($s['side_data_list'])) {
                    foreach ($s['side_data_list'] as $sd) {
                        if (is_array($sd) && isset($sd['rotation']) && is_numeric($sd['rotation'])) {
                            $rot = (int) $sd['rotation'];
                        }
                    }
                }
                $result['rotation'] = $rot;
                $fps = null;
                if (!empty($s['avg_frame_rate']) && is_string($s['avg_frame_rate']) && str_contains($s['avg_frame_rate'], '/')) {
                    [$a, $b] = array_map('floatval', explode('/', $s['avg_frame_rate'], 2));
                    if ($b > 0) {
                        $fps = $a / $b;
                    }
                } elseif (!empty($s['r_frame_rate']) && is_string($s['r_frame_rate']) && str_contains($s['r_frame_rate'], '/')) {
                    [$a, $b] = array_map('floatval', explode('/', $s['r_frame_rate'], 2));
                    if ($b > 0) {
                        $fps = $a / $b;
                    }
                }
                if ($fps !== null) {
                    $result['fps'] = round($fps, 2);
                }
            }
            if ($type === 'audio' && empty($result['audio_codec'])) {
                $result['audio_codec'] = (string) ($s['codec_name'] ?? '');
            }
        }
        return $result === [] ? null : $result;
    }

    private static function videoDurationSeconds(int $attachmentId, string $path): ?float
    {
        $meta = wp_get_attachment_metadata($attachmentId);
        if (is_array($meta) && isset($meta['length']) && is_numeric($meta['length'])) {
            return (float) $meta['length'];
        }
        if (is_array($meta) && isset($meta['length_formatted']) && is_string($meta['length_formatted'])) {
            $parts = array_map('intval', explode(':', $meta['length_formatted']));
            if (count($parts) === 3) {
                return (float) ($parts[0] * 3600 + $parts[1] * 60 + $parts[2]);
            }
            if (count($parts) === 2) {
                return (float) ($parts[0] * 60 + $parts[1]);
            }
        }
        if (function_exists('shell_exec') && is_executable('/usr/bin/ffprobe')) {
            $cmd = sprintf(
                'ffprobe -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 %s 2>/dev/null',
                escapeshellarg($path)
            );
            $out = @shell_exec($cmd);
            if (is_string($out) && is_numeric(trim($out))) {
                return (float) trim($out);
            }
        }
        return null;
    }

}
