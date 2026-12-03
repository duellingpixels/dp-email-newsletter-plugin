<?php

declare(strict_types=1);

namespace DpemailWP\Analytics;

use DpemailWP\Utils\Logger;

class ReportGenerator
{
    private \DpemailWP\Utils\Logger $logger;

    public function __construct()
    {
        $this->logger = new Logger();

        // Schedule report generation
        add_action('dpemail_generate_reports', $this->generate_scheduled_reports(...));

        if (!wp_next_scheduled('dpemail_generate_reports')) {
            wp_schedule_event(time(), 'daily', 'dpemail_generate_reports');
        }

        // Admin hooks for manual report generation
        add_action('wp_ajax_dpemail_generate_custom_report', $this->generate_custom_report(...));
        add_action('wp_ajax_dpemail_schedule_report', [$this, 'schedule_custom_report']);
    }

    /**
     * Generate scheduled reports
     */
    public function generate_scheduled_reports(): void
    {
        $this->logger->info('Starting scheduled report generation');

        // Generate daily report
        $this->generate_daily_report();

        // Generate weekly report (on Mondays)
        if (date('N') == 1) {
            $weekly_report = $this->generate_weekly_report();
        }

        // Generate monthly report (on 1st of month)
        if (date('j') == 1) {
            $monthly_report = $this->generate_monthly_report();
        }

        // Send reports to configured recipients
        $this->send_automated_reports();

        $this->logger->info('Scheduled report generation completed');
    }

    /**
     * Generate daily report
     */
    public function generate_daily_report($date = null): array
    {
        if (!$date) {
            $date = date('Y-m-d', strtotime('-1 day'));
        }

        $start_date = $date . ' 00:00:00';
        $end_date = $date . ' 23:59:59';

        $metrics = $this->get_date_range_metrics($start_date, $end_date);
        $top_content = $this->get_top_performing_content_for_date($date);

        $report_data = [
            'type' => 'daily',
            'date' => $date,
            'period' => 'Daily Report - ' . date('F j, Y', strtotime((string) $date)),
            'metrics' => $metrics,
            'top_content' => $top_content,
            'summary' => $this->generate_summary_insights($metrics, 'daily'),
            'generated_at' => current_time('mysql'),
        ];

        $this->save_report($report_data);

        return $report_data;
    }

    /**
     * Generate weekly report
     */
    public function generate_weekly_report($start_date = null): array
    {
        if (!$start_date) {
            $start_date = date('Y-m-d', strtotime('last monday - 1 week'));
        }

        $end_date = date('Y-m-d', strtotime($start_date . ' + 6 days'));

        $metrics = $this->get_date_range_metrics($start_date . ' 00:00:00', $end_date . ' 23:59:59');
        $daily_breakdown = $this->get_daily_breakdown($start_date, $end_date);
        $segment_performance = $this->get_segment_performance_for_period($start_date, $end_date);

        $report_data = [
            'type' => 'weekly',
            'start_date' => $start_date,
            'end_date' => $end_date,
            'period' => 'Weekly Report - ' . date('M j', strtotime((string) $start_date)) . ' to ' . date('M j, Y', strtotime($end_date)),
            'metrics' => $metrics,
            'daily_breakdown' => $daily_breakdown,
            'segment_performance' => $segment_performance,
            'growth_metrics' => $this->get_growth_metrics($start_date, $end_date),
            'summary' => $this->generate_summary_insights($metrics, 'weekly'),
            'generated_at' => current_time('mysql'),
        ];

        $this->save_report($report_data);

        return $report_data;
    }

    /**
     * Generate monthly report
     */
    public function generate_monthly_report($month = null, $year = null): array
    {
        if (!$month || !$year) {
            $month = date('n', strtotime('last month'));
            $year = date('Y', strtotime('last month'));
        }

        $start_date = \sprintf('%d-%02d-01', $year, $month);
        $end_date = date('Y-m-t', strtotime($start_date));

        $metrics = $this->get_date_range_metrics($start_date . ' 00:00:00', $end_date . ' 23:59:59');
        $weekly_breakdown = $this->get_weekly_breakdown($start_date, $end_date);
        $campaign_analysis = $this->get_campaign_analysis_for_period($start_date, $end_date);
        $subscriber_analysis = $this->get_subscriber_analysis_for_period($start_date, $end_date);

        $report_data = [
            'type' => 'monthly',
            'month' => $month,
            'year' => $year,
            'start_date' => $start_date,
            'end_date' => $end_date,
            'period' => 'Monthly Report - ' . date('F Y', strtotime($start_date)),
            'metrics' => $metrics,
            'weekly_breakdown' => $weekly_breakdown,
            'campaign_analysis' => $campaign_analysis,
            'subscriber_analysis' => $subscriber_analysis,
            'trends' => $this->get_monthly_trends($month, $year),
            'summary' => $this->generate_summary_insights($metrics, 'monthly'),
            'generated_at' => current_time('mysql'),
        ];

        $this->save_report($report_data);

        return $report_data;
    }

    /**
     * Generate custom report
     */
    public function generate_custom_report(): void
    {
        check_ajax_referer('dpemail_analytics', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        $report_config = [
            'start_date' => isset($_POST['start_date']) ? sanitize_text_field(wp_unslash($_POST['start_date'])) : '',
            'end_date' => isset($_POST['end_date']) ? sanitize_text_field(wp_unslash($_POST['end_date'])) : '',
            'metrics' => isset($_POST['metrics']) ? array_map('sanitize_text_field', (array) wp_unslash($_POST['metrics'])) : [],
            'segments' => isset($_POST['segments']) ? array_map('sanitize_text_field', (array) wp_unslash($_POST['segments'])) : [],
            'campaigns' => isset($_POST['campaigns']) ? array_map('sanitize_text_field', (array) wp_unslash($_POST['campaigns'])) : [],
            'format' => isset($_POST['format']) ? sanitize_text_field(wp_unslash($_POST['format'])) : 'html',
            'email_recipients' => isset($_POST['email_recipients']) ? array_map('sanitize_email', (array) wp_unslash($_POST['email_recipients'])) : [],
        ];

        $report = $this->build_custom_report($report_config);

        if ($report_config['format'] === 'pdf') {
            $this->generate_pdf_report($report);
        } elseif ($report_config['format'] === 'excel') {
            $this->generate_excel_report($report);
        } else {
            wp_send_json_success(['report' => $report]);
        }
    }

    /**
     * Build custom report
     */
    private function build_custom_report(array $config): array
    {
        $start_date = $config['start_date'] . ' 00:00:00';
        $end_date = $config['end_date'] . ' 23:59:59';

        $report = [
            'title' => 'Custom Analytics Report',
            'period' => date('M j, Y', strtotime((string) $config['start_date'])) . ' - ' . date('M j, Y', strtotime((string) $config['end_date'])),
            'config' => $config,
            'generated_at' => current_time('mysql'),
        ];

        // Add requested metrics
        if (\in_array('overview', $config['metrics'], true)) {
            $report['overview'] = $this->get_date_range_metrics($start_date, $end_date);
        }

        if (\in_array('campaigns', $config['metrics'], true)) {
            $report['campaigns'] = $this->get_campaign_analysis_for_period($config['start_date'], $config['end_date'], $config['campaigns']);
        }

        if (\in_array('subscribers', $config['metrics'], true)) {
            $report['subscribers'] = $this->get_subscriber_analysis_for_period($config['start_date'], $config['end_date']);
        }

        if (\in_array('segments', $config['metrics'], true)) {
            $report['segments'] = $this->get_segment_performance_for_period($config['start_date'], $config['end_date'], $config['segments']);
        }

        if (\in_array('trends', $config['metrics'], true)) {
            $report['trends'] = $this->get_trends_for_period($start_date, $end_date);
        }

        return $report;
    }

    /**
     * Get metrics for date range
     */
    private function get_date_range_metrics(string $start_date, string $end_date): array
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');

        $metrics = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    event_type,
                    COUNT(*) as count,
                    COUNT(DISTINCT recipient) as unique_recipients
                FROM $events_table
                WHERE created_at BETWEEN %s AND %s
                GROUP BY event_type",
                $start_date,
                $end_date,
            ),
        );

        $processed_metrics = [
            'sent' => 0,
            'opened' => 0,
            'clicked' => 0,
            'bounced' => 0,
            'unsubscribed' => 0,
            'unique' => [],
        ];

        foreach ($metrics as $metric) {
            $processed_metrics[$metric->event_type] = (int) $metric->count;
            $processed_metrics['unique'][$metric->event_type] = (int) $metric->unique_recipients;
        }

        // Calculate rates
        $processed_metrics['rates'] = [
            'open_rate' => $processed_metrics['sent'] > 0 ? round(($processed_metrics['opened'] / $processed_metrics['sent']) * 100, 2) : 0,
            'click_rate' => $processed_metrics['sent'] > 0 ? round(($processed_metrics['clicked'] / $processed_metrics['sent']) * 100, 2) : 0,
            'bounce_rate' => $processed_metrics['sent'] > 0 ? round(($processed_metrics['bounced'] / $processed_metrics['sent']) * 100, 2) : 0,
            'unsubscribe_rate' => $processed_metrics['sent'] > 0 ? round(($processed_metrics['unsubscribed'] / $processed_metrics['sent']) * 100, 2) : 0,
        ];

        return $processed_metrics;
    }

    /**
     * Get daily breakdown for period
     */
    private function get_daily_breakdown($start_date, string $end_date)
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    DATE(created_at) as date,
                    event_type,
                    COUNT(*) as count
                FROM $events_table
                WHERE DATE(created_at) BETWEEN %s AND %s
                GROUP BY DATE(created_at), event_type
                ORDER BY date ASC, event_type",
                $start_date,
                $end_date,
            ),
        );
    }

    /**
     * Get weekly breakdown for period
     */
    private function get_weekly_breakdown(string $start_date, string $end_date)
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    YEARWEEK(created_at) as week,
                    event_type,
                    COUNT(*) as count
                FROM $events_table
                WHERE DATE(created_at) BETWEEN %s AND %s
                GROUP BY YEARWEEK(created_at), event_type
                ORDER BY week ASC, event_type",
                $start_date,
                $end_date,
            ),
        );
    }

    /**
     * Get segment performance for period
     */
    private function get_segment_performance_for_period($start_date, $end_date, $segment_ids = [])
    {
        global $wpdb;

        $segments_table = \DpemailWP\Database\TableResolver::get('segments');
        $events_table = \DpemailWP\Database\TableResolver::get('events');

        $where_segment = '';
        $params = [$start_date, $end_date];

        if (!empty($segment_ids)) {
            $placeholders = implode(',', array_fill(0, \count($segment_ids), '%s'));
            $where_segment = "AND s.id IN ($placeholders)";
            $params = array_merge($params, $segment_ids);
        }

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    s.id,
                    s.name,
                    COUNT(CASE WHEN e.event_type = 'sent' THEN 1 END) as sent,
                    COUNT(CASE WHEN e.event_type = 'opened' THEN 1 END) as opened,
                    COUNT(CASE WHEN e.event_type = 'clicked' THEN 1 END) as clicked
                FROM $segments_table s
                LEFT JOIN $events_table e ON JSON_SEARCH(e.event_data, 'one', s.id, NULL, '$.segment_id') IS NOT NULL
                    AND e.created_at BETWEEN %s AND %s
                WHERE 1=1 $where_segment
                GROUP BY s.id, s.name
                ORDER BY sent DESC",
                $params,
            ),
        );
    }

    /**
     * Get campaign analysis for period
     */
    private function get_campaign_analysis_for_period($start_date, $end_date, $campaign_ids = [])
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');

        $where_campaign = '';
        $params = [$start_date, $end_date];

        if (!empty($campaign_ids)) {
            $placeholders = implode(',', array_fill(0, \count($campaign_ids), '%s'));
            $where_campaign = "AND JSON_EXTRACT(event_data, '$.campaign_id') IN ($placeholders)";
            $params = array_merge($params, $campaign_ids);
        }

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    JSON_EXTRACT(event_data, '$.campaign_id') as campaign_id,
                    JSON_EXTRACT(event_data, '$.campaign_name') as campaign_name,
                    COUNT(CASE WHEN event_type = 'sent' THEN 1 END) as sent,
                    COUNT(CASE WHEN event_type = 'opened' THEN 1 END) as opened,
                    COUNT(CASE WHEN event_type = 'clicked' THEN 1 END) as clicked,
                    COUNT(CASE WHEN event_type = 'bounced' THEN 1 END) as bounced,
                    COUNT(DISTINCT recipient) as unique_recipients
                FROM $events_table
                WHERE created_at BETWEEN %s AND %s
                AND JSON_EXTRACT(event_data, '$.campaign_id') IS NOT NULL
                $where_campaign
                GROUP BY campaign_id, campaign_name
                ORDER BY sent DESC",
                $params,
            ),
        );
    }

    /**
     * Get subscriber analysis for period
     */
    private function get_subscriber_analysis_for_period($start_date, $end_date): array
    {
        global $wpdb;

        \DpemailWP\Database\TableResolver::get('subscribers');

        return [
            'new_subscribers' => $this->get_new_subscribers_count($start_date, $end_date),
            'unsubscribes' => $this->get_unsubscribes_count($start_date, $end_date),
            'engagement_distribution' => $this->get_engagement_distribution_for_period($start_date, $end_date),
            'source_breakdown' => $this->get_subscriber_sources_for_period($start_date, $end_date),
        ];
    }

    /**
     * Get growth metrics
     */
    private function get_growth_metrics(string $start_date, string $end_date): array
    {
        $current_metrics = $this->get_date_range_metrics($start_date . ' 00:00:00', $end_date . ' 23:59:59');

        // Get previous period for comparison
        $period_length = (strtotime($end_date) - strtotime($start_date)) / 86400; // days
        $prev_start = date('Y-m-d', strtotime($start_date . " - {$period_length} days"));
        $prev_end = date('Y-m-d', strtotime($start_date . ' - 1 day'));

        $previous_metrics = $this->get_date_range_metrics($prev_start . ' 00:00:00', $prev_end . ' 23:59:59');

        return [
            'current' => $current_metrics,
            'previous' => $previous_metrics,
            'growth' => [
                'sent' => $this->calculate_growth_percentage($previous_metrics['sent'], $current_metrics['sent']),
                'opened' => $this->calculate_growth_percentage($previous_metrics['opened'], $current_metrics['opened']),
                'clicked' => $this->calculate_growth_percentage($previous_metrics['clicked'], $current_metrics['clicked']),
                'open_rate' => $current_metrics['rates']['open_rate'] - $previous_metrics['rates']['open_rate'],
                'click_rate' => $current_metrics['rates']['click_rate'] - $previous_metrics['rates']['click_rate'],
            ],
        ];
    }

    /**
     * Calculate growth percentage
     */
    private function calculate_growth_percentage($previous, $current): int|float
    {
        if ($previous == 0) {
            return $current > 0 ? 100 : 0;
        }

        return round((($current - $previous) / $previous) * 100, 2);
    }

    /**
     * Generate summary insights
     */
    private function generate_summary_insights(array $metrics, string $period_type): array
    {
        $insights = [];

        // Performance insights
        if ($metrics['rates']['open_rate'] > 25) {
            $insights[] = "Excellent open rate of {$metrics['rates']['open_rate']}% - well above industry average!";
        } elseif ($metrics['rates']['open_rate'] < 15) {
            $insights[] = "Open rate of {$metrics['rates']['open_rate']}% is below average. Consider improving subject lines.";
        }

        if ($metrics['rates']['click_rate'] > 5) {
            $insights[] = "Strong click rate of {$metrics['rates']['click_rate']}% indicates engaged audience.";
        } elseif ($metrics['rates']['click_rate'] < 2) {
            $insights[] = "Click rate of {$metrics['rates']['click_rate']}% could be improved with more compelling content.";
        }

        // Volume insights
        if ($period_type === 'daily') {
            if ($metrics['sent'] > 1000) {
                $insights[] = "High email volume day with {$metrics['sent']} emails sent.";
            }
        } elseif ($period_type === 'weekly') {
            if ($metrics['sent'] > 5000) {
                $insights[] = "Active week with {$metrics['sent']} emails sent across campaigns.";
            }
        }

        // Engagement insights
        $engagement_score = ($metrics['rates']['open_rate'] * 0.3) + ($metrics['rates']['click_rate'] * 0.7);
        if ($engagement_score > 15) {
            $insights[] = 'Overall engagement is strong with high click-through rates.';
        } elseif ($engagement_score < 8) {
            $insights[] = 'Consider reviewing content strategy to improve engagement.';
        }

        return $insights;
    }

    /**
     * Save report to database
     */
    private function save_report(array $report_data): void
    {
        global $wpdb;

        $reports_table = \DpemailWP\Database\TableResolver::get('reports');

        $wpdb->insert(
            $reports_table,
            [
                'type' => $report_data['type'],
                'period' => $report_data['period'],
                'data' => wp_json_encode($report_data),
                'created_at' => current_time('mysql'),
            ],
        );

        // Clean up old reports (keep last 90 days)
        $cutoff_date = date('Y-m-d H:i:s', strtotime('-90 days'));
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM $reports_table WHERE created_at < %s",
                $cutoff_date,
            ),
        );
    }

    /**
     * Get saved reports
     */
    public function get_saved_reports($type = null, $limit = 50)
    {
        global $wpdb;

        $reports_table = \DpemailWP\Database\TableResolver::get('reports');

        $where = '';
        $params = [];

        if ($type) {
            $where = 'WHERE type = %s';
            $params[] = $type;
        }

        $params[] = $limit;

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM $reports_table $where ORDER BY created_at DESC LIMIT %d",
                $params,
            ),
        );
    }

    /**
     * Send automated reports
     */
    private function send_automated_reports(): void
    {
        $report_settings = get_option('dpemail_report_settings', []);

        if (empty($report_settings['enabled']) || empty($report_settings['recipients'])) {
            return;
        }

        // Get today's report
        $today = date('Y-m-d');
        $report = $this->generate_daily_report($today);

        // Format email
        $subject = \sprintf('DpemailWP Daily Report - %s', date('F j, Y'));
        $message = $this->format_report_email($report);

        // Send to configured recipients
        foreach ($report_settings['recipients'] as $recipient) {
            wp_mail($recipient, $subject, $message, ['Content-Type: text/html; charset=UTF-8']);
        }

        $this->logger->info('Automated reports sent', [
            'recipients_count' => \count($report_settings['recipients']),
        ]);
    }

    /**
     * Format report for email
     */
    private function format_report_email($report): string|false
    {
        ob_start();
        ?>
        <html>
        <head>
            <style>
                body { font-family: Arial, sans-serif; margin: 0; padding: 20px; }
                .header { background: #0073aa; color: white; padding: 20px; text-align: center; }
                .metrics { display: flex; justify-content: space-around; margin: 20px 0; }
                .metric { text-align: center; padding: 15px; background: #f9f9f9; border-radius: 5px; }
                .metric-value { font-size: 24px; font-weight: bold; color: #0073aa; }
                .insights { margin: 20px 0; padding: 15px; background: #e8f4f8; border-radius: 5px; }
            </style>
        </head>
        <body>
            <div class="header">
                <h1>EmailitWP Analytics Report</h1>
                <p><?php echo $report['period']; ?></p>
            </div>

            <div class="metrics">
                <div class="metric">
                    <div class="metric-value"><?php echo dpemail_num($report['metrics']['sent']); ?></div>
                    <div>Emails Sent</div>
                </div>
                <div class="metric">
                    <div class="metric-value"><?php echo $report['metrics']['rates']['open_rate']; ?>%</div>
                    <div>Open Rate</div>
                </div>
                <div class="metric">
                    <div class="metric-value"><?php echo $report['metrics']['rates']['click_rate']; ?>%</div>
                    <div>Click Rate</div>
                </div>
                <div class="metric">
                    <div class="metric-value"><?php echo $report['metrics']['rates']['bounce_rate']; ?>%</div>
                    <div>Bounce Rate</div>
                </div>
            </div>

            <?php if (!empty($report['summary'])): ?>
            <div class="insights">
                <h3>Key Insights</h3>
                <ul>
                    <?php foreach ($report['summary'] as $insight): ?>
                    <li><?php echo esc_html($insight); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>

            <p><em>This is an automated report from EmailitWP. Visit your WordPress admin to view detailed analytics.</em></p>
        </body>
        </html>
        <?php
        return ob_get_clean();
    }

    /**
     * Helper methods for metrics
     */
    private function get_new_subscribers_count($start_date, $end_date)
    {
        global $wpdb;

        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');

        return $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM $subscribers_table WHERE created_at BETWEEN %s AND %s",
                $start_date,
                $end_date,
            ),
        );
    }

    private function get_unsubscribes_count($start_date, $end_date)
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');

        return $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM $events_table WHERE event_type = 'unsubscribed' AND created_at BETWEEN %s AND %s",
                $start_date,
                $end_date,
            ),
        );
    }

    private function get_engagement_distribution_for_period($start_date, $end_date)
    {
        global $wpdb;

        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    CASE
                        WHEN engagement_score >= 80 THEN 'Highly Engaged'
                        WHEN engagement_score >= 50 THEN 'Moderately Engaged'
                        WHEN engagement_score >= 20 THEN 'Low Engagement'
                        ELSE 'Inactive'
                    END as engagement_level,
                    COUNT(*) as count
                FROM $subscribers_table
                WHERE created_at BETWEEN %s AND %s
                GROUP BY engagement_level",
                $start_date,
                $end_date,
            ),
        );
    }

    private function get_subscriber_sources_for_period($start_date, $end_date)
    {
        global $wpdb;

        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT source, COUNT(*) as count FROM $subscribers_table WHERE created_at BETWEEN %s AND %s GROUP BY source ORDER BY count DESC",
                $start_date,
                $end_date,
            ),
        );
    }

    private function get_top_performing_content_for_date($date)
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    subject,
                    COUNT(CASE WHEN event_type = 'opened' THEN 1 END) as opens,
                    COUNT(CASE WHEN event_type = 'clicked' THEN 1 END) as clicks,
                    COUNT(CASE WHEN event_type = 'sent' THEN 1 END) as sent
                FROM $events_table
                WHERE DATE(created_at) = %s AND subject != ''
                GROUP BY subject
                HAVING sent > 0
                ORDER BY (opens + clicks * 3) DESC
                LIMIT 5",
                $date,
            ),
        );
    }
}
