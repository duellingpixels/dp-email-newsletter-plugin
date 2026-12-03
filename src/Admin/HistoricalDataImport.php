<?php

declare(strict_types=1);

namespace DpemailWP\Admin;

use DpemailWP\Api\MailerooClient;

/**
 * Historical Data Import
 *
 * Imports historical email events from Maileroo API to populate
 * analytics and engagement tracking for past campaigns.
 *
 * @since 2.0.0
 */
class HistoricalDataImport
{
    private \DpemailWP\Api\MailerooClient $maileroo_client;

    public function __construct()
    {
        $this->maileroo_client = new MailerooClient();

        // AJAX handlers
        add_action('wp_ajax_dpemail_start_import', $this->handle_start_import(...));
        add_action('wp_ajax_dpemail_import_batch', $this->handle_import_batch(...));
        add_action('wp_ajax_dpemail_get_import_stats', $this->handle_get_import_stats(...));
    }

    /**
     * Add import menu page under WordPress Tools
     */
    public function add_import_menu(): void
    {
        add_management_page(
            __('Import Email Data', 'dp-email-newsletter'),
            __('Import Email Data', 'dp-email-newsletter'),
            'manage_options',
            'dpemail-import-data',
            $this->render_import_page(...),
        );
    }

    /**
     * Enqueue import assets
     */
    public function enqueue_import_assets($hook): void
    {
        if (!str_contains((string) $hook, 'dpemail-import-data')) {
            return;
        }

        wp_enqueue_style(
            'dpemail-admin-common',
            plugin_dir_url(__FILE__) . '../../assets/css/admin-common.css',
            [],
            '1.0.0',
        );

        wp_enqueue_style(
            'dpemail-import',
            plugin_dir_url(__FILE__) . '../../assets/css/import.css',
            ['dpemail-admin-common'],
            '1.0.0',
        );

        wp_enqueue_script(
            'dpemail-import',
            plugin_dir_url(__FILE__) . '../../assets/js/import.js',
            ['jquery'],
            '1.0.0',
            true,
        );

        wp_localize_script('dpemail-import', 'dpemailImport', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('dpemail_import'),
            'strings' => [
                'starting' => __('Starting import...', 'dp-email-newsletter'),
                'importing' => __('Importing events...', 'dp-email-newsletter'),
                'complete' => __('Import complete!', 'dp-email-newsletter'),
                'error' => __('Import error:', 'dp-email-newsletter'),
            ],
        ]);
    }

    /**
     * Render import page
     */
    public function render_import_page(): void
    {
        global $wpdb;

        // Get current event count
        $events_table = $wpdb->prefix . 'dpemail_events';
        $current_count = $wpdb->get_var("SELECT COUNT(*) FROM $events_table");

        // Get date of oldest event
        $oldest_event = $wpdb->get_var("SELECT MIN(created_at) FROM $events_table");

        ?>
        <div class="wrap dpemail-container">
            <div class="dpemail-page-header">
                <h1 class="dpemail-page-title"><?php _e('Import Historical Data', 'dp-email-newsletter'); ?></h1>
            </div>

            <div class="dpemail-card">
                <div class="dpemail-card-header">
                    <h2 class="dpemail-card-title"><?php _e('Current Status', 'dp-email-newsletter'); ?></h2>
                </div>
                <div class="dpemail-card-body">
                    <div class="stats-grid">
                        <div class="stat-item">
                            <div class="stat-label"><?php _e('Events in Database', 'dp-email-newsletter'); ?></div>
                            <div class="stat-value"><?php echo dpemail_num($current_count); ?></div>
                        </div>
                        <div class="stat-item">
                            <div class="stat-label"><?php _e('Oldest Event', 'dp-email-newsletter'); ?></div>
                            <div class="stat-value"><?php echo $oldest_event ? wp_date(get_option('date_format'), strtotime((string) $oldest_event)) : __('None', 'dp-email-newsletter'); ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="dpemail-card">
                <div class="dpemail-card-header">
                    <h2 class="dpemail-card-title"><?php _e('Import Configuration', 'dp-email-newsletter'); ?></h2>
                </div>
                <div class="dpemail-card-body">
                    <form id="import-form">
                        <div class="dpemail-form-group">
                            <label for="import-range"><?php _e('Import Range', 'dp-email-newsletter'); ?></label>
                            <select id="import-range" name="range">
                                <option value="7"><?php _e('Last 7 days', 'dp-email-newsletter'); ?></option>
                                <option value="30" selected><?php _e('Last 30 days', 'dp-email-newsletter'); ?></option>
                                <option value="90"><?php _e('Last 90 days', 'dp-email-newsletter'); ?></option>
                                <option value="180"><?php _e('Last 6 months', 'dp-email-newsletter'); ?></option>
                                <option value="365"><?php _e('Last year', 'dp-email-newsletter'); ?></option>
                                <option value="all"><?php _e('All available data', 'dp-email-newsletter'); ?></option>
                            </select>
                            <p class="description"><?php _e('Select how far back to import historical events from Maileroo.', 'dp-email-newsletter'); ?></p>
                        </div>

                        <div class="dpemail-form-group">
                            <label>
                                <input type="checkbox" id="skip-duplicates" name="skip_duplicates" checked>
                                <?php _e('Skip duplicate events', 'dp-email-newsletter'); ?>
                            </label>
                            <p class="description"><?php _e('Prevent importing events that already exist in the database.', 'dp-email-newsletter'); ?></p>
                        </div>

                        <div class="dpemail-form-group">
                            <label>
                                <input type="checkbox" id="update-engagement" name="update_engagement" checked>
                                <?php _e('Update subscriber engagement scores', 'dp-email-newsletter'); ?>
                            </label>
                            <p class="description"><?php _e('Recalculate engagement scores based on imported events.', 'dp-email-newsletter'); ?></p>
                        </div>

                        <div class="dpemail-button-group">
                            <button type="submit" id="start-import-btn" class="button button-primary button-large">
                                <?php _e('Start Import', 'dp-email-newsletter'); ?>
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Import Progress -->
            <div id="import-progress" class="dpemail-card" style="display: none;">
                <div class="dpemail-card-header">
                    <h2 class="dpemail-card-title"><?php _e('Import Progress', 'dp-email-newsletter'); ?></h2>
                </div>
                <div class="dpemail-card-body">
                    <div class="progress-info">
                        <div class="progress-status" id="progress-status"><?php _e('Preparing...', 'dp-email-newsletter'); ?></div>
                        <div class="progress-bar-container">
                            <div class="progress-bar" id="progress-bar" style="width: 0%"></div>
                        </div>
                        <div class="progress-stats">
                            <span id="progress-percentage">0%</span>
                            <span id="progress-details">0 / 0 events</span>
                        </div>
                    </div>

                    <div id="import-log" class="import-log">
                        <!-- Log entries will be added here -->
                    </div>
                </div>
            </div>

            <!-- Import Results -->
            <div id="import-results" class="dpemail-card" style="display: none;">
                <div class="dpemail-card-header">
                    <h2 class="dpemail-card-title"><?php _e('Import Complete', 'dp-email-newsletter'); ?></h2>
                </div>
                <div class="dpemail-card-body">
                    <div class="results-grid">
                        <div class="result-item">
                            <div class="result-label"><?php _e('Total Events Fetched', 'dp-email-newsletter'); ?></div>
                            <div class="result-value" id="result-fetched">0</div>
                        </div>
                        <div class="result-item">
                            <div class="result-label"><?php _e('Events Imported', 'dp-email-newsletter'); ?></div>
                            <div class="result-value" id="result-imported">0</div>
                        </div>
                        <div class="result-item">
                            <div class="result-label"><?php _e('Duplicates Skipped', 'dp-email-newsletter'); ?></div>
                            <div class="result-value" id="result-skipped">0</div>
                        </div>
                        <div class="result-item">
                            <div class="result-label"><?php _e('Subscribers Updated', 'dp-email-newsletter'); ?></div>
                            <div class="result-value" id="result-updated">0</div>
                        </div>
                    </div>

                    <div class="dpemail-button-group">
                        <a href="<?php echo admin_url('admin.php?page=dpemail-analytics'); ?>" class="button button-primary">
                            <?php _e('View Analytics', 'dp-email-newsletter'); ?>
                        </a>
                        <button type="button" id="import-again-btn" class="button">
                            <?php _e('Import More Data', 'dp-email-newsletter'); ?>
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Handle start import AJAX request
     */
    public function handle_start_import(): void
    {
        check_ajax_referer('dpemail_import', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $range = sanitize_text_field($_POST['range'] ?? '30');
        $skip_duplicates = isset($_POST['skip_duplicates']) && $_POST['skip_duplicates'] === 'true';
        $update_engagement = isset($_POST['update_engagement']) && $_POST['update_engagement'] === 'true';

        // Calculate date range
        $since_date = null;
        if ($range !== 'all') {
            $days = \intval($range);
            $since_date = date('Y-m-d H:i:s', strtotime("-{$days} days"));
        }

        // Store import configuration in transient
        $config = [
            'range' => $range,
            'since_date' => $since_date,
            'skip_duplicates' => $skip_duplicates,
            'update_engagement' => $update_engagement,
            'started_at' => current_time('mysql'),
            'total_pages' => 0,
            'current_page' => 1,
            'total_fetched' => 0,
            'total_imported' => 0,
            'total_skipped' => 0,
            'subscribers_updated' => 0,
        ];

        set_transient('dpemail_import_config', $config, HOUR_IN_SECONDS);

        wp_send_json_success([
            'message' => __('Import started', 'dp-email-newsletter'),
            'config' => $config,
        ]);
    }

    /**
     * Handle import batch AJAX request
     */
    public function handle_import_batch(): void
    {
        check_ajax_referer('dpemail_import', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $page = \intval($_POST['page'] ?? 1);
        $per_page = 100; // Fetch 100 events per batch

        // Get import configuration
        $config = get_transient('dpemail_import_config');
        if (!$config) {
            wp_send_json_error(__('Import session expired', 'dp-email-newsletter'));
        }

        // Fetch events from Maileroo
        $response = $this->maileroo_client->get_email_events($per_page, $page);

        if (is_wp_error($response)) {
            wp_send_json_error($response->get_error_message());
        }

        $events = $response['data'] ?? [];
        $total_pages = $response['meta']['last_page'] ?? 1;

        // Process and import events
        $imported = 0;
        $skipped = 0;
        $subscribers_updated = [];

        global $wpdb;
        $events_table = $wpdb->prefix . 'dpemail_events';

        foreach ($events as $event) {
            // Check if event should be imported based on date range
            if ($config['since_date']) {
                $event_date = $event['created_at'] ?? null;
                if ($event_date && strtotime((string) $event_date) < strtotime((string) $config['since_date'])) {
                    continue; // Skip events outside date range
                }
            }

            // Check for duplicates if enabled
            if ($config['skip_duplicates']) {
                $exists = $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM $events_table
                     WHERE email_id = %s AND event_type = %s AND created_at = %s",
                    $event['message_id'] ?? '',
                    $event['event'] ?? '',
                    $event['created_at'] ?? current_time('mysql'),
                ));

                if ($exists > 0) {
                    $skipped++;
                    continue;
                }
            }

            // Insert event into database
            $result = $this->import_event($event);

            if ($result) {
                $imported++;

                // Track subscriber for engagement update
                if ($config['update_engagement'] && !empty($event['to'])) {
                    $subscribers_updated[$event['to']] = true;
                }
            }
        }

        // Update config
        $config['current_page'] = $page;
        $config['total_pages'] = $total_pages;
        $config['total_fetched'] += \count($events);
        $config['total_imported'] += $imported;
        $config['total_skipped'] += $skipped;
        $config['subscribers_updated'] = \count($subscribers_updated);

        set_transient('dpemail_import_config', $config, HOUR_IN_SECONDS);

        // Update subscriber engagement scores if enabled
        if ($config['update_engagement'] && $subscribers_updated !== []) {
            foreach (array_keys($subscribers_updated) as $email) {
                $this->update_subscriber_engagement($email);
            }
        }

        $has_more = $page < $total_pages;

        wp_send_json_success([
            'has_more' => $has_more,
            'next_page' => $page + 1,
            'current_page' => $page,
            'total_pages' => $total_pages,
            'batch_imported' => $imported,
            'batch_skipped' => $skipped,
            'total_imported' => $config['total_imported'],
            'total_skipped' => $config['total_skipped'],
            'total_fetched' => $config['total_fetched'],
            'subscribers_updated' => $config['subscribers_updated'],
            'percentage' => $total_pages > 0 ? round(($page / $total_pages) * 100) : 100,
        ]);
    }

    /**
     * Import a single event into the database
     */
    private function import_event($event)
    {
        global $wpdb;
        $events_table = $wpdb->prefix . 'dpemail_events';

        $data = [
            'email_id' => $event['message_id'] ?? '',
            'event_type' => $this->normalize_event_type($event['event'] ?? ''),
            'event_data' => json_encode($event),
            'recipient' => $event['to'] ?? '',
            'subject' => $event['subject'] ?? '',
            'created_at' => $event['created_at'] ?? current_time('mysql'),
            'processed_at' => current_time('mysql'),
        ];

        return $wpdb->insert($events_table, $data);
    }

    /**
     * Normalize event type
     */
    private function normalize_event_type($type): string
    {
        $type = strtolower((string) $type);

        // Normalize variations
        $type_map = [
            'open' => 'opened',
            'click' => 'clicked',
            'bounce' => 'bounced',
            'complaint' => 'complained',
            'unsubscribe' => 'unsubscribed',
        ];

        return $type_map[$type] ?? $type;
    }

    /**
     * Update subscriber engagement score
     */
    private function update_subscriber_engagement(int|string $email): void
    {
        global $wpdb;
        $subscribers_table = $wpdb->prefix . 'dpemail_subscribers';
        $events_table = $wpdb->prefix . 'dpemail_events';

        // Get subscriber
        $subscriber = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $subscribers_table WHERE email = %s",
            $email,
        ));

        if (!$subscriber) {
            return;
        }

        // Calculate engagement score based on events
        $events = $wpdb->get_results($wpdb->prepare(
            "SELECT event_type, COUNT(*) as count
             FROM $events_table
             WHERE recipient = %s
             GROUP BY event_type",
            $email,
        ));

        $score = 0;
        foreach ($events as $event) {
            switch ($event->event_type) {
                case 'opened':
                    $score += $event->count * 1;
                    break;
                case 'clicked':
                    $score += $event->count * 3;
                    break;
                case 'bounced':
                    $score -= $event->count * 2;
                    break;
                case 'unsubscribed':
                    $score -= 5;
                    break;
            }
        }

        // Get last activity date
        $last_activity = $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(created_at) FROM $events_table WHERE recipient = %s",
            $email,
        ));

        // Update subscriber
        $wpdb->update(
            $subscribers_table,
            [
                'engagement_score' => max(0, $score),
                'last_activity' => $last_activity,
            ],
            ['id' => $subscriber->id],
        );
    }

    /**
     * Get import statistics
     */
    public function handle_get_import_stats(): void
    {
        check_ajax_referer('dpemail_import', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $config = get_transient('dpemail_import_config');

        if (!$config) {
            wp_send_json_error(__('No active import', 'dp-email-newsletter'));
        }

        wp_send_json_success($config);
    }
}
