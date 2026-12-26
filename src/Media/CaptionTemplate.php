<?php
declare(strict_types=1);

namespace Reals\Media;

use Reals\Settings\Options;

/**
 * Generátor a formátovač popisků s podporou placeholderů a limitů sítí.
 *
 * Placeholdery: {title}, {excerpt}, {url}, {hashtags}
 */
final class CaptionTemplate
{
    /** Instagram: max. délka popisku včetně hashtagů. */
    public const IG_MAX_CHARS     = 2200;
    public const IG_MAX_HASHTAGS  = 30;
    public const LI_MAX_CHARS     = 3000;
    public const LI_MAX_HASHTAGS  = 5;

    /** TikTok video. */
    public const TT_VIDEO_MAX     = 2200;
    /** TikTok Photo Mode. */
    public const TT_PHOTO_MAX     = 4000;

    /** Facebook – praktický bezpečný limit pro příspěvek. */
    public const FB_MAX_CHARS     = 5000;

    /**
     * Sestaví finální popisek pro danou síť.
     *
     * Priorita zdroje textu:
     *  1. individuální meta `_reals_caption_{network}` u příspěvku
     *  2. globální šablona z Options::defaults()['caption_template']
     *
     * @param int    $postId
     * @param string $network  facebook|instagram|tiktok
     * @param string $format   video|carousel|article (ovlivní limit TikTok)
     * @param array{strip_links?:bool, max_hashtags?:int} $opts
     */
    public static function build(
        int $postId,
        string $network,
        string $format = 'video',
        array $opts = []
    ): string {
        $network = strtolower($network);
        $custom  = (string) get_post_meta($postId, '_reals_caption_' . $network, true);
        $defaults = Options::defaults();
        $template = $custom !== '' ? $custom : (string) ($defaults['caption_template'] ?? "{title}\n\n{excerpt}\n\n{url}\n\n{hashtags}");
        if (trim($template) === '') {
            $template = "{title}\n\n{excerpt}\n\n{url}\n\n{hashtags}";
        }

        $replacements = self::replacements($postId);
        $caption = str_replace(
            array_keys($replacements),
            array_values($replacements),
            $template
        );

        // Normalizace whitespace.
        $caption = preg_replace("/[ \t]+\n/", "\n", $caption) ?? $caption;
        $caption = preg_replace("/\n{3,}/", "\n\n", $caption) ?? $caption;
        $caption = trim($caption);

        // Hashtagy – deduplikace a formát #tag.
        $caption = self::normalizeHashtags($caption);

        // Studio (a custom popisky bez {hashtags}) ukládají tělo a meta _reals_hashtags zvlášť.
        // Doplň chybějící tagy z meta, aby se skutečně odeslaly do API.
        $caption = self::appendMissingHashtags($caption, (string) ($replacements['{hashtags}'] ?? ''));

        // Volitelné odstranění URL z popisku (Instagram je stejně neklikací).
        $stripLinks = $opts['strip_links'] ?? ($network === 'instagram');
        if ($stripLinks) {
            $caption = self::stripUrls($caption);
        }

        // Limit hashtagů (Instagram).
        $maxTags = $opts['max_hashtags'] ?? match ($network) {
            'instagram' => self::IG_MAX_HASHTAGS,
            'linkedin'  => self::LI_MAX_HASHTAGS,
            default     => 100,
        };
        $caption = self::limitHashtags($caption, $maxTags);

        // Ořez podle limitu sítě (hranice slov).
        $limit = self::charLimit($network, $format);
        $caption = self::truncateAtWord($caption, $limit);

        return $caption;
    }

    /**
     * @return array<string,string>
     */
    public static function replacements(int $postId): array
    {
        $post = get_post($postId);
        $title   = $post ? (string) $post->post_title : '';
        $title   = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title   = wp_strip_all_tags(strip_shortcodes($title));
        $excerpt = '';
        if ($post) {
            $excerpt = $post->post_excerpt !== ''
                ? $post->post_excerpt
                : wp_trim_words(wp_strip_all_tags(strip_shortcodes(html_entity_decode($post->post_content, ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 40, '…');
        }
        $url = $postId > 0 ? (string) get_permalink($postId) : '';

        $rawTags = (string) get_post_meta($postId, '_reals_hashtags', true);
        if ($rawTags === '') {
            $rawTags = (string) (Options::defaults()['default_hashtags'] ?? '');
        }
        $hashtags = self::formatHashtagString($rawTags);

        return [
            '{title}'    => $title,
            '{excerpt}'  => $excerpt,
            '{url}'      => $url,
            '{hashtags}' => $hashtags,
        ];
    }

    public static function charLimit(string $network, string $format = 'video'): int
    {
        return match (strtolower($network)) {
            'instagram' => self::IG_MAX_CHARS,
            'linkedin'  => self::LI_MAX_CHARS,
            'tiktok'    => ($format === 'carousel' || $format === 'photo')
                ? self::TT_PHOTO_MAX
                : self::TT_VIDEO_MAX,
            'facebook'  => self::FB_MAX_CHARS,
            default     => self::IG_MAX_CHARS,
        };
    }

    /**
     * Ořeže text na max. $maxChars znaků (UTF-8), nikdy neusekne uprostřed slova ani hashtagu.
     */
    public static function truncateAtWord(string $text, int $maxChars): string
    {
        if ($maxChars <= 0) {
            return '';
        }
        if (self::len($text) <= $maxChars) {
            return $text;
        }

        $slice = self::sub($text, 0, $maxChars);

        // Najdi poslední mezeru / konec řádku, aby se nezlomilo slovo.
        $break = max(
            self::rpos($slice, ' ') ?: 0,
            self::rpos($slice, "\n") ?: 0
        );

        if ($break > (int) ($maxChars * 0.6)) {
            $slice = self::sub($slice, 0, $break);
        }

        // Pokud jsme usekli uprostřed hashtagu (#něco), odebereme neúplný tag.
        if (preg_match('/#\S*$/u', $slice, $m) && !preg_match('/#\S+\s*$/u', $slice)) {
            $slice = preg_replace('/#\S*$/u', '', $slice) ?? $slice;
        }

        return rtrim($slice);
    }

    /** UTF-8 bezpečná délka (mbstring s fallbackem). */
    private static function len(string $s): int
    {
        return function_exists('mb_strlen') ? (int) mb_strlen($s, 'UTF-8') : strlen($s);
    }

    private static function sub(string $s, int $start, ?int $length = null): string
    {
        if (function_exists('mb_substr')) {
            return $length === null
                ? (string) mb_substr($s, $start, null, 'UTF-8')
                : (string) mb_substr($s, $start, $length, 'UTF-8');
        }
        return $length === null ? substr($s, $start) : substr($s, $start, $length);
    }

    private static function rpos(string $haystack, string $needle): int|false
    {
        if (function_exists('mb_strrpos')) {
            return mb_strrpos($haystack, $needle, 0, 'UTF-8');
        }
        return strrpos($haystack, $needle);
    }

    private static function lower(string $s): string
    {
        return function_exists('mb_strtolower') ? (string) mb_strtolower($s, 'UTF-8') : strtolower($s);
    }

    /**
     * Připojí hashtagy z meta, které ještě v popisku nejsou (bez duplicit).
     */
    public static function appendMissingHashtags(string $caption, string $hashtagString): string
    {
        $hashtagString = self::formatHashtagString($hashtagString);
        if ($hashtagString === '') {
            return $caption;
        }
        $existing = self::lower($caption);
        $extra = [];
        foreach (preg_split('/\s+/u', $hashtagString, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $tag) {
            if ($tag === '') {
                continue;
            }
            if (str_contains($existing, self::lower($tag))) {
                continue;
            }
            $extra[] = $tag;
        }
        if ($extra === []) {
            return $caption;
        }
        $caption = rtrim($caption);
        return $caption === ''
            ? implode(' ', $extra)
            : $caption . "\n\n" . implode(' ', $extra);
    }

    /** Převede surový řetězec hashtagů na „#tag1 #tag2 …“ bez duplicit. */
    public static function formatHashtagString(string $raw): string
    {
        $parts = preg_split('/[\s,;]+/u', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $seen  = [];
        $out   = [];
        foreach ($parts as $p) {
            $tag = ltrim(trim($p), '#');
            $tag = preg_replace('/[^\p{L}\p{N}_]/u', '', $tag) ?? '';
            if ($tag === '') {
                continue;
            }
            $key = self::lower($tag);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = '#' . $tag;
        }
        return implode(' ', $out);
    }

    /** Odstraní duplicitní hashtagy v celém textu a sjednotí formát. */
    public static function normalizeHashtags(string $caption): string
    {
        // Najdi všechny #tagy.
        if (!preg_match_all('/#([\p{L}\p{N}_]+)/u', $caption, $matches)) {
            return $caption;
        }
        $seen = [];
        $caption = preg_replace_callback('/#([\p{L}\p{N}_]+)/u', static function (array $m) use (&$seen): string {
            $key = self::lower($m[1]);
            if (isset($seen[$key])) {
                return ''; // duplicita → prázdný řetězec
            }
            $seen[$key] = true;
            return '#' . $m[1];
        }, $caption) ?? $caption;

        // Úklid vícenásobných mezer po odstranění.
        $caption = preg_replace('/[ \t]{2,}/', ' ', $caption) ?? $caption;
        return trim($caption);
    }

    public static function limitHashtags(string $caption, int $max): string
    {
        if ($max <= 0) {
            return preg_replace('/#\S+/u', '', $caption) ?? $caption;
        }
        $count = 0;
        $caption = preg_replace_callback('/#([\p{L}\p{N}_]+)/u', static function (array $m) use (&$count, $max): string {
            $count++;
            return $count <= $max ? '#' . $m[1] : '';
        }, $caption) ?? $caption;

        $caption = preg_replace('/[ \t]{2,}/', ' ', $caption) ?? $caption;
        return trim($caption);
    }

    public static function stripUrls(string $text): string
    {
        $text = preg_replace(
            '#https?://[^\s<>"\')\]]+#iu',
            '',
            $text
        ) ?? $text;
        $text = preg_replace('/[ \t]{2,}/', ' ', $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
        return trim($text);
    }

    /** TikTok počítá UTF-16 code units (emoji = 2). */
    public static function utf16Length(string $text): int
    {
        if (function_exists('mb_convert_encoding')) {
            $u16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
            return is_string($u16) ? (int) (strlen($u16) / 2) : strlen($text);
        }
        return function_exists('mb_strlen') ? (int) mb_strlen($text, 'UTF-8') : strlen($text);
    }

    public static function truncateUtf16(string $text, int $maxUnits): string
    {
        if (self::utf16Length($text) <= $maxUnits) {
            return $text;
        }
        // Binary search by code points
        $len = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        $lo = 0;
        $hi = $len;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            $slice = function_exists('mb_substr') ? mb_substr($text, 0, $mid, 'UTF-8') : substr($text, 0, $mid);
            if (self::utf16Length($slice) <= $maxUnits) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        $out = function_exists('mb_substr') ? mb_substr($text, 0, $lo, 'UTF-8') : substr($text, 0, $lo);
        return rtrim($out);
    }
}
