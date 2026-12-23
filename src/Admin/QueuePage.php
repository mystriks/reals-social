<?php
declare(strict_types=1);

namespace Reals\Admin;

use Reals\Accounts\AccountRepository;
use Reals\Database\Schema;
use Reals\Jobs\JobRepository;
use Reals\Jobs\Scheduler;
use Reals\Logging\Logger;

/**
 * Admin stránky: Fronta úloh a Logy.
 */
final class QueuePage
{
    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu'], 20);
        add_action('admin_post_reals_queue_retry', [self::class, 'handleRetry']);
        add_action('admin_post_reals_queue_cancel', [self::class, 'handleCancel']);
        add_action('admin_post_reals_logs_prune', [self::class, 'handlePrune']);
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
    }

    public static function menu(): void
    {
        add_submenu_page(
            'edit.php?post_type=reals',
            __('Fronta', 'reals-social'),
            __('Fronta', 'reals-social'),
            'manage_options',
            'reals-queue',
            [self::class, 'renderQueue']
        );
        add_submenu_page(
            'edit.php?post_type=reals',
            __('Logy', 'reals-social'),
            __('Logy', 'reals-social'),
            'manage_options',
            'reals-logs',
            [self::class, 'renderLogs']
        );
        add_submenu_page(
            'edit.php?post_type=reals',
            __('Diagnostika', 'reals-social'),
            __('Diagnostika', 'reals-social'),
            'manage_options',
            'reals-diagnostics',
            [Diagnostics::class, 'render']
        );
    }

    public static function assets(string $hook): void
    {
        if (!str_contains($hook, 'reals-queue') && !str_contains($hook, 'reals-logs') && !str_contains($hook, 'reals-diagnostics')) {
            return;
        }
        wp_enqueue_style('reals-admin', REALS_URL . 'assets/css/admin.css', [], REALS_VERSION);
    }

    public static function renderQueue(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        global $wpdb;
        $t = Schema::table('jobs');
        $status = isset($_GET['status']) ? sanitize_key((string) $_GET['status']) : '';
        $page   = max(1, absint($_GET['paged'] ?? 1));
        $per    = 20;
        $offset = ($page - 1) * $per;

        $where = '1=1';
        $args  = [];
        if ($status !== '') {
            $where .= ' AND status = %s';
            $args[] = $status;
        }
        // phpcs:ignore WordPress.DB.PreparedSQL
        $sqlCount = "SELECT COUNT(*) FROM $t WHERE $where";
        $total = (int) ($args ? $wpdb->get_var($wpdb->prepare($sqlCount, ...$args)) : $wpdb->get_var($sqlCount));

        // phpcs:ignore WordPress.DB.PreparedSQL
        $sql = "SELECT * FROM $t WHERE $where ORDER BY id DESC LIMIT %d OFFSET %d";
        $args2 = array_merge($args, [$per, $offset]);
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args2), ARRAY_A) ?: [];

        $accounts = new AccountRepository();
        $tz = wp_timezone();

        echo '<div class="wrap"><h1>' . esc_html__('Fronta publikování', 'reals-social') . '</h1>';
        echo '<ul class="subsubsub">';
        $statuses = ['', 'pending', 'processing', 'polling', 'published', 'failed', 'cancelled'];
        foreach ($statuses as $s) {
            $label = $s === '' ? __('Vše', 'reals-social') : $s;
            $url = admin_url('edit.php?post_type=reals&page=reals-queue' . ($s !== '' ? '&status=' . $s : ''));
            $cls = $status === $s ? 'current' : '';
            echo '<li><a class="' . esc_attr($cls) . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a> | </li>';
        }
        echo '</ul>';

        echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
        foreach (['ID', 'Příspěvek', 'Účet', 'Formát', 'Plánováno', 'Stav', 'Chyba', 'Akce'] as $h) {
            echo '<th>' . esc_html($h) . '</th>';
        }
        echo '</tr></thead><tbody>';

        if ($rows === []) {
            echo '<tr><td colspan="8">' . esc_html__('Žádné úlohy.', 'reals-social') . '</td></tr>';
        }
        foreach ($rows as $job) {
            $acc = $accounts->find((int) $job['account_id']);
            $accLabel = $acc ? ($acc['label'] . ' (' . $acc['network'] . ')') : '#' . $job['account_id'];
            $postTitle = get_the_title((int) $job['post_id']) ?: ('#' . $job['post_id']);
            $editLink = get_edit_post_link((int) $job['post_id']);
            $schedLocal = '';
            try {
                $dt = new \DateTimeImmutable((string) $job['scheduled_at'], new \DateTimeZone('UTC'));
                $schedLocal = $dt->setTimezone($tz)->format('Y-m-d H:i');
            } catch (\Exception) {
                $schedLocal = (string) $job['scheduled_at'];
            }
            $st = (string) $job['status'];
            echo '<tr>';
            echo '<td>' . (int) $job['id'] . '</td>';
            echo '<td>' . ($editLink ? '<a href="' . esc_url($editLink) . '">' . esc_html($postTitle) . '</a>' : esc_html($postTitle)) . '</td>';
            echo '<td>' . esc_html($accLabel) . '</td>';
            echo '<td>' . esc_html((string) $job['format']) . '</td>';
            echo '<td>' . esc_html($schedLocal) . '</td>';
            echo '<td><span class="reals-badge reals-badge-' . esc_attr($st) . '">' . esc_html($st) . '</span>';
            if (!empty($job['remote_url'])) {
                echo ' <a href="' . esc_url((string) $job['remote_url']) . '" target="_blank" rel="noopener">↗</a>';
            } elseif (!empty($job['remote_id'])) {
                echo ' <code>' . esc_html((string) $job['remote_id']) . '</code>';
            }
            echo '</td>';
            echo '<td><small>' . esc_html((string) ($job['last_error_msg'] ?? '')) . '</small></td>';
            echo '<td>';
            if ($st === 'failed') {
                $u = wp_nonce_url(admin_url('admin-post.php?action=reals_queue_retry&job_id=' . (int) $job['id']), 'reals_q_retry_' . (int) $job['id']);
                echo '<a class="button button-small" href="' . esc_url($u) . '">Retry</a> ';
            }
            if (in_array($st, ['pending', 'queued', 'polling'], true)) {
                $u = wp_nonce_url(admin_url('admin-post.php?action=reals_queue_cancel&job_id=' . (int) $job['id']), 'reals_q_cancel_' . (int) $job['id']);
                echo '<a class="button button-small" href="' . esc_url($u) . '">' . esc_html__('Zrušit', 'reals-social') . '</a>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';

        $pages = (int) ceil($total / $per);
        if ($pages > 1) {
            echo '<div class="tablenav"><div class="tablenav-pages">';
            echo paginate_links([
                'base'    => add_query_arg('paged', '%#%'),
                'format'  => '',
                'current' => $page,
                'total'   => $pages,
            ]);
            echo '</div></div>';
        }
        echo '</div>';
    }

    public static function renderLogs(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        global $wpdb;
        $t = Schema::table('logs');
        $level = isset($_GET['level']) ? sanitize_key((string) $_GET['level']) : '';
        $q     = isset($_GET['s']) ? sanitize_text_field(wp_unslash((string) $_GET['s'])) : '';
        $page  = max(1, absint($_GET['paged'] ?? 1));
        $per   = 50;
        $offset = ($page - 1) * $per;

        $where = '1=1';
        $args  = [];
        if ($level !== '') {
            $where .= ' AND level = %s';
            $args[] = $level;
        }
        if ($q !== '') {
            $where .= ' AND message LIKE %s';
            $args[] = '%' . $wpdb->esc_like($q) . '%';
        }
        $sqlCount = "SELECT COUNT(*) FROM $t WHERE $where";
        $total = (int) ($args ? $wpdb->get_var($wpdb->prepare($sqlCount, ...$args)) : $wpdb->get_var($sqlCount));
        $sql = "SELECT * FROM $t WHERE $where ORDER BY id DESC LIMIT %d OFFSET %d";
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...array_merge($args, [$per, $offset])), ARRAY_A) ?: [];

        echo '<div class="wrap"><h1>' . esc_html__('Logy', 'reals-social') . '</h1>';
        $pruneUrl = wp_nonce_url(admin_url('admin-post.php?action=reals_logs_prune'), 'reals_logs_prune');
        echo '<p><a class="button" href="' . esc_url($pruneUrl) . '">' . esc_html__('Smazat logy starší 30 dní', 'reals-social') . '</a></p>';

        echo '<form method="get"><input type="hidden" name="post_type" value="reals"><input type="hidden" name="page" value="reals-logs">';
        echo '<select name="level"><option value="">' . esc_html__('Všechny úrovně', 'reals-social') . '</option>';
        foreach (['debug', 'info', 'warning', 'error'] as $lv) {
            echo '<option value="' . esc_attr($lv) . '"' . selected($level, $lv, false) . '>' . esc_html($lv) . '</option>';
        }
        echo '</select> ';
        echo '<input type="search" name="s" value="' . esc_attr($q) . '" placeholder="' . esc_attr__('Hledat…', 'reals-social') . '"> ';
        echo '<button class="button">' . esc_html__('Filtrovat', 'reals-social') . '</button></form>';

        echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
        echo '<th>ID</th><th>Job</th><th>Úroveň</th><th>Zpráva</th><th>Čas (UTC)</th>';
        echo '</tr></thead><tbody>';
        if ($rows === []) {
            echo '<tr><td colspan="5">' . esc_html__('Žádné logy.', 'reals-social') . '</td></tr>';
        }
        foreach ($rows as $log) {
            echo '<tr>';
            echo '<td>' . (int) $log['id'] . '</td>';
            echo '<td>' . (int) $log['job_id'] . '</td>';
            echo '<td><span class="reals-badge reals-badge-' . esc_attr((string) $log['level']) . '">' . esc_html((string) $log['level']) . '</span></td>';
            echo '<td>' . esc_html((string) $log['message']);
            if (!empty($log['api_code'])) {
                echo ' <code>' . esc_html((string) $log['api_code']) . '</code>';
            }
            echo '</td>';
            echo '<td>' . esc_html((string) $log['created_at']) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }

    public static function handleRetry(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('', 403);
        }
        $jobId = absint($_GET['job_id'] ?? 0);
        check_admin_referer('reals_q_retry_' . $jobId);
        (new Scheduler())->retryJob($jobId);
        wp_safe_redirect(admin_url('edit.php?post_type=reals&page=reals-queue'));
        exit;
    }

    public static function handleCancel(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('', 403);
        }
        $jobId = absint($_GET['job_id'] ?? 0);
        check_admin_referer('reals_q_cancel_' . $jobId);
        (new Scheduler())->cancelJob($jobId);
        wp_safe_redirect(admin_url('edit.php?post_type=reals&page=reals-queue'));
        exit;
    }

    public static function handlePrune(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('', 403);
        }
        check_admin_referer('reals_logs_prune');
        Logger::prune(30);
        wp_safe_redirect(admin_url('edit.php?post_type=reals&page=reals-logs'));
        exit;
    }
}
