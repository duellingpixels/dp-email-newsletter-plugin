<?php

declare(strict_types=1);

namespace DpemailWP\Analytics;

class Dashboard
{
    private \DpemailWP\Analytics\EngagementTracker $engagement_tracker;

    public function __construct()
    {
        $this->engagement_tracker = new EngagementTracker();

        // AJAX endpoints for dashboard data
        add_action('wp_ajax_dpemail_get_dashboard_data', $this->get_dashboard_data(...));
        add_action('wp_ajax_dpemail_get_campaign_analytics', $this->get_campaign_analytics(...));
        add_action('wp_ajax_dpemail_get_subscriber_analytics', $this->get_subscriber_analytics(...));
        add_action('wp_ajax_dpemail_export_analytics', $this->export_analytics(...));

        // REST API endpoints
        add_action('rest_api_init', $this->register_rest_routes(...));
    }

    /**
     * Convert a CSV field list into one RFC4180-compatible line.
     *
     * @param array<int, scalar|null> $fields
     */
    private function to_csv_line(array $fields): string
    {
        $escaped = array_map(
            static function ($value): string {
                $string_value = (string) ($value ?? '');
                $string_value = str_replace('"', '""', $string_value);
                return '"' . $string_value . '"';
            },
            $fields,
        );

        return implode(',', $escaped) . "\r\n";
    }

    /**
     * Add analytics menu to admin
     */
    public function add_analytics_menu(): void
    {
        add_submenu_page(
            'dp-email-newsletter',
            'Analytics Dashboard',
            'Analytics',
            'manage_options',
            'dpemail-analytics',
            $this->render_analytics_dashboard(...),
        );

        add_submenu_page(
            'dp-email-newsletter',
            'Campaign Reports',
            'Campaign Reports',
            'manage_options',
            'dpemail-campaign-reports',
            $this->render_campaign_reports(...),
        );

        add_submenu_page(
            'dp-email-newsletter',
            'Subscriber Analytics',
            'Subscriber Analytics',
            'manage_options',
            'dpemail-subscriber-analytics',
            $this->render_subscriber_analytics(...),
        );
    }

    /**
     * Enqueue analytics assets
     */
    public function enqueue_analytics_assets($hook): void
    {
        if (!str_contains((string) $hook, 'dpemail-analytics') &&
            !str_contains((string) $hook, 'dpemail-campaign-reports') &&
            !str_contains((string) $hook, 'dpemail-subscriber-analytics')) {
            return;
        }

        // Chart.js for visualizations
        wp_enqueue_script(
            'chartjs',
            plugins_url('assets/vendor/chart.min.js', \dirname(__DIR__)),
            [],
            '3.9.1',
            true,
        );

        // Moment.js for date handling (must load before daterangepicker)
        wp_enqueue_script(
            'moment',
            plugins_url('assets/vendor/moment.min.js', \dirname(__DIR__)),
            [],
            '2.29.4',
            true,
        );

        // Date range picker
        wp_enqueue_script(
            'daterangepicker',
            plugins_url('assets/vendor/daterangepicker.min.js', \dirname(__DIR__)),
            ['jquery', 'moment'],
            '3.1.0',
            true,
        );

        wp_enqueue_style(
            'daterangepicker',
            plugins_url('assets/vendor/daterangepicker.css', \dirname(__DIR__)),
            [],
            '3.1.0',
        );

        // Custom analytics scripts
        wp_enqueue_script(
            'dpemail-analytics',
            plugin_dir_url(__FILE__) . '../../assets/js/analytics.js',
            ['jquery', 'chartjs', 'daterangepicker', 'moment'],
            '1.0.1',
            true,
        );

        wp_enqueue_style(
            'dpemail-admin-common',
            plugin_dir_url(__FILE__) . '../../assets/css/admin-common.css',
            [],
            '1.0.0',
        );

        wp_enqueue_style(
            'dpemail-analytics',
            plugin_dir_url(__FILE__) . '../../assets/css/analytics.css',
            ['dpemail-admin-common'],
            '1.0.1',
        );

        // Localize script with AJAX data
        wp_localize_script('dpemail-analytics', 'dpemailAnalytics', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('dpemail_analytics'),
            'restUrl' => rest_url('dpemail/v1/'),
            'restNonce' => wp_create_nonce('wp_rest'),
        ]);
    }

    /**
     * Render analytics dashboard
     */
    public function render_analytics_dashboard(): void
    {
        $cached_data = $this->engagement_tracker->get_cached_analytics();

        if (!$cached_data) {
            $cached_data = [
                'last_30_days' => $this->engagement_tracker->get_engagement_metrics(30),
                'last_7_days' => $this->engagement_tracker->get_engagement_metrics(7),
                'trending' => $this->engagement_tracker->get_trending_metrics(7),
            ];
        }

        ?>
        <div class="wrap">
            <div class="dpemail-container">
                <div class="dpemail-page-header">
                    <h1 class="dpemail-page-title">DpemailWP Analytics Dashboard</h1>
                </div>

                <!-- Date Range Selector -->
                <div class="dpemail-date-controls">
                    <label for="daterange">Date Range:</label>
                    <input type="text" id="daterange" name="daterange" value="" />
                    <div class="dpemail-button-group">
                        <button type="button" class="button" id="refresh-data">Refresh Data</button>
                        <button type="button" class="button" id="export-data">Export Data</button>
                    </div>
                </div>

                <!-- Key Metrics Cards -->
                <?php
                $sent = (int) ($cached_data['last_30_days']['sent'] ?? 0);
        $unique_opens = (int) ($cached_data['last_30_days']['events']['opened']['unique_recipients'] ?? 0);
        $unique_clicks = (int) ($cached_data['last_30_days']['events']['clicked']['unique_recipients'] ?? 0);
        $unique_bounces = (int) ($cached_data['last_30_days']['events']['bounced']['unique_recipients'] ?? 0);
        $click_quality = $this->engagement_tracker->get_click_quality_breakdown(30);
        $hq_clicks = $click_quality['high'] + $click_quality['medium'];
        $hq_ctr = $sent > 0 ? round(($hq_clicks / $sent) * 100, 2) : 0;
        ?>
                <div class="dpemail-grid dpemail-grid-4 dpemail-mb-lg">
                    <div class="dpemail-stat-card">
                        <div class="dpemail-stat-value" id="total-sent"><?php echo dpemail_num($sent); ?></div>
                        <h3 class="dpemail-stat-label">Total Emails Sent</h3>
                        <div class="dpemail-stat-change">Last 30 days</div>
                    </div>

                    <div class="dpemail-stat-card">
                        <div class="dpemail-stat-value" id="open-rate"><?php echo $cached_data['last_30_days']['rates']['opened'] ?? 0; ?>%</div>
                        <h3 class="dpemail-stat-label">Unique Open Rate</h3>
                        <div class="dpemail-stat-change" id="open-rate-change"><?php echo dpemail_num($unique_opens); ?> unique recipients</div>
                    </div>

                    <div class="dpemail-stat-card">
                        <div class="dpemail-stat-value" id="click-rate"><?php echo $cached_data['last_30_days']['rates']['clicked'] ?? 0; ?>%</div>
                        <h3 class="dpemail-stat-label">Unique Click Rate</h3>
                        <div class="dpemail-stat-change" id="click-rate-change"><?php echo dpemail_num($unique_clicks); ?> unique recipients</div>
                    </div>

                    <div class="dpemail-stat-card">
                        <div class="dpemail-stat-value" id="bounce-rate"><?php echo $cached_data['last_30_days']['rates']['bounced'] ?? 0; ?>%</div>
                        <h3 class="dpemail-stat-label">Bounce Rate</h3>
                        <div class="dpemail-stat-change" id="bounce-rate-change"><?php echo dpemail_num($unique_bounces); ?> unique recipients</div>
                    </div>
                </div>

                <!-- High-Confidence CTR -->
                <div class="dpemail-grid dpemail-grid-3 dpemail-mb-lg">
                    <div class="dpemail-stat-card">
                        <div class="dpemail-stat-value" id="hq-ctr"><?php echo $hq_ctr; ?>%</div>
                        <h3 class="dpemail-stat-label">High-Confidence CTR</h3>
                        <div class="dpemail-stat-change"><?php echo dpemail_num($hq_clicks); ?> high + medium confidence clicks</div>
                    </div>
                    <div class="dpemail-stat-card">
                        <div class="dpemail-stat-value"><?php echo dpemail_num($click_quality['high']); ?></div>
                        <h3 class="dpemail-stat-label">High Confidence Clicks</h3>
                        <div class="dpemail-stat-change">Clicked multiple times</div>
                    </div>
                    <div class="dpemail-stat-card">
                        <div class="dpemail-stat-value"><?php echo dpemail_num($click_quality['medium'] + $click_quality['low']); ?></div>
                        <h3 class="dpemail-stat-label">Other Clicks</h3>
                        <div class="dpemail-stat-change"><?php echo dpemail_num($click_quality['medium']); ?> medium · <?php echo dpemail_num($click_quality['low']); ?> low confidence</div>
                    </div>
                </div>

                <!-- Charts Section -->
                <div class="dpemail-grid dpemail-grid-2 dpemail-mb-lg">
                    <div class="dpemail-card">
                        <div class="dpemail-card-header">
                            <h3 class="dpemail-card-title">Engagement Trends</h3>
                        </div>
                        <div class="dpemail-card-body">
                            <canvas id="engagement-trends-chart"></canvas>
                        </div>
                    </div>

                    <div class="dpemail-card">
                        <div class="dpemail-card-header">
                            <h3 class="dpemail-card-title">Email Performance</h3>
                        </div>
                        <div class="dpemail-card-body">
                            <canvas id="performance-pie-chart"></canvas>
                        </div>
                    </div>
                </div>

                <!-- Detailed Analytics -->
                <div class="dpemail-card">
                    <div class="dpemail-card-header">
                        <h3 class="dpemail-card-title">Detailed Analytics</h3>
                    </div>
                    <div class="analytics-tabs">
                        <button class="tab-button active" data-tab="overview">Overview</button>
                        <button class="tab-button" data-tab="campaigns">Campaigns</button>
                        <button class="tab-button" data-tab="subscribers">Subscribers</button>
                        <button class="tab-button" data-tab="performance">Performance</button>
                    </div>

                    <div class="tab-content active" id="overview-tab">
                        <?php $this->render_overview_tab($cached_data); ?>
                    </div>

                    <div class="tab-content" id="campaigns-tab">
                        <div id="campaigns-analytics-content">Loading...</div>
                    </div>

                    <div class="tab-content" id="subscribers-tab">
                        <div id="subscribers-analytics-content">Loading...</div>
                    </div>

                    <div class="tab-content" id="performance-tab">
                        <div id="performance-analytics-content">Loading...</div>
                    </div>
                </div>
            </div>
        </div>

        <script type="text/javascript">
        jQuery(document).ready(function($) {
            // Initialize dashboard
            DpemailAnalyticsDashboard.init(<?php echo wp_json_encode($cached_data); ?>);
        });
        </script>
        <?php
    }

    /**
     * Render overview tab
     */
    private function render_overview_tab(array $data): void
    {
        ?>
        <div class="dpemail-card-body">
            <div class="dpemail-grid dpemail-grid-2">
                <div class="overview-section">
                    <h4 class="dpemail-mb-md">Last 7 Days Summary</h4>
                    <div class="dpemail-table-container">
                        <table class="wp-list-table widefat fixed striped">
                            <thead>
                                <tr>
                                    <th>Metric</th>
                                    <th>Unique Recipients</th>
                                    <th>Rate</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach (['sent', 'opened', 'clicked', 'bounced', 'unsubscribed'] as $metric): ?>
                                <tr>
                                    <td><?php echo ucfirst($metric); ?></td>
                                    <td><?php echo dpemail_num($data['last_7_days']['events'][$metric]['unique_recipients'] ?? $data['last_7_days']['events'][$metric]['count'] ?? 0); ?></td>
                                    <td><?php echo $data['last_7_days']['rates'][$metric] ?? 0; ?>%</td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="overview-section">
                    <h4 class="dpemail-mb-md">Top Performing Content</h4>
                    <div id="top-content-list">Loading top content...</div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render campaign reports page
     */
    public function render_campaign_reports(): void
    {
        ?>
        <div class="wrap">
            <div class="dpemail-container">
                <div class="dpemail-page-header">
                    <h1 class="dpemail-page-title">Campaign Reports</h1>
                </div>

                <div class="dpemail-filters">
                    <div class="dpemail-filter-group">
                        <select id="campaign-filter">
                            <option value="all">All Campaigns</option>
                            <!-- Options will be populated via AJAX -->
                        </select>
                        <input type="text" id="daterange-campaigns" placeholder="Select date range" />
                        <button type="button" class="button" id="filter-campaigns">Apply Filters</button>
                    </div>
                </div>

                <div class="dpemail-grid dpemail-grid-2 dpemail-mb-lg">
                    <div class="dpemail-card">
                        <div class="dpemail-card-header">
                            <h3 class="dpemail-card-title">Campaign Performance Overview</h3>
                        </div>
                        <div class="dpemail-card-body">
                            <canvas id="campaign-performance-chart"></canvas>
                        </div>
                    </div>

                    <div class="dpemail-card">
                        <div class="dpemail-card-header">
                            <h3 class="dpemail-card-title">Campaign Comparison</h3>
                        </div>
                        <div class="dpemail-card-body">
                            <div id="campaign-comparison-table">Loading...</div>
                        </div>
                    </div>
                </div>

                <div class="dpemail-card">
                    <div class="dpemail-card-header">
                        <h3 class="dpemail-card-title">Detailed Campaign Reports</h3>
                    </div>
                    <div class="dpemail-card-body">
                        <div id="campaign-details-container">
                            <p>Select a campaign to view detailed analytics.</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <script type="text/javascript">
        jQuery(document).ready(function($) {
            DpemailCampaignReports.init();
        });
        </script>
        <?php
    }

    /**
     * Render subscriber analytics page
     */
    public function render_subscriber_analytics(): void
    {
        ?>
        <div class="wrap">
            <div class="dpemail-container">
                <div class="dpemail-page-header">
                    <h1 class="dpemail-page-title">Subscriber Analytics</h1>
                </div>

                <div class="dpemail-grid dpemail-grid-2 dpemail-mb-lg">
                    <div class="dpemail-card">
                        <div class="dpemail-card-header">
                            <h3 class="dpemail-card-title">Subscriber Growth</h3>
                        </div>
                        <div class="dpemail-card-body">
                            <canvas id="subscriber-growth-chart"></canvas>
                        </div>
                    </div>

                    <div class="dpemail-card">
                        <div class="dpemail-card-header">
                            <h3 class="dpemail-card-title">Engagement Distribution</h3>
                        </div>
                        <div class="dpemail-card-body">
                            <canvas id="engagement-distribution-chart"></canvas>
                        </div>
                    </div>
                </div>

                <div class="dpemail-card dpemail-mb-lg">
                    <div class="dpemail-card-header">
                        <h3 class="dpemail-card-title">Segment Performance</h3>
                    </div>
                    <div class="dpemail-card-body">
                        <div id="segment-performance-container">Loading segment analysis...</div>
                    </div>
                </div>

                <div class="dpemail-card">
                    <div class="dpemail-card-header">
                        <h3 class="dpemail-card-title">Subscriber Lifecycle Analysis</h3>
                    </div>
                    <div class="dpemail-card-body">
                        <div id="lifecycle-analysis-container">Loading lifecycle data...</div>
                    </div>
                </div>
            </div>
        </div>

        <script type="text/javascript">
        jQuery(document).ready(function($) {
            DpemailSubscriberAnalytics.init();
        });
        </script>
        <?php
    }

    /**
     * Get dashboard data via AJAX
     */
    public function get_dashboard_data(): void
    {
        check_ajax_referer('dpemail_analytics');

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        $days = \intval($_POST['days'] ?? 30);
        $start_date = sanitize_text_field($_POST['start_date'] ?? '');
        $end_date = sanitize_text_field($_POST['end_date'] ?? '');

        $filters = [];
        if ($start_date && $end_date) {
            $filters['date_range'] = ['start' => $start_date, 'end' => $end_date];
        }

        $data = [
            'metrics' => $this->engagement_tracker->get_engagement_metrics($days, $filters),
            'trending' => $this->engagement_tracker->get_trending_metrics($days),
            'top_content' => $this->get_top_performing_content($days),
            'subscriber_growth' => $this->get_subscriber_growth_data($days),
            'geographic_data' => $this->get_geographic_data($days),
        ];

        wp_send_json_success($data);
    }

    /**
     * Get campaign analytics via AJAX
     */
    public function get_campaign_analytics(): void
    {
        check_ajax_referer('dpemail_analytics');

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        $campaign_id = sanitize_text_field($_POST['campaign_id'] ?? '');
        $start_date = sanitize_text_field($_POST['start_date'] ?? '');
        $end_date = sanitize_text_field($_POST['end_date'] ?? '');

        if ($campaign_id) {
            $data = $this->engagement_tracker->get_campaign_performance($campaign_id);
        } else {
            $data = $this->get_all_campaigns_performance($start_date, $end_date);
        }

        wp_send_json_success($data);
    }

    /**
     * Get subscriber analytics via AJAX
     */
    public function get_subscriber_analytics(): void
    {
        check_ajax_referer('dpemail_analytics');

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        $data = [
            'growth_data' => $this->get_subscriber_growth_data(90),
            'engagement_distribution' => $this->get_engagement_distribution(),
            'segment_performance' => $this->get_segment_performance(),
            'lifecycle_data' => $this->get_subscriber_lifecycle_data(),
        ];

        wp_send_json_success($data);
    }

    /**
     * Export analytics data
     */
    public function export_analytics(): void
    {
        check_ajax_referer('dpemail_analytics');

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        $format = sanitize_text_field($_POST['format'] ?? 'csv');
        $data_type = sanitize_text_field($_POST['data_type'] ?? 'overview');
        $days = \intval($_POST['days'] ?? 30);

        $data = match ($data_type) {
            'campaigns' => $this->get_all_campaigns_performance(),
            'subscribers' => $this->get_subscriber_export_data($days),
            default => $this->engagement_tracker->get_engagement_metrics($days),
        };

        if ($format === 'csv') {
            $this->export_to_csv($data, $data_type);
        } else {
            $this->export_to_excel($data, $data_type);
        }
    }

    /**
     * Register REST API routes.
     * dpemail/v1 is canonical; emailit/v1 is kept as a legacy alias for
     * external consumers — do not remove before the next major version.
     */
    public function register_rest_routes(): void
    {
        foreach (['dpemail/v1', 'emailit/v1'] as $namespace) {
            register_rest_route($namespace, '/analytics/dashboard', [
                'methods' => 'GET',
                'callback' => $this->rest_get_dashboard_data(...),
                'permission_callback' => fn() => current_user_can('manage_options'),
            ]);

            register_rest_route($namespace, '/analytics/campaigns', [
                'methods' => 'GET',
                'callback' => [$this, 'rest_get_campaign_analytics'],
                'permission_callback' => fn() => current_user_can('manage_options'),
            ]);

            register_rest_route($namespace, '/analytics/subscribers', [
                'methods' => 'GET',
                'callback' => [$this, 'rest_get_subscriber_analytics'],
                'permission_callback' => fn() => current_user_can('manage_options'),
            ]);
        }
    }

    /**
     * REST API: Get dashboard data
     */
    public function rest_get_dashboard_data($request)
    {
        $days = \intval($request->get_param('days') ?? 30);

        $data = [
            'metrics' => $this->engagement_tracker->get_engagement_metrics($days),
            'trending' => $this->engagement_tracker->get_trending_metrics($days),
            'top_content' => $this->get_top_performing_content($days),
        ];

        return rest_ensure_response($data);
    }

    /**
     * Get top performing content
     */
    private function get_top_performing_content(int $days = 30): array
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');
        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        $top_content = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    subject,
                    COUNT(CASE WHEN event_type = 'opened' THEN 1 END) as opens,
                    COUNT(CASE WHEN event_type = 'clicked' THEN 1 END) as clicks,
                    COUNT(CASE WHEN event_type = 'sent' THEN 1 END) as sent
                FROM $events_table
                WHERE created_at >= %s
                AND subject != ''
                GROUP BY subject
                HAVING sent > 0
                ORDER BY (opens + clicks * 3) DESC
                LIMIT 10",
                $cutoff_date,
            ),
        );

        return array_map(function ($item) {
            $item->open_rate = $item->sent > 0 ? round(($item->opens / $item->sent) * 100, 2) : 0;
            $item->click_rate = $item->sent > 0 ? round(($item->clicks / $item->sent) * 100, 2) : 0;
            return $item;
        }, $top_content);
    }

    /**
     * Get subscriber growth data
     */
    private function get_subscriber_growth_data(int $days = 90): array
    {
        global $wpdb;

        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        $growth_data = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    DATE(created_at) as date,
                    COUNT(*) as new_subscribers,
                    status
                FROM $subscribers_table
                WHERE created_at >= %s
                GROUP BY DATE(created_at), status
                ORDER BY date ASC",
                $cutoff_date,
            ),
        );

        // Process data for charting
        $processed_data = [];
        $running_total = 0;

        foreach ($growth_data as $day_data) {
            if (!isset($processed_data[$day_data->date])) {
                $processed_data[$day_data->date] = [
                    'date' => $day_data->date,
                    'new_active' => 0,
                    'new_unsubscribed' => 0,
                    'total' => 0,
                ];
            }

            if ($day_data->status === 'active') {
                $processed_data[$day_data->date]['new_active'] = (int) $day_data->new_subscribers;
                $running_total += (int) $day_data->new_subscribers;
            } elseif ($day_data->status === 'unsubscribed') {
                $processed_data[$day_data->date]['new_unsubscribed'] = (int) $day_data->new_subscribers;
                $running_total -= (int) $day_data->new_subscribers;
            }

            $processed_data[$day_data->date]['total'] = $running_total;
        }

        return array_values($processed_data);
    }

    /**
     * Get engagement distribution
     */
    private function get_engagement_distribution()
    {
        global $wpdb;

        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');

        return $wpdb->get_results(
            "SELECT
                CASE
                    WHEN engagement_score >= 80 THEN 'Highly Engaged'
                    WHEN engagement_score >= 50 THEN 'Moderately Engaged'
                    WHEN engagement_score >= 20 THEN 'Low Engagement'
                    ELSE 'Inactive'
                END as engagement_level,
                COUNT(*) as count
            FROM $subscribers_table
            WHERE status = 'active'
            GROUP BY engagement_level",
        );
    }

    /**
     * Get engagement by subscriber source (signup origin).
     * Segments are evaluated dynamically and have no stored membership, so
     * source is the most reliable static grouping available.
     */
    private function get_segment_performance()
    {
        global $wpdb;

        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
        $events_table      = \DpemailWP\Database\TableResolver::get('events');

        return $wpdb->get_results(
            "SELECT
                COALESCE(NULLIF(s.source, ''), 'Unknown') AS segment_name,
                COUNT(DISTINCT s.id) AS subscriber_count,
                COUNT(DISTINCT CASE WHEN e.event_type = 'sent'                      THEN e.recipient END) AS emails_sent,
                COUNT(DISTINCT CASE WHEN e.event_type = 'opened'  AND e.is_bot = 0 THEN e.recipient END) AS opens,
                COUNT(DISTINCT CASE WHEN e.event_type = 'clicked' AND e.is_bot = 0 THEN e.recipient END) AS clicks
            FROM $subscribers_table s
            LEFT JOIN $events_table e ON s.email = e.recipient
                AND e.created_at >= DATE_SUB(NOW(), INTERVAL 90 DAY)
            WHERE s.status = 'active'
            GROUP BY s.source
            ORDER BY subscriber_count DESC
            LIMIT 20",
        );
    }

    /**
     * Get subscriber lifecycle data
     */
    private function get_subscriber_lifecycle_data()
    {
        global $wpdb;

        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
        $events_table = \DpemailWP\Database\TableResolver::get('events');

        return $wpdb->get_results(
            "SELECT
                DATEDIFF(NOW(), s.created_at) as days_subscribed,
                COUNT(*) as subscriber_count,
                AVG(s.engagement_score) as avg_engagement,
                COUNT(e.id) as total_events
            FROM $subscribers_table s
            LEFT JOIN $events_table e ON s.email = e.recipient AND e.is_bot = 0
            WHERE s.status = 'active'
            GROUP BY FLOOR(DATEDIFF(NOW(), s.created_at) / 30)
            ORDER BY days_subscribed",
        );
    }

    /**
     * Get all campaigns performance.
     *
     * Newsletters store newsletter_id in event_data of their 'sent' events.
     * Engagement events (opened, clicked, bounced) share the same email_id
     * as the sent event for that recipient — joined on email_id.
     */
    private function get_all_campaigns_performance($start_date = '', $end_date = ''): array
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');

        $where_sent = "s.event_type = 'sent' AND JSON_EXTRACT(s.event_data, '$.newsletter_id') IS NOT NULL";
        $params = [];

        if ($start_date && $end_date) {
            $where_sent .= ' AND s.created_at BETWEEN %s AND %s';
            $params[] = $start_date;
            $params[] = $end_date;
        }

        $query = "
            SELECT
                CAST(JSON_UNQUOTE(JSON_EXTRACT(s.event_data, '$.newsletter_id')) AS UNSIGNED) AS campaign_id,
                MAX(JSON_UNQUOTE(JSON_EXTRACT(s.event_data, '$.newsletter_title')))            AS campaign_name,
                MAX(s.subject)                                                                  AS subject,
                COUNT(DISTINCT s.recipient)                                                     AS sent,
                COUNT(DISTINCT CASE WHEN e.event_type = 'opened'      AND e.is_bot = 0 THEN e.recipient END) AS opened,
                COUNT(DISTINCT CASE WHEN e.event_type = 'clicked'     AND e.is_bot = 0 THEN e.recipient END) AS clicked,
                COUNT(DISTINCT CASE WHEN e.event_type = 'bounced'                      THEN e.recipient END) AS bounced,
                COUNT(DISTINCT CASE WHEN e.event_type = 'unsubscribed'                 THEN e.recipient END) AS unsubscribed
            FROM $events_table s
            LEFT JOIN $events_table e ON e.email_id = s.email_id AND e.event_type != 'sent'
            WHERE $where_sent
            GROUP BY CAST(JSON_UNQUOTE(JSON_EXTRACT(s.event_data, '$.newsletter_id')) AS UNSIGNED)
            ORDER BY sent DESC
        ";

        $campaigns = $params === []
            ? $wpdb->get_results($query)
            : $wpdb->get_results($wpdb->prepare($query, $params));

        return array_map(function ($campaign) {
            $sent = (int) ($campaign->sent ?? 0);
            $campaign->open_rate        = $sent > 0 ? round(((int) $campaign->opened      / $sent) * 100, 2) : 0;
            $campaign->click_rate       = $sent > 0 ? round(((int) $campaign->clicked     / $sent) * 100, 2) : 0;
            $campaign->bounce_rate      = $sent > 0 ? round(((int) $campaign->bounced     / $sent) * 100, 2) : 0;
            $campaign->unsubscribe_rate = $sent > 0 ? round(((int) $campaign->unsubscribed / $sent) * 100, 2) : 0;
            return $campaign;
        }, $campaigns ?? []);
    }

    /**
     * Get geographic data
     */
    private function get_geographic_data(int $days = 30)
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');
        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    JSON_EXTRACT(event_data, '$.country') as country,
                    JSON_EXTRACT(event_data, '$.region') as region,
                    COUNT(*) as event_count,
                    COUNT(DISTINCT recipient) as unique_recipients
                FROM $events_table
                WHERE created_at >= %s
                AND JSON_EXTRACT(event_data, '$.country') IS NOT NULL
                GROUP BY country, region
                ORDER BY event_count DESC
                LIMIT 50",
                $cutoff_date,
            ),
        );
    }

    /**
     * Export data to CSV
     */
    private function export_to_csv($data, $type): void
    {
        $filename = "dpemail-analytics-{$type}-" . date('Y-m-d') . '.csv';

        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        if ($type === 'overview' && isset($data['events'])) {
            echo $this->to_csv_line(['Event Type', 'Count', 'Unique Recipients', 'Rate (%)']);
            foreach ($data['events'] as $event_type => $event_data) {
                echo $this->to_csv_line([
                    ucfirst((string) $event_type),
                    $event_data['count'],
                    $event_data['unique_recipients'],
                    $data['rates'][$event_type] ?? 0,
                ]);
            }
        } elseif ($type === 'campaigns' && \is_array($data)) {
            echo $this->to_csv_line(['Campaign ID', 'Campaign Name', 'Sent', 'Opened', 'Clicked', 'Open Rate %', 'Click Rate %']);
            foreach ($data as $campaign) {
                echo $this->to_csv_line([
                    $campaign->campaign_id,
                    $campaign->campaign_name,
                    $campaign->sent,
                    $campaign->opened,
                    $campaign->clicked,
                    $campaign->open_rate,
                    $campaign->click_rate,
                ]);
            }
        }

        exit;
    }

    /**
     * Get subscriber export data
     */
    private function get_subscriber_export_data(int $days)
    {
        global $wpdb;

        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    email,
                    status,
                    engagement_score,
                    created_at,
                    last_activity,
                    source
                FROM $subscribers_table
                WHERE created_at >= %s
                ORDER BY created_at DESC",
                $cutoff_date,
            ),
        );
    }
}
