<?php

declare(strict_types=1);

namespace DpemailWP\Performance;

use DpemailWP\Utils\Logger;

class PerformanceMonitor
{
    private \DpemailWP\Utils\Logger $logger;
    private float|string|null $start_time = null;
    private ?int $memory_start = null;
    private $query_count_start;
    private array $performance_data = [];

    public function __construct()
    {
        $this->logger = new Logger();
        // Initialize monitoring
        add_action('init', $this->init_monitoring(...), 1);
        add_action('shutdown', $this->log_performance_data(...));
        // Admin performance monitoring
        if (is_admin()) {
            add_action('admin_init', $this->init_admin_monitoring(...));
            add_action('admin_footer', $this->output_admin_performance_data(...));
        }
        // Frontend performance monitoring
        if (!is_admin()) {
            add_action('wp_head', $this->init_frontend_monitoring(...), 1);
            add_action('wp_footer', $this->output_frontend_performance_data(...));
        }
        // Performance alerts
        add_action('dpemail_performance_alert', [$this, 'handle_performance_alert'], 10, 2);
        // Schedule performance reports
        if (!wp_next_scheduled('dpemail_generate_performance_report')) {
            wp_schedule_event(time(), 'daily', 'dpemail_generate_performance_report');
        }
        add_action('dpemail_generate_performance_report', $this->generate_daily_performance_report(...));
    }

    /**
     * Initialize performance monitoring
     */
    public function init_monitoring(): void
    {
        $this->start_time = microtime(true);
        $this->memory_start = memory_get_usage(true);
        $this->query_count_start = get_num_queries();

        // Hook into WordPress query system for monitoring
        add_filter('query', $this->monitor_query(...), 10, 1);

        // Monitor cache operations
        add_action('wp_cache_set', $this->monitor_cache_set(...), 10, 5);
        add_action('wp_cache_get', $this->monitor_cache_get(...), 10, 2);
    }

    /**
     * Initialize admin monitoring
     */
    public function init_admin_monitoring(): void
    {
        // Monitor admin-specific performance
        $this->performance_data['context'] = 'admin';
        $this->performance_data['admin_page'] = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : 'unknown';
    }

    /**
     * Initialize frontend monitoring
     */
    public function init_frontend_monitoring(): void
    {
        // Monitor frontend-specific performance
        $this->performance_data['context'] = 'frontend';
        $this->performance_data['page_type'] = $this->get_page_type();
    }

    /**
     * Monitor database queries
     */
    public function monitor_query($query)
    {
        // Only monitor plugin queries (both table generations: dpemail_* and legacy emailit_*)
        if (!str_contains((string) $query, 'dpemail_') && !str_contains((string) $query, 'emailit_')) {
            return $query;
        }

        $start_time = microtime(true);

        // This is a hook point - actual query execution happens after this
        add_filter('query_result', function ($result) use ($query, $start_time) {
            $execution_time = microtime(true) - $start_time;

            $this->track_query_performance($query, $execution_time);

            return $result;
        });

        return $query;
    }

    /**
     * Track query performance
     */
    private function track_query_performance($query, $execution_time): void
    {
        if (!isset($this->performance_data['queries'])) {
            $this->performance_data['queries'] = [];
        }

        $query_type = $this->get_query_type($query);
        $table = $this->extract_table_name($query);

        $this->performance_data['queries'][] = [
            'type' => $query_type,
            'table' => $table,
            'execution_time' => $execution_time,
            'query' => substr((string) $query, 0, 100) . '...',
        ];

        // Alert on slow queries
        if ($execution_time > 0.1) { // 100ms threshold
            $this->trigger_performance_alert('slow_query', [
                'query' => $query,
                'execution_time' => $execution_time,
                'table' => $table,
            ]);
        }
    }

    /**
     * Monitor cache set operations
     */
    public function monitor_cache_set($cache_key, $data, $group, $expire, $server_key): void
    {
        if (str_starts_with((string) $cache_key, 'emailit_') || $group === 'emailit') {
            if (!isset($this->performance_data['cache']['sets'])) {
                $this->performance_data['cache']['sets'] = 0;
            }
            $this->performance_data['cache']['sets']++;
        }
    }

    /**
     * Monitor cache get operations
     */
    public function monitor_cache_get($cache_key, $group): void
    {
        if (str_starts_with((string) $cache_key, 'emailit_') || $group === 'emailit') {
            if (!isset($this->performance_data['cache']['gets'])) {
                $this->performance_data['cache']['gets'] = 0;
            }
            $this->performance_data['cache']['gets']++;
        }
    }

    /**
     * Log performance data at shutdown
     */
    public function log_performance_data(): void
    {
        $end_time = microtime(true);
        $memory_end = memory_get_usage(true);
        $query_count_end = get_num_queries();

        $performance_summary = [
            'execution_time' => round($end_time - $this->start_time, 4),
            'memory_used' => $this->format_bytes($memory_end - $this->memory_start),
            'memory_peak' => $this->format_bytes(memory_get_peak_usage(true)),
            'queries_count' => $query_count_end - $this->query_count_start,
            'context' => $this->performance_data['context'] ?? 'unknown',
        ];

        // Add DpemailWP specific data
        if (!empty($this->performance_data['queries'])) {
            $performance_summary['dpemail_queries'] = \count($this->performance_data['queries']);
            $performance_summary['total_query_time'] = array_sum(array_column($this->performance_data['queries'], 'execution_time'));
        }

        if (!empty($this->performance_data['cache'])) {
            $performance_summary['cache_operations'] = $this->performance_data['cache'];
        }

        // Log performance data
        $this->logger->info('Performance data', $performance_summary);

        // Store for reporting
        $this->store_performance_metrics($performance_summary);

        // Check for performance issues
        $this->check_performance_thresholds($performance_summary);
    }

    /**
     * Store performance metrics for reporting
     */
    private function store_performance_metrics(array $metrics): void
    {
        $daily_metrics = get_option('dpemail_daily_performance_metrics', get_option('emailit_daily_performance_metrics', []));
        $today = date('Y-m-d');

        if (!isset($daily_metrics[$today])) {
            $daily_metrics[$today] = [
                'requests' => 0,
                'total_execution_time' => 0,
                'total_memory' => 0,
                'total_queries' => 0,
                'slow_queries' => 0,
                'cache_hits' => 0,
                'cache_misses' => 0,
            ];
        }

        $daily_metrics[$today]['requests']++;
        $daily_metrics[$today]['total_execution_time'] += $metrics['execution_time'];
        $daily_metrics[$today]['total_queries'] += $metrics['queries_count'];

        if (isset($metrics['dpemail_queries'])) {
            $daily_metrics[$today]['dpemail_queries'] = ($daily_metrics[$today]['dpemail_queries'] ?? 0) + $metrics['dpemail_queries'];
        }

        // Keep only last 30 days
        $cutoff_date = date('Y-m-d', strtotime('-30 days'));
        foreach (array_keys($daily_metrics) as $date) {
            if ($date < $cutoff_date) {
                unset($daily_metrics[$date]);
            }
        }

        update_option('dpemail_daily_performance_metrics', $daily_metrics, false);
    }

    /**
     * Check performance thresholds
     */
    private function check_performance_thresholds(array $metrics): void
    {
        $thresholds = [
            'execution_time' => 2.0, // 2 seconds
            'memory_peak_mb' => 256, // 256 MB
            'queries_count' => 100,  // 100 queries
            'dpemail_queries' => 50,  // 50 DpemailWP queries
        ];

        $alerts = [];

        // Check execution time
        if ($metrics['execution_time'] > $thresholds['execution_time']) {
            $alerts[] = [
                'type' => 'slow_execution',
                'value' => $metrics['execution_time'],
                'threshold' => $thresholds['execution_time'],
            ];
        }

        // Check memory usage
        $memory_peak_mb = $this->bytes_to_mb(memory_get_peak_usage(true));
        if ($memory_peak_mb > $thresholds['memory_peak_mb']) {
            $alerts[] = [
                'type' => 'high_memory',
                'value' => $memory_peak_mb,
                'threshold' => $thresholds['memory_peak_mb'],
            ];
        }

        // Check query count
        if ($metrics['queries_count'] > $thresholds['queries_count']) {
            $alerts[] = [
                'type' => 'too_many_queries',
                'value' => $metrics['queries_count'],
                'threshold' => $thresholds['queries_count'],
            ];
        }

        // Check DpemailWP query count
        if (isset($metrics['dpemail_queries']) && $metrics['dpemail_queries'] > $thresholds['dpemail_queries']) {
            $alerts[] = [
                'type' => 'too_many_dpemail_queries',
                'value' => $metrics['dpemail_queries'],
                'threshold' => $thresholds['dpemail_queries'],
            ];
        }

        // Trigger alerts
        foreach ($alerts as $alert) {
            $this->trigger_performance_alert($alert['type'], $alert);
        }
    }

    /**
     * Trigger performance alert
     */
    private function trigger_performance_alert(string $alert_type, array $data): void
    {
        $this->logger->warning('Performance alert triggered', [
            'alert_type' => $alert_type,
            'data' => $data,
        ]);

        // Store alert for admin dashboard
        $alerts = get_option('dpemail_performance_alerts', []);
        $alerts[] = [
            'type' => $alert_type,
            'data' => $data,
            'timestamp' => current_time('mysql'),
            'url' => $this->get_server_value('REQUEST_URI'),
            'user_agent' => $this->get_server_value('HTTP_USER_AGENT'),
        ];

        // Keep only last 100 alerts
        if (\count($alerts) > 100) {
            $alerts = \array_slice($alerts, -100);
        }

        update_option('dpemail_performance_alerts', $alerts, false);

        // Trigger action for external monitoring
        do_action('dpemail_performance_alert', $alert_type, $data);
    }

    /**
     * Output admin performance data
     */
    public function output_admin_performance_data(): void
    {
        if (!current_user_can('manage_options') || !get_option('dpemail_show_admin_performance', get_option('emailit_show_admin_performance', false))) {
            return;
        }

        $end_time = microtime(true);
        $execution_time = round($end_time - $this->start_time, 4);
        $memory_usage = $this->format_bytes(memory_get_usage(true));
        $queries_count = get_num_queries() - $this->query_count_start;

        ?>
        <div id="emailit-performance-monitor" style="position: fixed; bottom: 10px; right: 10px; background: rgba(0,0,0,0.8); color: white; padding: 10px; border-radius: 5px; font-size: 12px; z-index: 9999;">
            <strong>DpemailWP Performance</strong><br>
            Time: <?php echo $execution_time; ?>s<br>
            Memory: <?php echo $memory_usage; ?><br>
            Queries: <?php echo $queries_count; ?><br>
            <?php if (!empty($this->performance_data['queries'])): ?>
                DpemailWP Queries: <?php echo \count($this->performance_data['queries']); ?><br>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Output frontend performance data
     */
    public function output_frontend_performance_data(): void
    {
        if (!get_option('dpemail_show_frontend_performance', get_option('emailit_show_frontend_performance', false))) {
            return;
        }

        // Only show to administrators
        if (!current_user_can('manage_options')) {
            return;
        }

        $end_time = microtime(true);
        $execution_time = round($end_time - $this->start_time, 4);

        ?>
        <!-- DpemailWP Performance Data -->
        <script>
        console.log('DpemailWP Performance:', {
            execution_time: <?php echo $execution_time; ?>,
            memory_usage: '<?php echo $this->format_bytes(memory_get_usage(true)); ?>',
            queries: <?php echo get_num_queries() - $this->query_count_start; ?>,
            dpemail_queries: <?php echo \count($this->performance_data['queries'] ?? []); ?>
        });
        </script>
        <?php
    }

    /**
     * Generate daily performance report
     */
    public function generate_daily_performance_report(): void
    {
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $metrics = get_option('dpemail_daily_performance_metrics', get_option('emailit_daily_performance_metrics', []));

        if (!isset($metrics[$yesterday])) {
            return;
        }

        $daily_data = $metrics[$yesterday];

        // Calculate averages
        $avg_execution_time = $daily_data['requests'] > 0 ? $daily_data['total_execution_time'] / $daily_data['requests'] : 0;
        $avg_queries = $daily_data['requests'] > 0 ? $daily_data['total_queries'] / $daily_data['requests'] : 0;

        $report = [
            'date' => $yesterday,
            'requests' => $daily_data['requests'],
            'avg_execution_time' => round($avg_execution_time, 4),
            'avg_queries_per_request' => round($avg_queries, 2),
            'total_dpemail_queries' => $daily_data['dpemail_queries'] ?? 0,
            'performance_score' => $this->calculate_performance_score($daily_data),
        ];

        // Store report
        $reports = get_option('dpemail_performance_reports', get_option('emailit_performance_reports', []));
        $reports[$yesterday] = $report;

        // Keep only last 30 days
        $cutoff_date = date('Y-m-d', strtotime('-30 days'));
        foreach (array_keys($reports) as $date) {
            if ($date < $cutoff_date) {
                unset($reports[$date]);
            }
        }

        update_option('dpemail_performance_reports', $reports, false);

        $this->logger->info('Daily performance report generated', $report);

        // Check if performance has degraded
        $this->check_performance_trends($reports);
    }

    /**
     * Calculate performance score (0-100, higher is better)
     */
    private function calculate_performance_score($daily_data): float|int
    {
        $score = 100;

        // Penalize high execution time
        $avg_execution_time = $daily_data['requests'] > 0 ? $daily_data['total_execution_time'] / $daily_data['requests'] : 0;
        if ($avg_execution_time > 1.0) {
            $score -= min(50, ($avg_execution_time - 1.0) * 25);
        }

        // Penalize high query count
        $avg_queries = $daily_data['requests'] > 0 ? $daily_data['total_queries'] / $daily_data['requests'] : 0;
        if ($avg_queries > 50) {
            $score -= min(30, ($avg_queries - 50) * 0.5);
        }

        // Bonus for high cache hit rate
        if (isset($daily_data['cache_hits']) && isset($daily_data['cache_misses'])) {
            $total_cache_requests = $daily_data['cache_hits'] + $daily_data['cache_misses'];
            if ($total_cache_requests > 0) {
                $hit_rate = $daily_data['cache_hits'] / $total_cache_requests;
                if ($hit_rate > 0.8) {
                    $score += 10;
                }
            }
        }

        return max(0, min(100, round($score)));
    }

    /**
     * Check performance trends
     */
    private function check_performance_trends(array $reports): void
    {
        if (\count($reports) < 7) {
            return; // Need at least a week of data
        }

        $recent_reports = \array_slice($reports, -7, 7, true);
        $scores = array_column($recent_reports, 'performance_score');

        $avg_score = array_sum($scores) / \count($scores);

        // Alert if performance score is consistently low
        if ($avg_score < 70) {
            $this->trigger_performance_alert('poor_performance_trend', [
                'avg_score' => $avg_score,
                'period' => '7_days',
                'scores' => $scores,
            ]);
        }

        // Check for significant performance degradation
        if (\count($scores) >= 2) {
            $recent_avg = array_sum(\array_slice($scores, -3)) / 3;
            $older_avg = array_sum(\array_slice($scores, 0, 3)) / 3;

            if ($recent_avg < $older_avg - 20) {
                $this->trigger_performance_alert('performance_degradation', [
                    'recent_avg' => $recent_avg,
                    'older_avg' => $older_avg,
                    'degradation' => $older_avg - $recent_avg,
                ]);
            }
        }
    }

    /**
     * Get performance dashboard data
     */
    public function get_dashboard_data(): array
    {
        $metrics = get_option('dpemail_daily_performance_metrics', get_option('emailit_daily_performance_metrics', []));
        $reports = get_option('dpemail_performance_reports', get_option('emailit_performance_reports', []));
        $alerts = get_option('dpemail_performance_alerts', []);

        // Get recent alerts (last 24 hours)
        $recent_alerts = array_filter($alerts, fn($alert): bool => strtotime((string) $alert['timestamp']) > (time() - 86400));

        // Get current day metrics
        $today = date('Y-m-d');
        $today_metrics = $metrics[$today] ?? null;

        // Calculate trends
        $last_7_days = \array_slice($reports, -7, 7, true);
        $trend_data = [
            'performance_scores' => array_column($last_7_days, 'performance_score'),
            'avg_execution_times' => array_column($last_7_days, 'avg_execution_time'),
            'dates' => array_keys($last_7_days),
        ];

        return [
            'today_metrics' => $today_metrics,
            'recent_alerts' => \array_slice($recent_alerts, -10), // Last 10 alerts
            'trend_data' => $trend_data,
            'performance_summary' => $this->get_performance_summary($reports),
        ];
    }

    /**
     * Get performance summary
     */
    private function get_performance_summary($reports): ?array
    {
        if (empty($reports)) {
            return null;
        }

        $recent_reports = \array_slice($reports, -30, 30, true);
        $scores = array_column($recent_reports, 'performance_score');

        return [
            'avg_score' => round(array_sum($scores) / \count($scores), 1),
            'min_score' => min($scores),
            'max_score' => max($scores),
            'trend' => $this->calculate_trend($scores),
        ];
    }

    /**
     * Calculate performance trend
     */
    private function calculate_trend(array $scores): string
    {
        if (\count($scores) < 2) {
            return 'stable';
        }

        $first_half = \array_slice($scores, 0, \count($scores) / 2);
        $second_half = \array_slice($scores, \count($scores) / 2);

        $first_avg = array_sum($first_half) / \count($first_half);
        $second_avg = array_sum($second_half) / \count($second_half);

        $difference = $second_avg - $first_avg;
        if ($difference > 5) {
            return 'improving';
        }

        if ($difference < -5) {
            return 'declining';
        } else {
            return 'stable';
        }
    }

    /**
     * Utility functions
     */
    private function get_query_type($query): string
    {
        $query = strtoupper(trim((string) $query));
        if (str_starts_with($query, 'SELECT')) {
            return 'SELECT';
        }
        if (str_starts_with($query, 'INSERT')) {
            return 'INSERT';
        }
        if (str_starts_with($query, 'UPDATE')) {
            return 'UPDATE';
        }
        if (str_starts_with($query, 'DELETE')) {
            return 'DELETE';
        }
        return 'OTHER';
    }

    private function extract_table_name($query): ?string
    {
        if (preg_match('/(?:FROM|UPDATE|INTO)\s+(\w*(?:dpemail|emailit)_\w+)/i', (string) $query, $matches)) {
            return $matches[1];
        }
        return null;
    }

    private function get_page_type(): string
    {
        if (is_home()) {
            return 'home';
        }
        if (is_single()) {
            return 'single';
        }
        if (is_page()) {
            return 'page';
        }
        if (is_category()) {
            return 'category';
        }
        if (is_search()) {
            return 'search';
        }
        return 'other';
    }

    private function format_bytes(int|float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, \count($units) - 1);
        $bytes /= 1024 ** $pow;
        return round($bytes, 2) . ' ' . $units[$pow];
    }

    private function bytes_to_mb(int $bytes): float
    {
        return round($bytes / 1024 / 1024, 2);
    }

    private function get_server_value(string $key): string
    {
        if (!isset($_SERVER[$key])) {
            return '';
        }

        return sanitize_text_field(wp_unslash((string) $_SERVER[$key]));
    }
}
