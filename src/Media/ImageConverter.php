<?php
declare(strict_types=1);

namespace Reals\Media;

use Reals\Logging\Logger;

/**
 * Převod nekompatibilních formátů (WebP, AVIF, PNG s alfa) na JPEG + resize pro API limity.
 * TikTok Photo Mode: JPEG/WebP, max 1080p, max 20 MB, min ~360px na stranu.
 * Instagram: JPEG, veřejná URL.
 */
final class ImageConverter
{
    public const CACHE_SUBDIR = 'reals-social-cache';
    public const JPEG_QUALITY = 90;

    /** TikTok / bezpečný strop delší strany (1080p). */
    public const MAX_EDGE = 1080;

    /** TikTok/video picture min (oba rozměry). */
    public const MIN_EDGE = 360;

    /**
     * Vrací cestu k JPEG v limitech MAX_EDGE (vytvoří cache při potřebě).
     * Při selhání vrací null.
     */
    public static function toJpeg(int $attachmentId, int $jobId = 0): ?string
    {
        $path = get_attached_file($attachmentId);
        if (!is_string($path) || $path === '' || !is_readable($path)) {
            self::log($jobId, 'error', 'ImageConverter: soubor neexistuje', ['attachment_id' => $attachmentId]);
            return null;
        }

        $mime = (string) (get_post_mime_type($attachmentId) ?: '');
        if ($mime === '' && function_exists('mime_content_type')) {
            $detected = @mime_content_type($path);
            $mime = is_string($detected) ? $detected : '';
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        $dims = @getimagesize($path);
        $w = is_array($dims) ? (int) ($dims[0] ?? 0) : 0;
        $h = is_array($dims) ? (int) ($dims[1] ?? 0) : 0;

        $isJpeg = str_contains($mime, 'jpeg') || in_array($ext, ['jpg', 'jpeg'], true);
        $needsResize = ($w > 0 && $h > 0) && (max($w, $h) > self::MAX_EDGE || min($w, $h) < self::MIN_EDGE);
        // Příliš malý obrázek – TikTok picture_size_check_failed
        if ($w > 0 && $h > 0 && min($w, $h) < self::MIN_EDGE) {
            self::log($jobId, 'error', 'ImageConverter: obrázek je menší než ' . self::MIN_EDGE . 'px', [
                'attachment_id' => $attachmentId,
                'width'         => $w,
                'height'        => $h,
            ]);
            return null;
        }

        // JPEG v limitech – použít originál
        if ($isJpeg && !$needsResize) {
            return $path;
        }

        $cacheDir = self::cacheDir();
        if ($cacheDir === null) {
            self::log($jobId, 'error', 'ImageConverter: nelze vytvořit cache adresář');
            return null;
        }

        $hash = md5($path . '|' . (string) @filemtime($path) . '|' . (string) @filesize($path) . '|e' . self::MAX_EDGE);
        $destPath = $cacheDir . '/' . $hash . '.jpg';

        if (is_readable($destPath)) {
            return $destPath;
        }

        $converted = self::convertWithImagick($path, $destPath)
            ?? self::convertWithGd($path, $destPath);

        if ($converted === null) {
            self::log($jobId, 'error', 'ImageConverter: převod selhal (Imagick i GD)', [
                'attachment_id' => $attachmentId,
                'mime'          => $mime,
                'path'          => $path,
                'width'         => $w,
                'height'        => $h,
            ]);
            return null;
        }

        return $converted;
    }


    /**
     * JPEG + volitelný ořez do IG feed rozsahu (4:5–1.91:1).
     */
    public static function toJpegForNetwork(int $attachmentId, string $network, int $jobId = 0): ?string
    {
        $path = self::toJpeg($attachmentId, $jobId);
        if ($path === null) {
            return null;
        }
        if (strtolower($network) !== 'instagram') {
            return $path;
        }
        return self::cropToInstagramRatio($path, $jobId) ?? $path;
    }

    private static function cropToInstagramRatio(string $path, int $jobId): ?string
    {
        $info = @getimagesize($path);
        if ($info === false) {
            return null;
        }
        $w = (int) $info[0];
        $h = (int) $info[1];
        if ($w <= 0 || $h <= 0) {
            return null;
        }
        $ratio = $w / $h;
        $minR = 4 / 5;   // 0.8
        $maxR = 1.91;
        if ($ratio >= $minR - 0.01 && $ratio <= $maxR + 0.01) {
            return $path; // already OK
        }
        // Crop center to nearest bound
        if ($ratio < $minR) {
            // too tall → crop height
            $newH = (int) round($w / $minR);
            $x = 0;
            $y = max(0, (int) (($h - $newH) / 2));
            $tw = $w;
            $th = min($newH, $h);
        } else {
            // too wide → crop width
            $newW = (int) round($h * $maxR);
            $x = max(0, (int) (($w - $newW) / 2));
            $y = 0;
            $tw = min($newW, $w);
            $th = $h;
        }
        $cacheDir = self::cacheDir();
        if ($cacheDir === null) {
            return null;
        }
        $dest = $cacheDir . '/' . md5($path . '|igcrop|' . $tw . 'x' . $th) . '.jpg';
        if (is_readable($dest)) {
            return $dest;
        }
        if (extension_loaded('imagick') && class_exists(\Imagick::class)) {
            try {
                $im = new \Imagick($path);
                $im->cropImage($tw, $th, $x, $y);
                $im->setImagePage(0, 0, 0, 0);
                $im->setImageFormat('jpeg');
                $im->setImageCompressionQuality(self::JPEG_QUALITY);
                $im->writeImage($dest);
                $im->destroy();
                return is_readable($dest) ? $dest : null;
            } catch (\Throwable) {
                return null;
            }
        }
        if (!function_exists('imagecreatefromjpeg')) {
            return null;
        }
        $src = @imagecreatefromjpeg($path);
        if ($src === false) {
            return null;
        }
        $dst = imagecreatetruecolor($tw, $th);
        if ($dst === false) {
            imagedestroy($src);
            return null;
        }
        imagecopy($dst, $src, 0, 0, $x, $y, $tw, $th);
        imagedestroy($src);
        $ok = imagejpeg($dst, $dest, self::JPEG_QUALITY);
        imagedestroy($dst);
        return ($ok && is_readable($dest)) ? $dest : null;
    }

    public static function cleanup(int $maxAgeSeconds = 86400): int
    {
        $dir = self::cacheDir(false);
        if ($dir === null || !is_dir($dir)) {
            return 0;
        }

        $deleted = 0;
        $now = time();
        $files = glob($dir . '/*.{jpg,jpeg}', GLOB_BRACE) ?: [];
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            $mtime = filemtime($file);
            if ($mtime !== false && ($now - $mtime) > $maxAgeSeconds) {
                if (@unlink($file)) {
                    $deleted++;
                }
            }
        }
        return $deleted;
    }

    public static function cacheDir(bool $create = true): ?string
    {
        $upload = wp_upload_dir();
        if (!empty($upload['error'])) {
            return null;
        }
        $dir = trailingslashit($upload['basedir']) . self::CACHE_SUBDIR;
        if ($create && !is_dir($dir)) {
            if (!wp_mkdir_p($dir)) {
                return null;
            }
            $index = $dir . '/index.php';
            if (!file_exists($index)) {
                file_put_contents($index, "<?php\n// Silence is golden.\n");
            }
            $htaccess = $dir . '/.htaccess';
            if (!file_exists($htaccess)) {
                file_put_contents($htaccess, "Options -Indexes\n");
            }
        }
        return is_dir($dir) ? $dir : null;
    }

    /**
     * @return array{0:int,1:int} [newW, newH]
     */
    private static function fitSize(int $w, int $h): array
    {
        if ($w <= 0 || $h <= 0) {
            return [$w, $h];
        }
        $max = max($w, $h);
        if ($max <= self::MAX_EDGE) {
            return [$w, $h];
        }
        $scale = self::MAX_EDGE / $max;
        return [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
    }

    private static function convertWithImagick(string $src, string $dest): ?string
    {
        if (!extension_loaded('imagick') || !class_exists(\Imagick::class)) {
            return null;
        }

        try {
            $im = new \Imagick($src . '[0]');
            if (method_exists($im, 'autoOrient')) {
                $im->autoOrient();
            }
            if ($im->getImageAlphaChannel()) {
                $im->setImageBackgroundColor(new \ImagickPixel('white'));
                $im = $im->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
            }
            $w = $im->getImageWidth();
            $h = $im->getImageHeight();
            [$nw, $nh] = self::fitSize($w, $h);
            if ($nw !== $w || $nh !== $h) {
                $im->resizeImage($nw, $nh, \Imagick::FILTER_LANCZOS, 1, true);
            }
            $im->setImageFormat('jpeg');
            $im->setImageCompressionQuality(self::JPEG_QUALITY);
            $im->stripImage();
            $ok = $im->writeImage($dest);
            $im->clear();
            $im->destroy();
            return ($ok && is_readable($dest)) ? $dest : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function convertWithGd(string $src, string $dest): ?string
    {
        if (!extension_loaded('gd') || !function_exists('imagecreatetruecolor')) {
            return null;
        }

        $info = @getimagesize($src);
        if ($info === false) {
            return null;
        }
        $mime = $info['mime'] ?? '';

        $srcImg = match (true) {
            str_contains($mime, 'jpeg') => @imagecreatefromjpeg($src),
            str_contains($mime, 'png')  => @imagecreatefrompng($src),
            str_contains($mime, 'webp') && function_exists('imagecreatefromwebp')
                => @imagecreatefromwebp($src),
            str_contains($mime, 'avif') && function_exists('imagecreatefromavif')
                => @imagecreatefromavif($src),
            str_contains($mime, 'gif')  => @imagecreatefromgif($src),
            default => false,
        };

        if ($srcImg === false) {
            return null;
        }

        $w = imagesx($srcImg);
        $h = imagesy($srcImg);
        [$nw, $nh] = self::fitSize($w, $h);

        $dst = imagecreatetruecolor($nw, $nh);
        if ($dst === false) {
            imagedestroy($srcImg);
            return null;
        }

        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $nw, $nh, $white);
        imagealphablending($dst, true);
        imagecopyresampled($dst, $srcImg, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($srcImg);

        $ok = imagejpeg($dst, $dest, self::JPEG_QUALITY);
        imagedestroy($dst);

        return ($ok && is_readable($dest)) ? $dest : null;
    }

    private static function log(int $jobId, string $level, string $message, array $context = []): void
    {
        Logger::log($jobId, $level, $message, $context);
    }
}
