<?php
declare(strict_types=1);

namespace Reals\Admin;

use Reals\Accounts\AccountRepository;
use Reals\Media\ImageConverter;

/**
 * Diagnostika serveru a konfigurace + globální admin notice pro expired účty.
 */
final class Diagnostics
{
    public static function register(): void
    {
        add_action('admin_notices', [self::class, 'expiredNotice']);
    }

    public static function expiredNotice(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $n = (new AccountRepository())->countByStatus('expired');
        if ($n <= 0) {
            return;
        }
        $url = admin_url('edit.php?post_type=reals&page=reals-settings');
        // Settings page slug may vary – fallback to accounts tab if SettingsPage uses different slug.
        if (!menu_page_url('reals-settings', false)) {
            $url = admin_url('options-general.php?page=reals-settings');
        }
        echo '<div class="notice notice-error"><p><strong>Reals Social:</strong> ';
        echo esc_html(sprintf(
            _n(
                '%d připojený účet vypršel – je nutné jej znovu autorizovat.',
                '%d připojených účtů vypršelo – je nutné je znovu autorizovat.',
                $n,
                'reals-social'
            ),
            $n
        ));
        echo ' <a href="' . esc_url($url) . '">' . esc_html__('Přejít do nastavení', 'reals-social') . '</a>';
        echo '</p></div>';
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $checks = self::runChecks();
        echo '<div class="wrap"><h1>' . esc_html__('Diagnostika systému', 'reals-social') . '</h1>';
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Kontrola', 'reals-social') . '</th><th>' . esc_html__('Stav', 'reals-social') . '</th><th>' . esc_html__('Detail', 'reals-social') . '</th></tr></thead><tbody>';
        foreach ($checks as $c) {
            $badge = $c['ok'] ? 'published' : 'failed';
            $label = $c['ok'] ? 'OK' : 'PROBLÉM';
            echo '<tr>';
            echo '<td>' . esc_html($c['label']) . '</td>';
            echo '<td><span class="reals-badge reals-badge-' . esc_attr($badge) . '">' . esc_html($label) . '</span></td>';
            echo '<td>' . esc_html($c['detail']) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }

    /**
     * @return list<array{label:string,ok:bool,detail:string}>
     */
    public static function runChecks(): array
    {
        $out = [];

        $out[] = [
            'label'  => 'PHP verze (≥ 8.1)',
            'ok'     => version_compare(PHP_VERSION, '8.1', '>='),
            'detail' => PHP_VERSION,
        ];

        $out[] = [
            'label'  => 'openssl',
            'ok'     => extension_loaded('openssl'),
            'detail' => extension_loaded('openssl') ? 'loaded' : 'chybí',
        ];

        $out[] = [
            'label'  => 'curl',
            'ok'     => extension_loaded('curl'),
            'detail' => extension_loaded('curl') ? 'loaded' : 'chybí',
        ];

        $imagick = extension_loaded('imagick');
        $gd      = extension_loaded('gd');
        $webp    = $gd && function_exists('imagecreatefromwebp');
        $avif    = $gd && function_exists('imagecreatefromavif');
        $out[] = [
            'label'  => 'Imagick / GD (ImageConverter)',
            'ok'     => $imagick || $gd,
            'detail' => sprintf(
                'Imagick: %s, GD: %s, WebP: %s, AVIF: %s',
                $imagick ? 'ano' : 'ne',
                $gd ? 'ano' : 'ne',
                $webp ? 'ano' : 'ne',
                $avif ? 'ano' : 'ne'
            ),
        ];

        $as = function_exists('as_schedule_single_action');
        $out[] = [
            'label'  => 'Action Scheduler',
            'ok'     => $as,
            'detail' => $as ? 'dostupný' : 'chybí (composer install / WooCommerce)',
        ];

        $https = is_ssl() || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
        $home  = home_url('/');
        $isLocal = str_contains($home, 'localhost') || str_contains($home, '127.0.0.1') || str_contains($home, '.local');
        $out[] = [
            'label'  => 'Veřejná HTTPS dostupnost',
            'ok'     => $https && !$isLocal,
            'detail' => $home . ($isLocal ? ' (localhost – Meta/TikTok nemohou stahovat média)' : ($https ? '' : ' – chybí HTTPS')),
        ];

        $permalinks = get_option('permalink_structure');
        $out[] = [
            'label'  => 'Pretty permalinks',
            'ok'     => is_string($permalinks) && $permalinks !== '',
            'detail' => $permalinks !== '' && $permalinks !== false ? (string) $permalinks : 'plain (doporučeno zapnout)',
        ];

        $cacheDir = ImageConverter::cacheDir(true);
        $writable = $cacheDir !== null && is_writable($cacheDir);
        $out[] = [
            'label'  => 'Cache adresář (reals-social-cache)',
            'ok'     => $writable,
            'detail' => $cacheDir ?? 'nelze vytvořit',
        ];

        $salts = defined('AUTH_KEY') && strlen((string) AUTH_KEY) >= 32 && defined('SECURE_AUTH_SALT');
        $out[] = [
            'label'  => 'WP salts (TokenVault)',
            'ok'     => $salts,
            'detail' => $salts ? 'OK' : 'slabé / chybějící AUTH_KEY',
        ];

        return $out;
    }
}
