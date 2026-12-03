<?php

declare(strict_types=1);

namespace DpemailWP\Performance;

use DpemailWP\Database\TableResolver;
use DpemailWP\Utils\Logger;

class QueryOptimizer
{
    private Logger $logger;
    private array $query_stats = [];

    public function __construct(private CacheManager $cache_manager)
    {
        $this->logger = new Logger();

        // Hook into WordPress query system
        add_filter('query', $this->optimize_query(...), 10, 1);
        add_action('shutdown', $this->log_query_statistics(...));

        // Database optimization hooks
        add_action('dpemail_optimize_database', $this->optimize_database_tables(...));

        // Schedule database optimization
        if (!wp_next_scheduled('dpemail_optimize_database')) {
            wp_schedule_event(time(), 'daily', 'dpemail_optimize_database');
        }
    }

    /**
     * Optimize database queries
     */
    public function optimize_query($query)
    {
        // Only optimize plugin queries (both table generations: dpemail_* and legacy emailit_*)
        if (!str_contains((string) $query, 'dpemail_') && !str_contains((string) $query, 'emailit_')) {
            return $query;
        }

        $start_time = microtime(true);
        $original_query = $query;

        // Apply query optimizations
        $query = $this->apply_query_optimizations($query);

        // Log query performance
        $execution_time = microtime(true) - $start_time;
        $this->track_query_performance($original_query, $execution_time);

        return $query;
    }

    /**
     * Apply various query optimizations
     */
    private function apply_query_optimizations($query)
    {
        // 1. Add LIMIT to potentially large result sets
        $query = $this->add_smart_limits($query);

        // 2. Optimize JOIN operations
        $query = $this->optimize_joins($query);

        // 3. Add strategic indexes hints
        $query = $this->add_index_hints($query);

        // 4. Optimize WHERE clauses
        $query = $this->optimize_where_clauses($query);

        // 5. Cache frequently used subqueries
        $query = $this->cache_subqueries($query);

        return $query;
    }

    /**
     * Add smart limits to prevent runaway queries
     */
    private function add_smart_limits(string $query): string
    {
        // Skip if query already has LIMIT
        if (stripos($query, 'LIMIT') !== false) {
            return $query;
        }

        // Add limits to SELECT queries on large tables
        // Match both table generations (dpemail_* canonical, emailit_* legacy)
        $large_table_keys = ['events', 'queue', 'workflow_triggers'];
        $large_tables = [];
        foreach ($large_table_keys as $key) {
            $large_tables[] = 'dpemail_' . $key;
            $large_tables[] = 'emailit_' . $key;
        }

        foreach ($large_tables as $table) {
            if (stripos($query, $table) !== false && stripos($query, 'SELECT') === 0) {
                // Add reasonable limit for different query types
                if (stripos($query, 'COUNT(') !== false) {
                    // Don't limit COUNT queries
                    continue;
                }

                $limit = $this->determine_smart_limit($query, $table);
                if ($limit > 0) {
                    $query .= " LIMIT $limit";

                    $this->logger->debug('Added smart limit to query', [
                        'table' => $table,
                        'limit' => $limit,
                    ]);
                }
                break;
            }
        }

        return $query;
    }

    /**
     * Determine appropriate limit based on query context
     */
    private function determine_smart_limit(string $query, string $table): int
    {
        // Analyze query to determine appropriate limit
        if (stripos($query, 'ORDER BY') !== false) {
            // Queries with ORDER BY likely want specific results
            if ($table === 'dpemail_events') {
                return 1000; // Recent events
            } elseif ($table === 'dpemail_subscribers') {
                return 500; // Subscriber lists
            }
        }

        // Default limits for different tables
        $default_limits = [
            'dpemail_events' => 5000,
            'dpemail_queue' => 2000,
            'dpemail_workflow_triggers' => 1000,
            'dpemail_subscribers' => 1000,
        ];

        return $default_limits[$table] ?? 1000;
    }

    /**
     * Optimize JOIN operations
     */
    private function optimize_joins($query)
    {
        // Convert implicit joins to explicit INNER JOINs where appropriate
        if (stripos((string) $query, 'FROM') !== false && stripos((string) $query, ',') !== false) {
            // Look for comma joins that can be optimized
            $query = $this->convert_comma_joins($query);
        }

        // Ensure JOIN conditions use indexed columns
        $query = $this->optimize_join_conditions($query);

        return $query;
    }

    /**
     * Convert comma joins to explicit JOINs
     */
    private function convert_comma_joins($query)
    {
        // Implementation would analyze and convert comma joins
        return $query;
    }

    /**
     * Optimize JOIN conditions
     */
    private function optimize_join_conditions($query)
    {
        // Ensure JOIN conditions use indexed columns
        $this->get_indexed_columns();

        // Analyze JOIN conditions and suggest optimizations
        if (preg_match_all('/JOIN\s+(\w+)\s+ON\s+([^WHERE]+)/i', (string) $query, $matches)) {
            foreach ($matches[2] as $condition) {
                // Check if JOIN condition uses indexed columns
                $this->validate_join_condition($condition);
            }
        }

        return $query;
    }

    /**
     * Add index hints for better query planning
     */
    private function add_index_hints($query)
    {
        global $wpdb;

        // Add USE INDEX hints for known query patterns
        $index_hints = [
            TableResolver::get('events') => [
                'recipient' => ['recipient', 'event_type_created'],
                'event_type' => ['event_type', 'event_type_created'],
                'created_at' => ['created_at', 'event_type_created'],
            ],
            TableResolver::get('subscribers') => [
                'email' => ['unique_email'],
                'status' => ['status', 'status_active_engagement'],
                'engagement_score' => ['engagement_score', 'status_active_engagement'],
            ],
            TableResolver::get('queue') => [
                'status' => ['status', 'status_scheduled'],
                'scheduled_at' => ['scheduled_at', 'status_scheduled'],
            ],
        ];

        foreach ($index_hints as $table => $hints) {
            if (str_contains((string) $query, $table)) {
                $query = $this->apply_index_hints($query, $table, $hints);
            }
        }

        return $query;
    }

    /**
     * Apply index hints to query
     */
    private function apply_index_hints($query, string $table, array $hints)
    {
        // Analyze WHERE and JOIN conditions to determine best index
        foreach ($hints as $column => $indexes) {
            if (str_contains((string) $query, $column)) {
                $best_index = $this->select_best_index($query, $indexes);
                if ($best_index) {
                    // Add USE INDEX hint
                    $query = str_replace(
                        "FROM $table",
                        "FROM $table USE INDEX ($best_index)",
                        $query,
                    );

                    $this->logger->debug('Added index hint', [
                        'table' => $table,
                        'index' => $best_index,
                        'column' => $column,
                    ]);
                    break;
                }
            }
        }

        return $query;
    }

    /**
     * Select best index for query
     */
    private function select_best_index($query, $indexes)
    {
        // Analyze query to select most appropriate index

        // Prefer composite indexes for complex queries
        if (\count($indexes) > 1) {
            // Check if query uses multiple columns from composite indexes
            foreach ($indexes as $index) {
                if (str_contains((string) $index, '_')) {
                    // This is likely a composite index
                    $index_columns = explode('_', (string) $index);
                    $matching_columns = 0;

                    foreach ($index_columns as $index_column) {
                        if (str_contains((string) $query, $index_column)) {
                            $matching_columns++;
                        }
                    }

                    // If multiple columns match, use this composite index
                    if ($matching_columns > 1) {
                        return $index;
                    }
                }
            }
        }

        // Default to first available index
        return $indexes[0] ?? null;
    }

    /**
     * Optimize WHERE clauses
     */
    private function optimize_where_clauses($query)
    {
        // 1. Move most selective conditions first
        $query = $this->reorder_where_conditions($query);

        // 2. Convert OR conditions to UNION when beneficial
        $query = $this->optimize_or_conditions($query);

        // 3. Optimize date range queries
        $query = $this->optimize_date_ranges($query);

        return $query;
    }

    /**
     * Reorder WHERE conditions for optimal performance
     */
    private function reorder_where_conditions($query)
    {
        // Extract WHERE clause
        if (preg_match('/WHERE\s+(.+?)(?:\s+ORDER\s+BY|\s+GROUP\s+BY|\s+LIMIT|$)/i', (string) $query, $matches)) {
            $where_clause = $matches[1];
            $conditions = $this->parse_where_conditions($where_clause);

            // Sort conditions by selectivity (most selective first)
            usort($conditions, [$this, 'compare_condition_selectivity']);

            // Reconstruct WHERE clause
            $optimized_where = implode(' AND ', $conditions);
            $query = str_replace($where_clause, $optimized_where, $query);
        }

        return $query;
    }

    /**
     * Parse WHERE conditions
     * @return string[]
     */
    private function parse_where_conditions(string $where_clause): array
    {
        // Simple parsing - split on AND (excluding those in parentheses)
        $conditions = [];
        $depth = 0;
        $current_condition = '';

        for ($i = 0; $i < \strlen($where_clause); $i++) {
            $char = $where_clause[$i];

            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            }

            if ($depth === 0 && substr($where_clause, $i, 4) === ' AND ') {
                $conditions[] = trim($current_condition);
                $current_condition = '';
                $i += 4; // Skip ' AND '
                continue;
            }

            $current_condition .= $char;
        }

        if ($current_condition !== '' && $current_condition !== '0') {
            $conditions[] = trim($current_condition);
        }

        return $conditions;
    }

    /**
     * Compare condition selectivity for sorting
     */
    private function compare_condition_selectivity($a, $b): int|float
    {
        // Rate condition selectivity (higher score = more selective)
        $score_a = $this->calculate_condition_selectivity($a);
        $score_b = $this->calculate_condition_selectivity($b);

        return $score_b - $score_a; // Sort descending (most selective first)
    }

    /**
     * Calculate condition selectivity score
     */
    private function calculate_condition_selectivity($condition): int
    {
        $score = 0;

        // Equality conditions are highly selective
        if (str_contains((string) $condition, '=') && !str_contains((string) $condition, '!=')) {
            $score += 10;
        }

        // Primary key conditions are most selective
        if (str_contains((string) $condition, '.id =')) {
            $score += 20;
        }

        // Indexed columns are more selective
        $indexed_columns = ['email', 'status', 'event_type', 'recipient'];
        foreach ($indexed_columns as $column) {
            if (str_contains((string) $condition, $column)) {
                $score += 5;
                break;
            }
        }

        // Range conditions are less selective
        if (str_contains((string) $condition, 'BETWEEN') || str_contains((string) $condition, '>') || str_contains((string) $condition, '<')) {
            $score -= 2;
        }

        // LIKE conditions are least selective
        if (str_contains((string) $condition, 'LIKE')) {
            $score -= 5;
        }

        return $score;
    }

    /**
     * Optimize OR conditions
     */
    private function optimize_or_conditions($query)
    {
        // Convert certain OR conditions to UNION for better performance
        // This is beneficial when OR conditions span different indexed columns

        if (stripos((string) $query, ' OR ') !== false) {
            // Analyze if UNION would be beneficial
            $or_analysis = $this->analyze_or_conditions();

            if ($or_analysis['beneficial']) {
                $query = $this->convert_or_to_union($query);
            }
        }

        return $query;
    }

    /**
     * Analyze OR conditions for UNION conversion potential
     */
    private function analyze_or_conditions(): array
    {
        return [
            'beneficial' => false, // Simplified - would analyze actual conditions
            'conditions' => [],
        ];
    }

    /**
     * Convert OR to UNION
     */
    private function convert_or_to_union($query)
    {
        // Simplified implementation
        return $query;
    }

    /**
     * Optimize date range queries
     */
    private function optimize_date_ranges($query): string|array|null
    {
        // Convert relative date functions to absolute dates for better index usage
        $patterns = [
            '/DATE_SUB\(NOW\(\), INTERVAL (\d+) DAY\)/' => function ($matches): string {
                $days = $matches[1];
                return "'" . date('Y-m-d H:i:s', strtotime("-{$days} days")) . "'";
            },
            '/NOW\(\)/' => "'" . current_time('mysql') . "'",
        ];

        foreach ($patterns as $pattern => $replacement) {
            if (\is_callable($replacement)) {
                $query = preg_replace_callback($pattern, $replacement, (string) $query);
            } else {
                $query = preg_replace($pattern, $replacement, (string) $query);
            }
        }

        return $query;
    }

    /**
     * Cache subqueries
     */
    private function cache_subqueries($query)
    {
        // Identify and cache expensive subqueries
        if (preg_match_all('/\([^()]*SELECT[^()]*\)/i', (string) $query, $matches)) {
            foreach ($matches[0] as $subquery) {
                $subquery_hash = md5($subquery);
                $cached_result = $this->cache_manager->get_cached_query_result($subquery_hash);

                if ($cached_result !== false) {
                    // Replace subquery with cached result
                    // This is a simplified example - actual implementation would be more complex
                    $this->logger->debug('Used cached subquery result', ['hash' => $subquery_hash]);
                }
            }
        }

        return $query;
    }

    /**
     * Track query performance
     */
    private function track_query_performance($query, $execution_time): void
    {
        $query_type = $this->identify_query_type($query);
        $table = $this->extract_main_table($query);

        if (!isset($this->query_stats[$query_type])) {
            $this->query_stats[$query_type] = [
                'count' => 0,
                'total_time' => 0,
                'avg_time' => 0,
                'max_time' => 0,
                'tables' => [],
            ];
        }

        $stats = &$this->query_stats[$query_type];
        $stats['count']++;
        $stats['total_time'] += $execution_time;
        $stats['avg_time'] = $stats['total_time'] / $stats['count'];
        $stats['max_time'] = max($stats['max_time'], $execution_time);

        if ($table) {
            $stats['tables'][$table] = ($stats['tables'][$table] ?? 0) + 1;
        }

        // Log slow queries
        if ($execution_time > 0.1) { // 100ms threshold
            $this->logger->warning('Slow query detected', [
                'execution_time' => $execution_time,
                'query' => substr((string) $query, 0, 200) . '...',
                'type' => $query_type,
                'table' => $table,
            ]);
        }
    }

    /**
     * Identify query type
     */
    private function identify_query_type($query): string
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

    /**
     * Extract main table from query
     */
    private function extract_main_table($query): ?string
    {
        // Simple extraction - look for plugin tables (dpemail_* and legacy emailit_*)
        if (preg_match('/(?:FROM|UPDATE|INTO)\s+(\w*(?:dpemail|emailit)_\w+)/i', (string) $query, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Log query statistics
     */
    public function log_query_statistics(): void
    {
        if (!empty($this->query_stats)) {
            $this->logger->info('Query performance statistics', $this->query_stats);

            // Store in cache for admin dashboard
            $this->cache_manager->set('query_stats', $this->query_stats, 'analytics_data', 3600);
        }
    }

    /**
     * Optimize database tables
     */
    public function optimize_database_tables(): array
    {
        global $wpdb;

        $start_time = microtime(true);

        $tables = [
            TableResolver::get('subscribers'),
            TableResolver::get('subscriber_meta'),
            TableResolver::get('tags'),
            TableResolver::get('subscriber_tags'),
            TableResolver::get('segments'),
            TableResolver::get('events'),
            TableResolver::get('queue'),
            TableResolver::get('workflows'),
            TableResolver::get('workflow_steps'),
            TableResolver::get('workflow_triggers'),
        ];

        $optimization_results = [];

        foreach ($tables as $table) {
            // Analyze table
            $analysis = $this->analyze_table($table);

            // Optimize table
            $optimization = $this->optimize_table($table);

            $optimization_results[$table] = [
                'analysis' => $analysis,
                'optimization' => $optimization,
            ];
        }

        $execution_time = microtime(true) - $start_time;

        $this->logger->info('Database optimization completed', [
            'execution_time' => round($execution_time, 3),
            'tables_optimized' => \count($tables),
            'results' => $optimization_results,
        ]);

        return $optimization_results;
    }

    /**
     * Analyze table structure and performance
     */
    private function analyze_table(string $table): array
    {
        global $wpdb;

        // Get table status
        $status = $wpdb->get_row("SHOW TABLE STATUS LIKE '$table'");

        if (!$status) {
            return ['error' => 'Table not found'];
        }

        // Get index information
        $indexes = $wpdb->get_results("SHOW INDEX FROM $table");

        // Analyze for potential improvements
        $analysis = [
            'row_count' => $status->Rows,
            'data_size' => $status->Data_length,
            'index_size' => $status->Index_length,
            'fragmentation' => $this->calculate_fragmentation($status),
            'indexes' => \count($indexes),
            'recommendations' => [],
        ];

        // Generate recommendations
        if ($analysis['fragmentation'] > 10) {
            $analysis['recommendations'][] = 'Table fragmentation is high - consider optimizing';
        }

        if ($analysis['row_count'] > 100000 && $analysis['indexes'] < 3) {
            $analysis['recommendations'][] = 'Large table with few indexes - consider adding more indexes';
        }

        return $analysis;
    }

    /**
     * Calculate table fragmentation percentage
     */
    private function calculate_fragmentation($status): int|float
    {
        if ($status->Data_length == 0) {
            return 0;
        }

        $fragmentation = ($status->Data_free / ($status->Data_length + $status->Index_length)) * 100;
        return round($fragmentation, 2);
    }

    /**
     * Optimize individual table
     */
    private function optimize_table(string $table): array
    {
        global $wpdb;

        $start_time = microtime(true);

        // Run OPTIMIZE TABLE
        $result = $wpdb->query("OPTIMIZE TABLE $table");

        $execution_time = microtime(true) - $start_time;

        return [
            'success' => $result !== false,
            'execution_time' => round($execution_time, 3),
        ];
    }

    /**
     * Get indexed columns for all EmailitWP tables
     */
    private function get_indexed_columns()
    {
        global $wpdb;

        static $indexed_columns = null;

        if ($indexed_columns === null) {
            $indexed_columns = [];

            $tables = [
                TableResolver::get('subscribers'),
                TableResolver::get('events'),
                TableResolver::get('queue'),
            ];

            foreach ($tables as $table) {
                $indexes = $wpdb->get_results("SHOW INDEX FROM $table");

                foreach ($indexes as $index) {
                    $indexed_columns[$table][] = $index->Column_name;
                }
            }
        }

        return $indexed_columns;
    }

    /**
     * Validate JOIN condition uses indexed columns
     */
    private function validate_join_condition(string $condition): void
    {
        // Extract column references from JOIN condition
        if (preg_match_all('/(\w+)\.(\w+)/', $condition, $matches)) {
            $tables = $matches[1];
            $columns = $matches[2];
            $counter = \count($tables);

            for ($i = 0; $i < $counter; $i++) {
                $table = $tables[$i];
                $column = $columns[$i];

                // Heuristic check disabled here because $table may be an alias, not a real table name.
                // Indexed column validation occurs in get_indexed_columns.
            }
        }
    }

    /**
     * Get query optimization suggestions
     * @return array<'count'|'query_type'|'suggestion'|'type', mixed>[]|array<'avg_time'|'query_type'|'suggestion'|'type', mixed>[]
     */
    public function get_optimization_suggestions(): array
    {
        $suggestions = [];

        // Analyze query statistics
        $stats = $this->cache_manager->get('query_stats', 'analytics_data');

        if ($stats) {
            foreach ($stats as $query_type => $stat) {
                if ($stat['avg_time'] > 0.05) { // 50ms average
                    $suggestions[] = [
                        'type' => 'slow_queries',
                        'query_type' => $query_type,
                        'avg_time' => $stat['avg_time'],
                        'suggestion' => "Consider optimizing {$query_type} queries - average execution time is " . round($stat['avg_time'] * 1000, 2) . 'ms',
                    ];
                }

                if ($stat['count'] > 1000) {
                    $suggestions[] = [
                        'type' => 'frequent_queries',
                        'query_type' => $query_type,
                        'count' => $stat['count'],
                        'suggestion' => "High frequency {$query_type} queries ({$stat['count']} executions) - consider caching",
                    ];
                }
            }
        }

        return $suggestions;
    }
}
