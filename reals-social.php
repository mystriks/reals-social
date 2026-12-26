<?php
/**
 * Plugin Name:       Reals Social Publisher
 * Description:       Správa a automatické publikování obsahu (videa, články, galerie) na Facebook, Instagram a TikTok.
 * Version:           1.4.1
 * Requires at least: 6.2
 * Requires PHP:      8.1
 * Text Domain:       reals-social
 * Domain Path:       /languages
 */

defined('ABSPATH') || exit;

define('REALS_VERSION', '1.4.1');
define('REALS_DB_VERSION', '3');
define('REALS_FILE', __FILE__);
define('REALS_DIR', plugin_dir_path(__FILE__));
define('REALS_URL', plugin_dir_url(__FILE__));

if (version_compare(PHP_VERSION, '8.1', '<')) {
    add_action('admin_notices', static function () {
        echo '<div class="notice notice-error"><p>' .
            esc_html__('Reals Social Publisher vyžaduje PHP 8.1 nebo novější.', 'reals-social') .
            '</p></div>';
    });
    return;
}

// Composer (volitelné) + vlastní PSR-4 autoloader jako záloha.
if (is_readable(REALS_DIR . 'vendor/autoload.php')) {
    require_once REALS_DIR . 'vendor/autoload.php';
}
require_once REALS_DIR . 'src/Autoloader.php';
\Reals\Autoloader::register(REALS_DIR . 'src/');

// Action Scheduler musí být načten dříve než plugins_loaded (priorita 0).
// Pokud ho už poskytuje jiný plugin (např. WooCommerce), použije se jeho instance.
$reals_as = REALS_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
if (is_readable($reals_as)) {
    require_once $reals_as;
}
unset($reals_as);

register_activation_hook(__FILE__, [\Reals\Activator::class, 'activate']);
register_deactivation_hook(__FILE__, [\Reals\Activator::class, 'deactivate']);

add_action('plugins_loaded', [\Reals\Plugin::class, 'boot']);
