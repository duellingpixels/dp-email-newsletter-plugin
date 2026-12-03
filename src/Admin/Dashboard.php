<?php

declare(strict_types=1);

namespace DpemailWP\Admin;

use DpemailWP\Database\Schema;
use DpemailWP\Services\EmailServiceFactory;

class Dashboard
{
    private $api_client;

    public function __construct()
    {
        $this->api_client = EmailServiceFactory::create();
    }

    public function add_dashboard_widget(): void
    {
        // Only show to users who can manage options
        if (!current_user_can('manage_options')) {
            return;
        }

        // Check if admin wants to show the widget
        $admin_settings = get_option('dpemail_wp_admin_settings', []);
        if (isset($admin_settings['show_dashboard_widget']) && !$admin_settings['show_dashboard_widget']) {
            return;
        }

        wp_add_dashboard_widget(
            'dpemail_wp_dashboard_widget',
            __('Email Statistics', 'dp-email-newsletter'),
            $this->render_dashboard_widget(...),
            $this->render_dashboard_widget_config(...),
        );
    }

    public function render_dashboard_widget(): void
    {
        $api_key = get_option('dpemail_wp_api_key', '');

        if (empty($api_key)) {
            $this->render_setup_notice();
            return;
        }

        ?>
        <div class="dpemail-dashboard-widget">
            <div class="dpemail-stats-grid">
                <?php $this->render_email_stats(); ?>
            </div>

            <div class="dpemail-recent-activity">
                <h4><?php _e('Recent Activity', 'dp-email-newsletter'); ?></h4>
                <?php $this->render_recent_activity(); ?>
            </div>

            <div class="dpemail-widget-actions">
                <a href="<?php echo admin_url('admin.php?page=dpemail-wp'); ?>" class="button button-primary">
                    <?php _e('View Full Dashboard', 'dp-email-newsletter'); ?>
                </a>
                <a href="<?php echo admin_url('admin.php?page=dpemail-wp-logs'); ?>" class="button button-secondary">
                    <?php _e('Email Logs', 'dp-email-newsletter'); ?>
                </a>
            </div>
        </div>

        <style>
        .dpemail-dashboard-widget {
            margin: -12px;
            padding: 12px;
        }
        .dpemail-stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(80px, 1fr));
            gap: 10px;
            margin-bottom: 15px;
        }
        .dpemail-stat-item {
            text-align: center;
            padding: 10px;
            background: #f9f9f9;
            border-radius: 4px;
            border-left: 3px solid #0073aa;
        }
        .dpemail-stat-number {
            font-size: 18px;
            font-weight: bold;
            color: #0073aa;
            display: block;
        }
        .dpemail-stat-label {
            font-size: 11px;
            color: #666;
            text-transform: uppercase;
            margin-top: 2px;
        }
        .dpemail-recent-activity {
            margin-bottom: 15px;
        }
        .dpemail-recent-activity h4 {
            margin: 0 0 8px 0;
            font-size: 13px;
        }
        .dpemail-recent-activity ul {
            margin: 0;
            padding: 0;
            list-style: none;
        }
        .dpemail-recent-activity li {
            padding: 4px 0;
            border-bottom: 1px solid #eee;
            font-size: 12px;
        }
        .dpemail-recent-activity li:last-child {
            border-bottom: none;
        }
        .dpemail-widget-actions {
            text-align: center;
            padding-top: 10px;
            border-top: 1px solid #eee;
        }
        .dpemail-widget-actions .button {
            margin: 0 2px;
        }
        .dpemail-setup-notice {
            text-align: center;
            padding: 20px;
        }
        .dpemail-setup-notice .dashicons {
            font-size: 48px;
            color: #ccc;
            display: block;
            margin-bottom: 10px;
        }
        </style>
        <?php
    }

    public function render_dashboard_widget_config(): void
    {
        $admin_settings = get_option('dpemail_wp_admin_settings', []);
        $show_widget = $admin_settings['show_dashboard_widget'] ?? true;

        if (isset($_POST['emailit_widget_submit'])) {
            check_admin_referer('dpemail_widget_settings_save', 'dpemail_widget_settings_nonce');
            $new_settings = $admin_settings;
            $new_settings['show_dashboard_widget'] = isset($_POST['emailit_show_widget']) ? 1 : 0;
            update_option('dpemail_wp_admin_settings', $new_settings);

            echo '<div class="notice notice-success"><p>' . __('Settings saved!', 'dp-email-newsletter') . '</p></div>';
            $show_widget = $new_settings['show_dashboard_widget'];
        }

        ?>
        <form method="post">
            <?php wp_nonce_field('dpemail_widget_settings_save', 'dpemail_widget_settings_nonce'); ?>
            <p>
                <label>
                    <input type="checkbox" name="emailit_show_widget" value="1" <?php checked($show_widget, 1); ?> />
                    <?php _e('Show Email widget on dashboard', 'dp-email-newsletter'); ?>
                </label>
            </p>
            <p>
                <input type="submit" name="emailit_widget_submit" class="button button-primary" value="<?php _e('Save Settings', 'dp-email-newsletter'); ?>" />
            </p>
        </form>
        <?php
    }

    private function render_setup_notice(): void
    {
        ?>
        <div class="dpemail-setup-notice">
            <span class="dashicons dashicons-email-alt"></span>
            <h4><?php _e('Email Setup Required', 'dp-email-newsletter'); ?></h4>
            <p><?php _e('Configure your API key to start tracking email statistics.', 'dp-email-newsletter'); ?></p>
            <a href="<?php echo admin_url('admin.php?page=dpemail-wp-settings'); ?>" class="button button-primary">
                <?php _e('Configure Now', 'dp-email-newsletter'); ?>
            </a>
        </div>
        <?php
    }

    private function render_email_stats(): void
    {
        global $wpdb;
        $events_table = \DpemailWP\Database\TableResolver::get('events');

        // Check if table exists
        if ($wpdb->get_var("SHOW TABLES LIKE '$events_table'") !== $events_table) {
            echo '<div class="dpemail-stat-item">';
            echo '<span class="dpemail-stat-number">—</span>';
            echo '<span class="dpemail-stat-label">' . __('No Data', 'dp-email-newsletter') . '</span>';
            echo '</div>';
            return;
        }

        // Get stats for different time periods
        $stats = $this->get_email_statistics();

        ?>
        <div class="dpemail-stat-item">
            <span class="dpemail-stat-number"><?php echo dpemail_num($stats['today']['sent']); ?></span>
            <span class="dpemail-stat-label"><?php _e('Today', 'dp-email-newsletter'); ?></span>
        </div>

        <div class="dpemail-stat-item">
            <span class="dpemail-stat-number"><?php echo dpemail_num($stats['week']['sent']); ?></span>
            <span class="dpemail-stat-label"><?php _e('This Week', 'dp-email-newsletter'); ?></span>
        </div>

        <div class="dpemail-stat-item">
            <span class="dpemail-stat-number"><?php echo dpemail_num($stats['month']['sent']); ?></span>
            <span class="dpemail-stat-label"><?php _e('This Month', 'dp-email-newsletter'); ?></span>
        </div>

        <div class="dpemail-stat-item">
            <span class="dpemail-stat-number"><?php echo $stats['today']['opened'] > 0 ? round(($stats['today']['opened'] / max(1, $stats['today']['sent'])) * 100) . '%' : '—'; ?></span>
            <span class="dpemail-stat-label"><?php _e('Open Rate', 'dp-email-newsletter'); ?></span>
        </div>
        <?php
    }

    private function render_recent_activity(): void
    {
        // Cache recent activity to avoid queries on every dashboard load
        $cache_key = 'dpemail_dashboard_recent_activity_' . date('Y-m-d-H-i');
        $recent_events = wp_cache_get($cache_key, 'dpemail');

        if (false === $recent_events) {
            global $wpdb;
            $events_table = \DpemailWP\Database\TableResolver::get('events');

            $recent_events = $wpdb->get_results(
                "SELECT event_type, recipient, subject, created_at
                FROM $events_table
                WHERE event_type IN ('sent', 'delivered', 'opened', 'clicked', 'bounced')
                ORDER BY created_at DESC
                LIMIT 5",
            );

            // Cache for 10 minutes
            wp_cache_set($cache_key, $recent_events, 'dpemail', 600);
        }

        if (empty($recent_events)) {
            echo '<p style="color: #666; font-style: italic; margin: 0;">' . __('No recent activity.', 'dp-email-newsletter') . '</p>';
            return;
        }

        echo '<ul>';
        foreach ($recent_events as $event) {
            $time_diff = human_time_diff(strtotime($event->created_at));
            $event_icon = $this->get_event_icon($event->event_type);

            echo '<li>';
            echo '<span style="color: #666;">' . $event_icon . '</span> ';
            echo '<strong>' . ucfirst($event->event_type) . ':</strong> ';
            echo wp_trim_words($event->subject, 6, '...') . ' ';
            echo '<span style="color: #999;">(' . $time_diff . ' ago)</span>';
            echo '</li>';
        }
        echo '</ul>';
    }

    private function get_email_statistics()
    {
        // Use caching to avoid expensive queries on every dashboard load
        $cache_key = 'dpemail_dashboard_stats_' . date('Y-m-d-H');
        $stats = wp_cache_get($cache_key, 'dpemail');

        if (false !== $stats) {
            return $stats;
        }

        global $wpdb;
        $events_table = \DpemailWP\Database\TableResolver::get('events');

        $stats = [
            'today' => ['sent' => 0, 'delivered' => 0, 'opened' => 0, 'clicked' => 0, 'bounced' => 0],
            'week' => ['sent' => 0, 'delivered' => 0, 'opened' => 0, 'clicked' => 0, 'bounced' => 0],
            'month' => ['sent' => 0, 'delivered' => 0, 'opened' => 0, 'clicked' => 0, 'bounced' => 0],
        ];

        // Use a single optimized query instead of multiple queries
        $results = $wpdb->get_results(
            "SELECT
                event_type,
                SUM(CASE WHEN DATE(created_at) = CURDATE() THEN 1 ELSE 0 END) as today_count,
                SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN 1 ELSE 0 END) as week_count,
                SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN 1 ELSE 0 END) as month_count
            FROM $events_table
            WHERE event_type IN ('sent', 'delivered', 'opened', 'clicked', 'bounced')
            AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
            GROUP BY event_type",
        );

        foreach ($results as $result) {
            $stats['today'][$result->event_type] = \intval($result->today_count);
            $stats['week'][$result->event_type] = \intval($result->week_count);
            $stats['month'][$result->event_type] = \intval($result->month_count);
        }

        // Cache for 1 hour
        wp_cache_set($cache_key, $stats, 'dpemail', 3600);

        return $stats;
    }

    private function get_event_icon($event_type): string
    {
        $icons = [
            'sent' => '📤',
            'delivered' => '✅',
            'opened' => '👁️',
            'clicked' => '👆',
            'bounced' => '❌',
            'complained' => '⚠️',
        ];

        return $icons[$event_type] ?? '📧';
    }

    /**
     * Get health status for dashboard
     * @return mixed[]
     */
    public function get_dashboard_health_status(): array
    {
        $schema = new Schema();
        $health = $schema->get_health_status();

        // Check API connection
        $api_key = get_option('dpemail_wp_api_key', '');
        if (!empty($api_key)) {
            $connection_test = $this->api_client->test_connection();
            if (!$connection_test['success']) {
                $health['status'] = 'critical';
                $health['issues'][] = 'API connection failed: ' . $connection_test['message'];
            }
        }

        return $health;
    }

    /**
     * AJAX handler for refreshing dashboard widget
     */
    public function refresh_dashboard_widget(): void
    {
        check_ajax_referer('emailit_dashboard_refresh', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        ob_start();
        $this->render_dashboard_widget();
        $widget_html = ob_get_clean();

        wp_send_json_success([
            'widget_html' => $widget_html,
            'timestamp' => current_time('mysql'),
        ]);
    }
}
