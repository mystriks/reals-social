<?php
// Při odinstalaci se data smažou jen pokud je to výslovně povoleno (výchozí: zachovat).
declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

if (get_option('reals_delete_data_on_uninstall') === '1') {
    global $wpdb;
    foreach (['accounts', 'jobs', 'logs', 'slots'] as $t) {
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}reals_{$t}");
    }
    delete_option('reals_db_version');
    delete_option('reals_enable_posts');
    delete_option('reals_credentials');
    delete_option('reals_defaults');
    delete_option('reals_delete_data_on_uninstall');
}
