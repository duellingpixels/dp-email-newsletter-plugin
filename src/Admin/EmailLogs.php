<?php

declare(strict_types=1);

namespace DpemailWP\Admin;

use DpemailWP\Utils\Logger;

class EmailLogs
{
    public function __construct()
    {
        add_action('wp_ajax_dpemail_get_log_details', $this->ajax_get_log_details(...));
        add_action('wp_ajax_dpemail_clear_errors', $this->ajax_clear_errors(...));
    }

    /**
     * Add Email Logs to WordPress Tools menu
     */
    public function add_logs_menu(): void
    {
        add_management_page(
            __('Email Logs', 'dp-email-newsletter'),
            __('Email Logs', 'dp-email-newsletter'),
            'manage_options',
            'dpemail-wp-logs',
            $this->render_page(...),
        );
    }

    public function render_page(): void
    {
        $current_tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'logs';

        ?>
        <div class="wrap">
            <h1><?php _e('Dpemail Email Logs', 'dp-email-newsletter'); ?></h1>

            <nav class="nav-tab-wrapper">
                <a href="<?php echo admin_url('admin.php?page=dpemail-wp-logs&tab=logs'); ?>"
                   class="nav-tab <?php echo $current_tab === 'logs' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('Email Logs', 'dp-email-newsletter'); ?>
                </a>
                <a href="<?php echo admin_url('admin.php?page=dpemail-wp-logs&tab=analytics'); ?>"
                   class="nav-tab <?php echo $current_tab === 'analytics' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('Analytics', 'dp-email-newsletter'); ?>
                </a>
                <a href="<?php echo admin_url('admin.php?page=dpemail-wp-logs&tab=errors'); ?>"
                   class="nav-tab <?php echo $current_tab === 'errors' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('Error Logs', 'dp-email-newsletter'); ?>
                </a>
            </nav>

            <div class="tab-content">
                <?php
                match ($current_tab) {
                    'analytics' => $this->render_analytics_tab(),
                    'errors' => $this->render_errors_tab(),
                    default => $this->render_logs_tab(),
                };
        ?>
            </div>
        </div>
        <?php
    }

    private function render_logs_tab(): void
    {
        // Handle bulk actions
        $bulk_action = isset($_POST['action']) ? sanitize_key(wp_unslash($_POST['action'])) : '';
        if ($bulk_action === 'bulk_delete' && !empty($_POST['bulk_ids'])) {
            check_admin_referer('dpemail_bulk_action');
            $bulk_ids = array_map('intval', (array) wp_unslash($_POST['bulk_ids']));
            $deleted = $this->bulk_delete_logs($bulk_ids);
            echo '<div class="notice notice-success"><p>' . \sprintf(__('%d email logs deleted.', 'dp-email-newsletter'), $deleted) . '</p></div>';
        }

        // Get filter parameters
        $per_page = 20;
        $current_page = isset($_GET['paged']) ? max(1, (int) sanitize_text_field(wp_unslash($_GET['paged']))) : 1;
        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $event_type = isset($_GET['event_type']) ? sanitize_key(wp_unslash($_GET['event_type'])) : '';
        $date_from = isset($_GET['date_from']) ? sanitize_text_field(wp_unslash($_GET['date_from'])) : '';
        $date_to = isset($_GET['date_to']) ? sanitize_text_field(wp_unslash($_GET['date_to'])) : '';

        $logs = $this->get_email_logs($current_page, $per_page, $search, $event_type, $date_from, $date_to);
        $total_items = $this->get_total_logs_count($search, $event_type, $date_from, $date_to);
        $total_pages = ceil($total_items / $per_page);

        ?>
        <div class="dpemail-logs-header" style="margin: 20px 0;">
            <form method="get" class="dpemail-logs-filter">
                <input type="hidden" name="page" value="dpemail-wp-logs" />
                <input type="hidden" name="tab" value="logs" />

                <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                    <input type="search" name="s" value="<?php echo esc_attr($search); ?>"
                           placeholder="<?php _e('Search emails...', 'dp-email-newsletter'); ?>" />

                    <select name="event_type">
                        <option value=""><?php _e('All Event Types', 'dp-email-newsletter'); ?></option>
                        <option value="sent" <?php selected($event_type, 'sent'); ?>><?php _e('Sent', 'dp-email-newsletter'); ?></option>
                        <option value="delivered" <?php selected($event_type, 'delivered'); ?>><?php _e('Delivered', 'dp-email-newsletter'); ?></option>
                        <option value="opened" <?php selected($event_type, 'opened'); ?>><?php _e('Opened', 'dp-email-newsletter'); ?></option>
                        <option value="clicked" <?php selected($event_type, 'clicked'); ?>><?php _e('Clicked', 'dp-email-newsletter'); ?></option>
                        <option value="bounced" <?php selected($event_type, 'bounced'); ?>><?php _e('Bounced', 'dp-email-newsletter'); ?></option>
                    </select>

                    <input type="date" name="date_from" value="<?php echo esc_attr($date_from); ?>"
                           placeholder="<?php _e('From date', 'dp-email-newsletter'); ?>" />

                    <input type="date" name="date_to" value="<?php echo esc_attr($date_to); ?>"
                           placeholder="<?php _e('To date', 'dp-email-newsletter'); ?>" />

                    <input type="submit" class="button" value="<?php _e('Filter', 'dp-email-newsletter'); ?>" />

                    <?php if ($search || $event_type || $date_from || $date_to): ?>
                        <a href="<?php echo admin_url('admin.php?page=dpemail-wp-logs&tab=logs'); ?>" class="button">
                            <?php _e('Clear Filters', 'dp-email-newsletter'); ?>
                        </a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <form method="post">
            <?php wp_nonce_field('dpemail_bulk_action'); ?>

            <div class="tablenav top">
                <div class="alignleft actions bulkactions">
                    <select name="action">
                        <option value="-1"><?php _e('Bulk Actions', 'dp-email-newsletter'); ?></option>
                        <option value="bulk_delete"><?php _e('Delete', 'dp-email-newsletter'); ?></option>
                    </select>
                    <input type="submit" class="button action" value="<?php _e('Apply', 'dp-email-newsletter'); ?>" />
                </div>

                <div class="tablenav-pages">
                    <span class="displaying-num">
                        <?php printf(__('%s items', 'dp-email-newsletter'), dpemail_num($total_items)); ?>
                    </span>
                    <?php if ($total_pages > 1): ?>
                        <?php echo paginate_links([
                            'base' => add_query_arg('paged', '%#%'),
                            'format' => '',
                            'prev_text' => '&laquo;',
                            'next_text' => '&raquo;',
                            'total' => $total_pages,
                            'current' => $current_page,
                        ]); ?>
                    <?php endif; ?>
                </div>
            </div>

            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <td id="cb" class="manage-column column-cb check-column">
                            <input id="cb-select-all-1" type="checkbox" />
                        </td>
                        <th scope="col"><?php _e('Event', 'dp-email-newsletter'); ?></th>
                        <th scope="col"><?php _e('Email ID', 'dp-email-newsletter'); ?></th>
                        <th scope="col"><?php _e('Recipient', 'dp-email-newsletter'); ?></th>
                        <th scope="col"><?php _e('Subject', 'dp-email-newsletter'); ?></th>
                        <th scope="col"><?php _e('Date', 'dp-email-newsletter'); ?></th>
                        <th scope="col"><?php _e('Actions', 'dp-email-newsletter'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($logs)): ?>
                        <tr class="no-items">
                            <td class="colspanchange" colspan="7">
                                <?php _e('No email logs found.', 'dp-email-newsletter'); ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($logs as $log): ?>
                            <tr>
                                <th scope="row" class="check-column">
                                    <input id="cb-select-<?php echo $log->id; ?>" type="checkbox"
                                           name="bulk_ids[]" value="<?php echo $log->id; ?>" />
                                </th>
                                <td>
                                    <span class="dpemail-event-badge dpemail-event-<?php echo esc_attr($log->event_type); ?>">
                                        <?php echo esc_html(ucfirst($log->event_type)); ?>
                                    </span>
                                </td>
                                <td>
                                    <code><?php echo esc_html($log->email_id); ?></code>
                                </td>
                                <td><?php echo esc_html($log->recipient); ?></td>
                                <td>
                                    <strong><?php echo esc_html(wp_trim_words($log->subject, 8)); ?></strong>
                                </td>
                                <td>
                                    <abbr title="<?php echo esc_attr($log->created_at); ?>">
                                        <?php echo human_time_diff(strtotime($log->created_at)); ?> ago
                                    </abbr>
                                </td>
                                <td>
                                    <button type="button" class="button button-small dpemail-view-details"
                                            data-log-id="<?php echo $log->id; ?>">
                                        <?php _e('View Details', 'dp-email-newsletter'); ?>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </form>

        <style>
        .dpemail-event-badge {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 3px;
            font-size: 11px;
            font-weight: bold;
            text-transform: uppercase;
        }
        .dpemail-event-sent { background: #e3f2fd; color: #1976d2; }
        .dpemail-event-delivered { background: #e8f5e8; color: #388e3c; }
        .dpemail-event-opened { background: #fff3e0; color: #f57c00; }
        .dpemail-event-clicked { background: #f3e5f5; color: #7b1fa2; }
        .dpemail-event-bounced { background: #ffebee; color: #d32f2f; }
        .dpemail-event-complained { background: #ffebee; color: #d32f2f; }
        </style>

        <script>
        jQuery(document).ready(function($) {
            $('#cb-select-all-1').change(function() {
                $('input[name="bulk_ids[]"]').prop('checked', this.checked);
            });

            $('.dpemail-view-details').click(function() {
                var logId = $(this).data('log-id');

                $.post(ajaxurl, {
                    action: 'dpemail_get_log_details',
                    log_id: logId,
                    _ajax_nonce: '<?php echo wp_create_nonce('dpemail_log_details'); ?>'
                }, function(response) {
                    if (response.success) {
                        var details = response.data;
                        var content = '<h3>Email Log Details</h3>';
                        content += '<table class="widefat">';
                        content += '<tr><td><strong>Email ID:</strong></td><td>' + details.email_id + '</td></tr>';
                        content += '<tr><td><strong>Event Type:</strong></td><td>' + details.event_type + '</td></tr>';
                        content += '<tr><td><strong>Recipient:</strong></td><td>' + details.recipient + '</td></tr>';
                        content += '<tr><td><strong>Subject:</strong></td><td>' + details.subject + '</td></tr>';
                        content += '<tr><td><strong>Created:</strong></td><td>' + details.created_at + '</td></tr>';
                        if (details.event_data) {
                            content += '<tr><td><strong>Event Data:</strong></td><td><pre>' + details.event_data + '</pre></td></tr>';
                        }
                        content += '</table>';

                        // Show in modal (simplified version)
                        alert(content.replace(/<[^>]*>/g, '\n'));
                    }
                });
            });
        });
        </script>
        <?php
    }

    /**
     * AJAX: Return details for a single email log
     */
    public function ajax_get_log_details(): void
    {
        check_ajax_referer('dpemail_log_details');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $log_id = isset($_POST['log_id']) ? \intval($_POST['log_id']) : 0;
        if ($log_id <= 0) {
            wp_send_json_error(__('Invalid log ID', 'dp-email-newsletter'));
        }

        global $wpdb;
        $events_table = \DpemailWP\Database\TableResolver::get('events');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $events_table WHERE id = %d", $log_id), ARRAY_A);
        if (!$row) {
            wp_send_json_error(__('Log not found', 'dp-email-newsletter'));
        }

        // Pretty-print event_data if JSON
        $event_data = $row['event_data'];
        $decoded = json_decode((string) $event_data, true);
        if (json_last_error() === JSON_ERROR_NONE && \is_array($decoded)) {
            $row['event_data'] = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }

        wp_send_json_success($row);
    }

    /**
     * AJAX: Clear all error logs
     */
    public function ajax_clear_errors(): void
    {
        check_ajax_referer('dpemail_clear_errors', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        global $wpdb;
        $events_table = \DpemailWP\Database\TableResolver::get('events');

        // Delete all system_error events
        $deleted = $wpdb->query(
            "DELETE FROM $events_table WHERE event_type = 'system_error'",
        );

        if ($deleted !== false) {
            wp_send_json_success([
                'message' => \sprintf(__('%d error logs cleared.', 'dp-email-newsletter'), $deleted),
            ]);
        } else {
            wp_send_json_error(__('Failed to clear error logs.', 'dp-email-newsletter'));
        }
    }

    private function render_analytics_tab(): void
    {
        $date_range = isset($_GET['range']) ? sanitize_text_field(wp_unslash($_GET['range'])) : '7';
        $stats = $this->get_analytics_data($date_range);

        ?>
        <div class="dpemail-analytics" style="margin: 20px 0;">
            <div class="dpemail-analytics-header">
                <form method="get" style="margin-bottom: 20px;">
                    <input type="hidden" name="page" value="dpemail-wp-logs" />
                    <input type="hidden" name="tab" value="analytics" />

                    <label for="range"><?php _e('Date Range:', 'dp-email-newsletter'); ?></label>
                    <select name="range" id="range" onchange="this.form.submit()">
                        <option value="7" <?php selected($date_range, '7'); ?>><?php _e('Last 7 days', 'dp-email-newsletter'); ?></option>
                        <option value="30" <?php selected($date_range, '30'); ?>><?php _e('Last 30 days', 'dp-email-newsletter'); ?></option>
                        <option value="90" <?php selected($date_range, '90'); ?>><?php _e('Last 90 days', 'dp-email-newsletter'); ?></option>
                    </select>
                </form>
            </div>

            <div class="dpemail-stats-overview" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin-bottom: 30px;">
                <div class="dpemail-stat-card">
                    <h3><?php _e('Total Sent', 'dp-email-newsletter'); ?></h3>
                    <div class="stat-number"><?php echo dpemail_num($stats['total_sent']); ?></div>
                </div>

                <div class="dpemail-stat-card">
                    <h3><?php _e('Delivery Rate', 'dp-email-newsletter'); ?></h3>
                    <div class="stat-number">
                        <?php echo $stats['total_sent'] > 0 ? round(($stats['total_delivered'] / $stats['total_sent']) * 100, 1) . '%' : '—'; ?>
                    </div>
                </div>

                <div class="dpemail-stat-card">
                    <h3><?php _e('Open Rate', 'dp-email-newsletter'); ?></h3>
                    <div class="stat-number">
                        <?php echo $stats['total_sent'] > 0 ? round(($stats['total_opened'] / $stats['total_sent']) * 100, 1) . '%' : '—'; ?>
                    </div>
                </div>

                <div class="dpemail-stat-card">
                    <h3><?php _e('Click Rate', 'dp-email-newsletter'); ?></h3>
                    <div class="stat-number">
                        <?php echo $stats['total_sent'] > 0 ? round(($stats['total_clicked'] / $stats['total_sent']) * 100, 1) . '%' : '—'; ?>
                    </div>
                </div>

                <div class="dpemail-stat-card">
                    <h3><?php _e('Bounce Rate', 'dp-email-newsletter'); ?></h3>
                    <div class="stat-number">
                        <?php echo $stats['total_sent'] > 0 ? round(($stats['total_bounced'] / $stats['total_sent']) * 100, 1) . '%' : '—'; ?>
                    </div>
                </div>
            </div>

            <div class="dpemail-daily-chart">
                <h3><?php _e('Daily Email Activity', 'dp-email-newsletter'); ?></h3>
                <div class="chart-container" style="background: white; padding: 20px; border: 1px solid #ddd; border-radius: 4px;">
                    <?php $this->render_daily_chart($stats['daily_stats']); ?>
                </div>
            </div>
        </div>

        <style>
        .dpemail-stat-card {
            background: white;
            padding: 20px;
            border-radius: 8px;
            border: 1px solid #ddd;
            text-align: center;
        }
        .dpemail-stat-card h3 {
            margin: 0 0 10px 0;
            color: #666;
            font-size: 14px;
            font-weight: normal;
        }
        .dpemail-stat-card .stat-number {
            font-size: 28px;
            font-weight: bold;
            color: #0073aa;
        }
        .chart-bar {
            display: inline-block;
            background: #0073aa;
            margin: 1px;
            min-height: 2px;
            vertical-align: bottom;
        }
        </style>
        <?php
    }

    private function render_errors_tab(): void
    {
        $error_logs = Logger::get_recent_errors(50);

        ?>
        <div class="dpemail-error-logs" style="margin: 20px 0;">
            <div class="dpemail-error-actions" style="margin-bottom: 20px;">
                <button type="button" id="dpemail-clear-errors" class="button button-secondary">
                    <?php _e('Clear Error Log', 'dp-email-newsletter'); ?>
                </button>
            </div>

            <?php if (empty($error_logs)): ?>
                <div class="notice notice-success">
                    <p><?php _e('No errors found. Your Dpemail plugin is running smoothly!', 'dp-email-newsletter'); ?></p>
                </div>
            <?php else: ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th scope="col"><?php _e('Date', 'dp-email-newsletter'); ?></th>
                            <th scope="col"><?php _e('Error Type', 'dp-email-newsletter'); ?></th>
                            <th scope="col"><?php _e('Message', 'dp-email-newsletter'); ?></th>
                            <th scope="col"><?php _e('Details', 'dp-email-newsletter'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($error_logs as $error): ?>
                            <?php $error_data = json_decode($error->event_data, true); ?>
                            <tr>
                                <td>
                                    <abbr title="<?php echo esc_attr($error->created_at); ?>">
                                        <?php echo human_time_diff(strtotime($error->created_at)); ?> ago
                                    </abbr>
                                </td>
                                <td>
                                    <span class="dpemail-error-level">
                                        <?php echo esc_html($error_data['level'] ?? 'error'); ?>
                                    </span>
                                </td>
                                <td>
                                    <strong><?php echo esc_html($error_data['message'] ?? $error->subject); ?></strong>
                                </td>
                                <td>
                                    <?php if (!empty($error_data['context'])): ?>
                                        <details>
                                            <summary><?php _e('View Context', 'dp-email-newsletter'); ?></summary>
                                            <pre style="font-size: 11px; background: #f9f9f9; padding: 10px; max-height: 200px; overflow: auto;">
                                                <?php echo esc_html(json_encode($error_data['context'], JSON_PRETTY_PRINT)); ?>
                                            </pre>
                                        </details>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <script>
        jQuery(document).ready(function($) {
            $('#dpemail-clear-errors').click(function() {
                if (!confirm('<?php _e('Are you sure you want to clear all error logs?', 'dp-email-newsletter'); ?>')) {
                    return;
                }

                $.post(ajaxurl, {
                    action: 'dpemail_clear_errors',
                    nonce: '<?php echo wp_create_nonce('dpemail_clear_errors'); ?>'
                }, function(response) {
                    if (response.success) {
                        location.reload();
                    } else {
                        alert('Failed to clear errors: ' + response.data);
                    }
                });
            });
        });
        </script>
        <?php
    }

    private function get_email_logs($page, int $per_page, $search = '', $event_type = '', $date_from = '', $date_to = '')
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');
        $offset = ($page - 1) * $per_page;

        $where_clauses = ["event_type != 'system_error'"];
        $where_values = [];

        if ($search) {
            $where_clauses[] = '(recipient LIKE %s OR subject LIKE %s OR email_id LIKE %s)';
            $search_term = '%' . $wpdb->esc_like($search) . '%';
            $where_values[] = $search_term;
            $where_values[] = $search_term;
            $where_values[] = $search_term;
        }

        if ($event_type) {
            $where_clauses[] = 'event_type = %s';
            $where_values[] = $event_type;
        }

        if ($date_from) {
            $where_clauses[] = 'DATE(created_at) >= %s';
            $where_values[] = $date_from;
        }

        if ($date_to) {
            $where_clauses[] = 'DATE(created_at) <= %s';
            $where_values[] = $date_to;
        }

        $where_sql = implode(' AND ', $where_clauses);

        // Filter to only show events for newsletters sent via this plugin by joining with sent events
        // Note: The WHERE clause uses unqualified column names, which will be ambiguous.
        // We need to qualify them for the joined table
        $where_sql = str_replace(
            ['event_type', 'recipient', 'subject', 'email_id', 'created_at'],
            ['e.event_type', 'e.recipient', 'e.subject', 'e.email_id', 'e.created_at'],
            $where_sql,
        );

        $query = "
            SELECT e.* FROM $events_table e
            INNER JOIN $events_table sent
                ON e.email_id = sent.email_id
                AND sent.event_type = 'sent'
            WHERE $where_sql
            ORDER BY e.created_at DESC
            LIMIT %d OFFSET %d
        ";

        $where_values[] = $per_page;
        $where_values[] = $offset;

        return $wpdb->get_results($wpdb->prepare($query, $where_values));
    }

    private function get_total_logs_count($search = '', $event_type = '', $date_from = '', $date_to = '')
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');

        $where_clauses = ["event_type != 'system_error'"];
        $where_values = [];

        if ($search) {
            $where_clauses[] = '(recipient LIKE %s OR subject LIKE %s OR email_id LIKE %s)';
            $search_term = '%' . $wpdb->esc_like($search) . '%';
            $where_values[] = $search_term;
            $where_values[] = $search_term;
            $where_values[] = $search_term;
        }

        if ($event_type) {
            $where_clauses[] = 'event_type = %s';
            $where_values[] = $event_type;
        }

        if ($date_from) {
            $where_clauses[] = 'DATE(created_at) >= %s';
            $where_values[] = $date_from;
        }

        if ($date_to) {
            $where_clauses[] = 'DATE(created_at) <= %s';
            $where_values[] = $date_to;
        }

        $where_sql = implode(' AND ', $where_clauses);

        // Filter to only show events for newsletters sent via this plugin
        // Qualify column names for the joined table
        $where_sql = str_replace(
            ['event_type', 'recipient', 'subject', 'email_id', 'created_at'],
            ['e.event_type', 'e.recipient', 'e.subject', 'e.email_id', 'e.created_at'],
            $where_sql,
        );

        $query = "
            SELECT COUNT(*) FROM $events_table e
            INNER JOIN $events_table sent
                ON e.email_id = sent.email_id
                AND sent.event_type = 'sent'
            WHERE $where_sql
        ";

        return $wpdb->get_var($wpdb->prepare($query, $where_values));
    }

    private function get_analytics_data($days)
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');

        // Get total counts
        $stats = $wpdb->get_row($wpdb->prepare(
            "SELECT
                SUM(CASE WHEN event_type = 'sent' THEN 1 ELSE 0 END) as total_sent,
                SUM(CASE WHEN event_type = 'delivered' THEN 1 ELSE 0 END) as total_delivered,
                SUM(CASE WHEN event_type = 'opened' THEN 1 ELSE 0 END) as total_opened,
                SUM(CASE WHEN event_type = 'clicked' THEN 1 ELSE 0 END) as total_clicked,
                SUM(CASE WHEN event_type = 'bounced' THEN 1 ELSE 0 END) as total_bounced
            FROM $events_table
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)",
            $days,
        ), ARRAY_A);

        // Get daily stats
        $daily_stats = $wpdb->get_results($wpdb->prepare(
            "SELECT
                DATE(created_at) as date,
                event_type,
                COUNT(*) as count
            FROM $events_table
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)
            AND event_type IN ('sent', 'delivered', 'opened', 'clicked', 'bounced')
            GROUP BY DATE(created_at), event_type
            ORDER BY date DESC",
            $days,
        ));

        $stats['daily_stats'] = $daily_stats;

        return $stats;
    }

    private function render_daily_chart($daily_stats): void
    {
        if (empty($daily_stats)) {
            echo '<p>' . __('No data available for the selected period.', 'dp-email-newsletter') . '</p>';
            return;
        }

        // Organize data by date
        $dates = [];
        foreach ($daily_stats as $stat) {
            if (!isset($dates[$stat->date])) {
                $dates[$stat->date] = [];
            }
            $dates[$stat->date][$stat->event_type] = $stat->count;
        }

        // Simple ASCII chart
        echo '<div style="font-family: monospace; font-size: 12px;">';

        $max_value = 0;
        foreach ($dates as $date_data) {
            $max_value = max($max_value, array_sum($date_data));
        }

        if ($max_value > 0) {
            foreach ($dates as $date => $data) {
                $total = array_sum($data);
                $bar_width = ($total / $max_value) * 300; // 300px max width

                echo '<div style="margin: 5px 0;">';
                echo '<span style="display: inline-block; width: 100px;">' . $date . '</span>';
                echo '<span style="display: inline-block; width: ' . $bar_width . 'px; height: 15px; background: #0073aa; margin-right: 10px;"></span>';
                echo '<span>' . $total . ' emails</span>';
                echo '</div>';
            }
        }

        echo '</div>';
    }

    private function bulk_delete_logs($ids)
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');
        $ids = array_map('intval', $ids);
        $placeholders = implode(',', array_fill(0, \count($ids), '%d'));

        return $wpdb->query($wpdb->prepare(
            "DELETE FROM $events_table WHERE id IN ($placeholders)",
            $ids,
        ));
    }
}
