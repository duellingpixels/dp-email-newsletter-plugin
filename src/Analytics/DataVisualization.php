<?php

declare(strict_types=1);

namespace DpemailWP\Analytics;

use DpemailWP\Database\TableResolver;

class DataVisualization
{
    /**
     * Generate chart data for engagement trends
     */
    public function prepare_engagement_trends_data($metrics_data, $days = 30): array
    {
        $chart_data = [
            'labels' => [],
            'datasets' => [
                [
                    'label' => 'Emails Sent',
                    'data' => [],
                    'borderColor' => '#0073aa',
                    'backgroundColor' => 'rgba(0, 115, 170, 0.1)',
                    'tension' => 0.4,
                ],
                [
                    'label' => 'Opens',
                    'data' => [],
                    'borderColor' => '#00a32a',
                    'backgroundColor' => 'rgba(0, 163, 42, 0.1)',
                    'tension' => 0.4,
                ],
                [
                    'label' => 'Clicks',
                    'data' => [],
                    'borderColor' => '#dba617',
                    'backgroundColor' => 'rgba(219, 166, 23, 0.1)',
                    'tension' => 0.4,
                ],
            ],
        ];

        // Sort data by date
        ksort($metrics_data);

        foreach ($metrics_data as $date => $data) {
            $chart_data['labels'][] = date('M j', strtotime($date));
            $chart_data['datasets'][0]['data'][] = $data['sent'] ?? 0;
            $chart_data['datasets'][1]['data'][] = $data['opened'] ?? 0;
            $chart_data['datasets'][2]['data'][] = $data['clicked'] ?? 0;
        }

        return $chart_data;
    }

    /**
     * Generate pie chart data for performance distribution
     */
    public function prepare_performance_pie_data(array $metrics): array
    {
        return [
            'labels' => ['Opens', 'Clicks', 'Bounces', 'Unsubscribes'],
            'datasets' => [
                [
                    'data' => [
                        $metrics['events']['opened']['count'] ?? 0,
                        $metrics['events']['clicked']['count'] ?? 0,
                        $metrics['events']['bounced']['count'] ?? 0,
                        $metrics['events']['unsubscribed']['count'] ?? 0,
                    ],
                    'backgroundColor' => [
                        '#0073aa',
                        '#00a32a',
                        '#dba617',
                        '#d63638',
                    ],
                    'borderWidth' => 2,
                ],
            ],
        ];
    }

    /**
     * Generate heatmap data for engagement by time
     */
    public function prepare_engagement_heatmap($days = 30): array
    {
        global $wpdb;

        $events_table = TableResolver::get('events');
        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        $heatmap_data = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    HOUR(created_at) as hour,
                    DAYOFWEEK(created_at) as day_of_week,
                    event_type,
                    COUNT(*) as count
                FROM $events_table
                WHERE created_at >= %s
                AND event_type IN ('opened', 'clicked')
                GROUP BY HOUR(created_at), DAYOFWEEK(created_at), event_type
                ORDER BY day_of_week, hour",
                $cutoff_date,
            ),
        );

        // Initialize 24x7 grid
        $heatmap = [];
        for ($day = 1; $day <= 7; $day++) {
            for ($hour = 0; $hour < 24; $hour++) {
                $heatmap[$day][$hour] = ['opened' => 0, 'clicked' => 0];
            }
        }

        // Populate with actual data
        foreach ($heatmap_data as $data) {
            $heatmap[$data->day_of_week][$data->hour][$data->event_type] = (int) $data->count;
        }

        return [
            'days' => ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'],
            'hours' => range(0, 23),
            'data' => $heatmap,
        ];
    }

    /**
     * Generate funnel visualization data
     */
    public function prepare_engagement_funnel($campaign_id = null, $days = 30): array
    {
        global $wpdb;

        $events_table = TableResolver::get('events');
        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        $where_conditions = ['created_at >= %s'];
        $params = [$cutoff_date];

        if ($campaign_id) {
            $where_conditions[] = "JSON_EXTRACT(event_data, '$.campaign_id') = %s";
            $params[] = $campaign_id;
        }

        $where_sql = implode(' AND ', $where_conditions);

        $funnel_data = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    event_type,
                    COUNT(*) as count,
                    COUNT(DISTINCT recipient) as unique_count
                FROM $events_table
                WHERE $where_sql
                AND event_type IN ('sent', 'delivered', 'opened', 'clicked')
                GROUP BY event_type
                ORDER BY FIELD(event_type, 'sent', 'delivered', 'opened', 'clicked')",
                $params,
            ),
        );

        $funnel = [
            'stages' => ['Sent', 'Delivered', 'Opened', 'Clicked'],
            'data' => [],
            'conversion_rates' => [],
        ];

        $stage_map = [
            'sent' => 'Sent',
            'delivered' => 'Delivered',
            'opened' => 'Opened',
            'clicked' => 'Clicked',
        ];

        $sent_count = 0;
        foreach ($funnel_data as $data) {
            $stage = $stage_map[$data->event_type];
            $funnel['data'][$stage] = (int) $data->count;

            if ($data->event_type === 'sent') {
                $sent_count = (int) $data->count;
            }
        }

        // Calculate conversion rates
        foreach ($funnel['data'] as $stage => $count) {
            $funnel['conversion_rates'][$stage] = $sent_count > 0 ? round(($count / $sent_count) * 100, 2) : 0;
        }

        return $funnel;
    }

    /**
     * Generate geographic distribution data
     */
    public function prepare_geographic_data($days = 30): array
    {
        global $wpdb;

        $events_table = TableResolver::get('events');
        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        $geo_data = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    JSON_EXTRACT(event_data, '$.country') as country,
                    JSON_EXTRACT(event_data, '$.region') as region,
                    JSON_EXTRACT(event_data, '$.city') as city,
                    COUNT(*) as event_count,
                    COUNT(DISTINCT recipient) as unique_recipients
                FROM $events_table
                WHERE created_at >= %s
                AND JSON_EXTRACT(event_data, '$.country') IS NOT NULL
                AND event_type IN ('opened', 'clicked')
                GROUP BY country, region, city
                ORDER BY event_count DESC
                LIMIT 50",
                $cutoff_date,
            ),
        );

        $countries = [];
        $regions = [];
        $cities = [];

        foreach ($geo_data as $data) {
            $country = trim($data->country, '"');
            $region = trim($data->region, '"');
            $city = trim($data->city, '"');

            // Aggregate by country
            if (!isset($countries[$country])) {
                $countries[$country] = 0;
            }
            $countries[$country] += (int) $data->event_count;

            // Aggregate by region
            if ($region && !isset($regions[$region])) {
                $regions[$region] = 0;
            }
            if ($region !== '' && $region !== '0') {
                $regions[$region] += (int) $data->event_count;
            }

            // Aggregate by city
            if ($city !== '' && $city !== '0') {
                $cities[] = [
                    'name' => $city,
                    'country' => $country,
                    'region' => $region,
                    'count' => (int) $data->event_count,
                    'unique_recipients' => (int) $data->unique_recipients,
                ];
            }
        }

        return [
            'countries' => $countries,
            'regions' => $regions,
            'cities' => \array_slice($cities, 0, 20), // Top 20 cities
        ];
    }

    /**
     * Generate device and client data
     */
    public function prepare_device_data($days = 30): array
    {
        global $wpdb;

        $events_table = TableResolver::get('events');
        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        $device_data = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    JSON_EXTRACT(event_data, '$.device_type') as device_type,
                    JSON_EXTRACT(event_data, '$.email_client') as email_client,
                    JSON_EXTRACT(event_data, '$.operating_system') as operating_system,
                    COUNT(*) as count
                FROM $events_table
                WHERE created_at >= %s
                AND event_type IN ('opened', 'clicked')
                AND JSON_EXTRACT(event_data, '$.device_type') IS NOT NULL
                GROUP BY device_type, email_client, operating_system
                ORDER BY count DESC",
                $cutoff_date,
            ),
        );

        $devices = [];
        $clients = [];
        $os = [];

        foreach ($device_data as $data) {
            $device = trim($data->device_type, '"') ?: 'Unknown';
            $client = trim($data->email_client, '"') ?: 'Unknown';
            $operating_system = trim($data->operating_system, '"') ?: 'Unknown';

            $devices[$device] = ($devices[$device] ?? 0) + (int) $data->count;
            $clients[$client] = ($clients[$client] ?? 0) + (int) $data->count;
            $os[$operating_system] = ($os[$operating_system] ?? 0) + (int) $data->count;
        }

        return [
            'devices' => $devices,
            'email_clients' => $clients,
            'operating_systems' => $os,
        ];
    }

    /**
     * Generate cohort analysis data
     * @return array<mixed, array<'retention'|'size', int[]|float[]|int>>
     */
    public function prepare_cohort_analysis($months = 12): array
    {
        global $wpdb;

        $subscribers_table = TableResolver::get('subscribers');
        $events_table = TableResolver::get('events');

        // Query 1: cohort sizes. One row per signup month in the window.
        $cohorts = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    DATE_FORMAT(created_at, '%%Y-%%m') as cohort_month,
                    COUNT(*) as cohort_size
                FROM $subscribers_table
                WHERE created_at >= DATE_SUB(NOW(), INTERVAL %d MONTH)
                GROUP BY cohort_month
                ORDER BY cohort_month",
                $months,
            ),
        );

        if (empty($cohorts)) {
            return [];
        }

        // Query 2: flat engagement matrix for ALL cohorts in a single round-trip.
        // Previously this ran one query per cohort (N+1); pivoted in PHP below.
        $engagement_rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    DATE_FORMAT(s.created_at, '%%Y-%%m') as cohort_month,
                    DATE_FORMAT(e.created_at, '%%Y-%%m') as activity_month,
                    COUNT(DISTINCT e.recipient) as active_subscribers
                FROM $subscribers_table s
                INNER JOIN $events_table e ON s.email = e.recipient
                WHERE s.created_at >= DATE_SUB(NOW(), INTERVAL %d MONTH)
                  AND e.event_type IN ('opened', 'clicked')
                  AND e.created_at >= s.created_at
                GROUP BY cohort_month, activity_month
                ORDER BY cohort_month, activity_month",
                $months,
            ),
        );

        // Pivot the flat matrix into cohort_month => activity_month => active_count
        $engagement_by_cohort = [];
        foreach ($engagement_rows as $row) {
            $engagement_by_cohort[$row->cohort_month][$row->activity_month] = (int) $row->active_subscribers;
        }

        $cohort_data = [];
        foreach ($cohorts as $cohort) {
            $cohort_month = $cohort->cohort_month;
            $cohort_size = (int) $cohort->cohort_size;
            $monthly_retention = [];

            foreach ($engagement_by_cohort[$cohort_month] ?? [] as $activity_month => $active) {
                $monthly_retention[$activity_month] = $cohort_size > 0
                    ? round(($active / $cohort_size) * 100, 2)
                    : 0;
            }

            $cohort_data[$cohort_month] = [
                'size' => $cohort_size,
                'retention' => $monthly_retention,
            ];
        }

        return $cohort_data;
    }

    /**
     * Generate A/B testing results visualization
     * @return mixed[]
     */
    public function prepare_ab_test_data($test_id): array
    {
        global $wpdb;

        $events_table = TableResolver::get('events');

        $test_results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    JSON_EXTRACT(event_data, '$.variant') as variant,
                    event_type,
                    COUNT(*) as count,
                    COUNT(DISTINCT recipient) as unique_recipients
                FROM $events_table
                WHERE JSON_EXTRACT(event_data, '$.test_id') = %s
                GROUP BY variant, event_type
                ORDER BY variant, event_type",
                $test_id,
            ),
        );

        $variants = [];

        foreach ($test_results as $result) {
            $variant = trim($result->variant, '"');

            if (!isset($variants[$variant])) {
                $variants[$variant] = [
                    'sent' => 0,
                    'opened' => 0,
                    'clicked' => 0,
                    'bounced' => 0,
                    'unsubscribed' => 0,
                ];
            }

            $variants[$variant][$result->event_type] = (int) $result->count;
        }

        // Calculate rates and statistical significance
        foreach ($variants as &$data) {
            $data['open_rate'] = $data['sent'] > 0 ? round(($data['opened'] / $data['sent']) * 100, 2) : 0;
            $data['click_rate'] = $data['sent'] > 0 ? round(($data['clicked'] / $data['sent']) * 100, 2) : 0;
            $data['bounce_rate'] = $data['sent'] > 0 ? round(($data['bounced'] / $data['sent']) * 100, 2) : 0;
            $data['unsubscribe_rate'] = $data['sent'] > 0 ? round(($data['unsubscribed'] / $data['sent']) * 100, 2) : 0;
        }

        // Calculate statistical significance between variants
        $variant_names = array_keys($variants);
        if (\count($variant_names) >= 2) {
            $control = $variants[$variant_names[0]];
            $test = $variants[$variant_names[1]];

            $significance = $this->calculate_statistical_significance(
                $control['opened'],
                $control['sent'],
                $test['opened'],
                $test['sent'],
            );

            $variants['statistical_significance'] = $significance;
        }

        return $variants;
    }

    /**
     * Calculate statistical significance for A/B tests
     */
    private function calculate_statistical_significance(int $control_conversions, int $control_visitors, int $test_conversions, int $test_visitors): array
    {
        if ($control_visitors == 0 || $test_visitors == 0) {
            return ['significant' => false, 'confidence' => 0];
        }

        $control_rate = $control_conversions / $control_visitors;
        $test_rate = $test_conversions / $test_visitors;

        $pooled_rate = ($control_conversions + $test_conversions) / ($control_visitors + $test_visitors);
        $pooled_se = sqrt($pooled_rate * (1 - $pooled_rate) * (1 / $control_visitors + 1 / $test_visitors));

        if ($pooled_se == 0) {
            return ['significant' => false, 'confidence' => 0];
        }

        $z_score = ($test_rate - $control_rate) / $pooled_se;
        $p_value = 2 * (1 - $this->normal_cdf(abs($z_score)));

        $confidence = (1 - $p_value) * 100;
        $significant = $p_value < 0.05; // 95% confidence level

        return [
            'significant' => $significant,
            'confidence' => round($confidence, 2),
            'p_value' => $p_value,
            'z_score' => $z_score,
            'lift' => round((($test_rate - $control_rate) / $control_rate) * 100, 2),
        ];
    }

    /**
     * Normal cumulative distribution function approximation
     */
    private function normal_cdf(float|int $x): float
    {
        return 0.5 * (1 + $this->erf($x / sqrt(2)));
    }

    /**
     * Error function approximation
     */
    private function erf(float $x): float
    {
        $a1 =  0.254829592;
        $a2 = -0.284496736;
        $a3 =  1.421413741;
        $a4 = -1.453152027;
        $a5 =  1.061405429;
        $p  =  0.3275911;

        $sign = 1;
        if ($x < 0) {
            $sign = -1;
        }
        $x = abs($x);

        $t = 1.0 / (1.0 + $p * $x);
        $y = 1.0 - ((((($a5 * $t + $a4) * $t) + $a3) * $t + $a2) * $t + $a1) * $t * exp(-$x * $x);

        return $sign * $y;
    }

    /**
     * Generate real-time dashboard data
     */
    public function get_realtime_metrics(): array
    {
        global $wpdb;

        $events_table = TableResolver::get('events');

        // Last 24 hours
        $last_24h = date('Y-m-d H:i:s', strtotime('-24 hours'));

        // Last hour breakdown
        $hourly_data = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    HOUR(created_at) as hour,
                    event_type,
                    COUNT(*) as count
                FROM $events_table
                WHERE created_at >= %s
                GROUP BY HOUR(created_at), event_type
                ORDER BY hour DESC, event_type",
                $last_24h,
            ),
        );

        // Current activity (last 5 minutes)
        $current_activity = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    event_type,
                    COUNT(*) as count
                FROM $events_table
                WHERE created_at >= %s
                GROUP BY event_type",
                date('Y-m-d H:i:s', strtotime('-5 minutes')),
            ),
        );

        return [
            'hourly_breakdown' => $hourly_data,
            'current_activity' => $current_activity,
            'last_updated' => current_time('mysql'),
        ];
    }
}
