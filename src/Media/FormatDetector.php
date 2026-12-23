<?php
declare(strict_types=1);

namespace Reals\Media;

/**
 * Určí cílový formát obsahu na základě meta polí příspěvku.
 *
 * Formáty:
 *  - video     : Reels / TikTok Video
 *  - carousel  : 2+ obrázků (IG carousel / TT Photo / FB multiphoto)
 *  - image     : 1 obrázek (galerie nebo náhledový obrázek příspěvku)
 *  - article   : text + odkaz (bez média v Reals meta)
 */
final class FormatDetector
{
    public const FORMAT_VIDEO     = 'video';
    public const FORMAT_CAROUSEL  = 'carousel';
    public const FORMAT_IMAGE     = 'image';
    public const FORMAT_ARTICLE   = 'article';

    public const IG_CAROUSEL_MIN = 2;
    public const IG_CAROUSEL_MAX = 10;

    public const TT_PHOTO_MIN = 2;
    public const TT_PHOTO_MAX = 35;

    /**
     * @return self::FORMAT_*
     */
    public static function detect(int $postId): string
    {
        if ($postId <= 0) {
            return self::FORMAT_ARTICLE;
        }

        $videoId = (int) get_post_meta($postId, '_reals_video_id', true);
        if ($videoId > 0 && self::attachmentExists($videoId)) {
            return self::FORMAT_VIDEO;
        }

        $slides = get_post_meta($postId, '_reals_slides', true);
        $slideIds = is_array($slides) ? array_values(array_filter(array_map('absint', $slides))) : [];
        $validSlides = array_values(array_filter($slideIds, [self::class, 'attachmentExists']));

        if (count($validSlides) >= 2) {
            return self::FORMAT_CAROUSEL;
        }
        if (count($validSlides) === 1) {
            return self::FORMAT_IMAGE;
        }

        // Jeden náhledový obrázek WP = single image post (FB photo / LI image).
        $thumbId = (int) get_post_thumbnail_id($postId);
        if ($thumbId > 0 && self::attachmentExists($thumbId)) {
            return self::FORMAT_IMAGE;
        }

        return self::FORMAT_ARTICLE;
    }

    /**
     * ID jediného obrázku (slides[0] nebo featured image).
     */
    public static function singleImageId(int $postId): int
    {
        $slides = get_post_meta($postId, '_reals_slides', true);
        $slideIds = is_array($slides) ? array_values(array_filter(array_map('absint', $slides))) : [];
        foreach ($slideIds as $id) {
            if (self::attachmentExists($id)) {
                return $id;
            }
        }
        $thumbId = (int) get_post_thumbnail_id($postId);
        return ($thumbId > 0 && self::attachmentExists($thumbId)) ? $thumbId : 0;
    }

    /**
     * @return array{min:int,max:int}
     */
    public static function carouselLimits(string $network): array
    {
        return match (strtolower($network)) {
            'instagram' => ['min' => self::IG_CAROUSEL_MIN, 'max' => self::IG_CAROUSEL_MAX],
            'tiktok'    => ['min' => self::TT_PHOTO_MIN, 'max' => self::TT_PHOTO_MAX],
            'facebook'  => ['min' => 2, 'max' => 10],
            default     => ['min' => 2, 'max' => 10],
        };
    }

    private static function attachmentExists(int $attachmentId): bool
    {
        if ($attachmentId <= 0) {
            return false;
        }
        $path = get_attached_file($attachmentId);
        return is_string($path) && $path !== '' && is_readable($path);
    }
}
