<?php
declare(strict_types=1);

namespace Reals;

use Reals\Accounts\AccountRepository;
use Reals\Admin\Diagnostics;
use Reals\Admin\PostMetaBox;
use Reals\Admin\PreviewController;
use Reals\Admin\QueuePage;
use Reals\Admin\SettingsPage;
use Reals\Admin\StudioPage;
use Reals\Auth\OAuthController;
use Reals\Auth\TikTokBroker;
use Reals\Auth\TokenRefresher;
use Reals\Database\Schema;
use Reals\Jobs\Scheduler;
use Reals\Logging\Logger;
use Reals\PostType\RealsPostType;

/** Hlavní třída: registruje hooky a kontroluje závislosti. */
final class Plugin {
    public const AS_GROUP      = 'reals-social';
    public const HOOK_PRUNE    = 'reals_prune_logs';

    public static function boot(): void {
        load_plugin_textdomain('reals-social', false, dirname(plugin_basename(REALS_FILE)) . '/languages');

        // Migrace DB po aktualizaci pluginu.
        
        $storedVer = (string) get_option('reals_plugin_version', '');
        if ($storedVer !== REALS_VERSION) {
            \Reals\Activator::registerCapabilities();
            add_action('admin_init', [\Reals\Activator::class, 'registerCapabilities']);
            update_option('reals_plugin_version', REALS_VERSION, false);
        }

        if (get_option('reals_db_version') !== REALS_DB_VERSION) {
            Schema::install();
        }

        add_action('init', [RealsPostType::class, 'register']);
        add_action('admin_notices', [self::class, 'dependencyNotices']);

        (new OAuthController())->register();
        TikTokBroker::register();
        TokenRefresher::register();
        Scheduler::register();
        add_action(self::HOOK_PRUNE, static fn() => Logger::prune(30));
        add_action('action_scheduler_init', [self::class, 'scheduleRecurring']);

        if (is_admin()) {
            StudioPage::register();
            SettingsPage::register();
            PostMetaBox::register();
            PreviewController::register();
            QueuePage::register();
            Diagnostics::register();
            \Reals\Activator::registerCapabilities();
            add_action('admin_notices', static function (): void {
                if (!current_user_can('manage_options')) {
                    return;
                }
                $warn = get_option('reals_linkedin_token_warn', []);
                if (!is_array($warn) || $warn === []) {
                    return;
                }
                $soon = [];
                foreach ($warn as $id => $exp) {
                    if ((int) $exp > time()) {
                        $soon[] = '#' . $id . ' (' . gmdate('Y-m-d', (int) $exp) . ' UTC)';
                    }
                }
                if ($soon === []) {
                    return;
                }
                echo '<div class="notice notice-warning"><p><strong>Reals Social:</strong> '
                    . esc_html__('LinkedIn token brzy vyprší – znovu připojte profil v Reals → Nastavení → Účty a API: ', 'reals-social')
                    . esc_html(implode(', ', $soon)) . '</p></div>';
            });
        }
    }

    /** Opakované úlohy (Action Scheduler): údržba tokenů a mazání starých logů. */
    public static function scheduleRecurring(): void {
        if (!function_exists('as_has_scheduled_action') || !function_exists('as_schedule_recurring_action')) {
            return;
        }
        if (!as_has_scheduled_action(TokenRefresher::HOOK, [], self::AS_GROUP)) {
            as_schedule_recurring_action(time() + 60, 6 * HOUR_IN_SECONDS, TokenRefresher::HOOK, [], self::AS_GROUP);
        }
        if (!as_has_scheduled_action(\Reals\Jobs\Scheduler::HOOK_RECOVER, [], self::AS_GROUP)) {
            as_schedule_recurring_action(time() + 120, 15 * MINUTE_IN_SECONDS, \Reals\Jobs\Scheduler::HOOK_RECOVER, [], self::AS_GROUP);
        }
        if (!as_has_scheduled_action(self::HOOK_PRUNE, [], self::AS_GROUP)) {
            as_schedule_recurring_action(time() + 300, DAY_IN_SECONDS, self::HOOK_PRUNE, [], self::AS_GROUP);
        }
    }

    public static function dependencyNotices(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        $messages = [];
        if (!function_exists('as_schedule_single_action')) {
            $messages[] = __('Chybí Action Scheduler. Spusťte v adresáři pluginu „composer install“ nebo aktivujte WooCommerce.', 'reals-social');
        }
        if (!extension_loaded('openssl')) {
            $messages[] = __('Chybí PHP rozšíření openssl – tokeny nelze šifrovat.', 'reals-social');
        }
        if (!defined('AUTH_KEY') || strlen((string) AUTH_KEY) < 32 || !defined('SECURE_AUTH_SALT')) {
            $messages[] = __('V wp-config.php chybí silné AUTH_KEY / SECURE_AUTH_SALT – šifrování tokenů je odmítnuto.', 'reals-social');
        }
        $expired = (new AccountRepository())->countByStatus('expired');
        if ($expired > 0) {
            $messages[] = sprintf(
                /* translators: %d počet účtů */
                _n('%d připojený účet vypršel a je nutné jej připojit znovu (Reals → Nastavení).', '%d připojených účtů vypršelo a je nutné je připojit znovu (Reals → Nastavení).', $expired, 'reals-social'),
                $expired
            );
        }
        foreach ($messages as $m) {
            echo '<div class="notice notice-error"><p><strong>Reals Social:</strong> ' . esc_html($m) . '</p></div>';
        }
    }
}
