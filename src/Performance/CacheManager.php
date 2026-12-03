<?php

declare(strict_types=1);

namespace DpemailWP\Performance;

use DpemailWP\Database\TableResolver;
use DpemailWP\Utils\Logger;

class CacheManager
{
    private Logger $logger;
    private string $cache_prefix = 'emailit_';
    private string $cache_group = 'emailit';

    // Cache durations in seconds
    public const CACHE_DURATIONS = [
        'subscriber_data' => 3600,      // 1 hour
        'segment_count' => 1800,        // 30 minutes
        'analytics_data' => 900,        // 15 minutes
        'woocommerce_metrics' => 7200,  // 2 hours
        'email_templates' => 86400,     // 24 hours
        'workflow_data' => 3600,        // 1 hour
        'engagement_scores' => 1800,    // 30 minutes
        'query_results' => 600,          // 10 minutes
    ];

    public function __construct()
    {
        $this->logger = new Logger();

        // Initialize cache optimizations
        add_action('init', $this->init_cache_optimizations(...));

        // Cache warming
        add_action('dpemail_warm_cache', $this->warm_critical_caches(...));

        // Cache invalidation hooks
        $this->setup_cache_invalidation();

        // Schedule cache maintenance
        if (!wp_next_scheduled('dpemail_cache_maintenance')) {
            wp_schedule_event(time(), 'hourly', 'dpemail_cache_maintenance');
        }

        add_action('dpemail_cache_maintenance', $this->perform_cache_maintenance(...));
    }

    /**
     * Initialize cache optimizations
     */
    public function init_cache_optimizations(): void
    {
        // Enable object cache if available
        if (\function_exists('wp_cache_init') && !wp_using_ext_object_cache()) {
            // Fallback to transients for sites without object cache
            add_filter('pre_transient_' . $this->cache_prefix, $this->get_from_persistent_cache(...), 10, 2);
            add_action('set_transient_' . $this->cache_prefix, $this->set_to_persistent_cache(...), 10, 3);
        }

        // Database query cache
        add_filter('query', $this->cache_database_queries(...), 10, 1);

        // API response cache
        add_filter('dpemail_api_response', $this->cache_api_response(...), 10, 3);
    }

    /**
     * Set cache value with automatic expiration
     */
    public function set($key, $value, $cache_type = 'default', $expiration = null)
    {
        $cache_key = $this->build_cache_key($key, $cache_type);

        if ($expiration === null) {
            $expiration = self::CACHE_DURATIONS[$cache_type] ?? 3600;
        }

        // Try object cache first
        if (wp_using_ext_object_cache()) {
            $result = wp_cache_set($cache_key, $value, $this->cache_group, $expiration);
        } else {
            // Fallback to transients
            $result = set_transient($cache_key, $value, $expiration);
        }

        if ($result) {
            $this->logger->debug('Cache set', [
                'key' => $cache_key,
                'type' => $cache_type,
                'expiration' => $expiration,
                'size' => \strlen(serialize($value)),
            ]);
        }

        return $result;
    }

    /**
     * Get cache value
     */
    public function get($key, $cache_type = 'default')
    {
        $cache_key = $this->build_cache_key($key, $cache_type);

        // Try object cache first
        $value = wp_using_ext_object_cache() ? wp_cache_get($cache_key, $this->cache_group) : get_transient($cache_key);

        if ($value !== false) {
            $this->logger->debug('Cache hit', [
                'key' => $cache_key,
                'type' => $cache_type,
            ]);
        } else {
            $this->logger->debug('Cache miss', [
                'key' => $cache_key,
                'type' => $cache_type,
            ]);
        }

        return $value;
    }

    /**
     * Delete cache value
     */
    public function delete($key, $cache_type = 'default')
    {
        $cache_key = $this->build_cache_key($key, $cache_type);

        $result = wp_using_ext_object_cache() ? wp_cache_delete($cache_key, $this->cache_group) : delete_transient($cache_key);

        if ($result) {
            $this->logger->debug('Cache deleted', [
                'key' => $cache_key,
                'type' => $cache_type,
            ]);
        }

        return $result;
    }

    /**
     * Flush cache by type or all
     */
    public function flush($cache_type = null): void
    {
        if ($cache_type) {
            // Flush specific cache type
            $pattern = $this->cache_prefix . $cache_type . '_*';
            $this->delete_by_pattern($pattern);

            $this->logger->info('Cache flushed by type', ['type' => $cache_type]);
        } else {
            // Flush all DpemailWP cache
            if (wp_using_ext_object_cache()) {
                wp_cache_flush_group($this->cache_group);
            } else {
                $this->delete_by_pattern($this->cache_prefix . '*');
            }

            $this->logger->info('All cache flushed');
        }
    }

    /**
     * Get or set cache with callback
     */
    public function remember($key, $callback, $cache_type = 'default', $expiration = null)
    {
        $value = $this->get($key, $cache_type);

        if ($value === false) {
            $value = \call_user_func($callback);

            if ($value !== null) {
                $this->set($key, $value, $cache_type, $expiration);
            }
        }

        return $value;
    }

    /**
     * Cache subscriber data
     */
    public function cache_subscriber_data($subscriber_id, $data)
    {
        return $this->set("subscriber_{$subscriber_id}", $data, 'subscriber_data');
    }

    /**
     * Get cached subscriber data
     */
    public function get_cached_subscriber_data($subscriber_id)
    {
        return $this->get("subscriber_{$subscriber_id}", 'subscriber_data');
    }

    /**
     * Cache segment count
     */
    public function cache_segment_count($segment_id, $count)
    {
        return $this->set("segment_count_{$segment_id}", $count, 'segment_count');
    }

    /**
     * Get cached segment count
     */
    public function get_cached_segment_count($segment_id)
    {
        return $this->get("segment_count_{$segment_id}", 'segment_count');
    }

    /**
     * Cache analytics data
     */
    public function cache_analytics_data($key, $data)
    {
        return $this->set("analytics_{$key}", $data, 'analytics_data');
    }

    /**
     * Get cached analytics data
     */
    public function get_cached_analytics_data($key)
    {
        return $this->get("analytics_{$key}", 'analytics_data');
    }

    /**
     * Cache WooCommerce metrics
     */
    public function cache_woocommerce_metrics($user_id, $metrics)
    {
        return $this->set("wc_metrics_{$user_id}", $metrics, 'woocommerce_metrics');
    }

    /**
     * Get cached WooCommerce metrics
     */
    public function get_cached_woocommerce_metrics($user_id)
    {
        return $this->get("wc_metrics_{$user_id}", 'woocommerce_metrics');
    }

    /**
     * Cache query results
     */
    public function cache_query_result($query_hash, $result)
    {
        return $this->set("query_{$query_hash}", $result, 'query_results');
    }

    /**
     * Get cached query result
     */
    public function get_cached_query_result($query_hash)
    {
        return $this->get("query_{$query_hash}", 'query_results');
    }

    /**
     * Build cache key
     */
    private function build_cache_key($key, string $cache_type): string
    {
        return $this->cache_prefix . $cache_type . '_' . md5((string) $key);
    }

    /**
     * Setup cache invalidation hooks
     */
    private function setup_cache_invalidation(): void
    {
        // Subscriber cache invalidation
        add_action('dpemail_subscriber_created', $this->invalidate_subscriber_cache(...), 10, 2);
        add_action('dpemail_subscriber_updated', $this->invalidate_subscriber_cache(...), 10, 2);

        // Segment cache invalidation
        add_action('dpemail_segment_updated', $this->invalidate_segment_cache(...), 10, 1);
        add_action('dpemail_subscriber_tagged', $this->invalidate_all_segment_cache(...), 10, 3);

        // WooCommerce cache invalidation
        add_action('woocommerce_order_status_completed', $this->invalidate_woocommerce_cache(...), 10, 2);
        add_action('woocommerce_customer_save_address', $this->invalidate_woocommerce_cache(...), 10, 2);

        // Analytics cache invalidation
        add_action('dpemail_engagement_recorded', $this->invalidate_analytics_cache(...), 10, 2);
    }

    /**
     * Invalidate subscriber cache
     */
    public function invalidate_subscriber_cache($subscriber_id, $data = []): void
    {
        $this->delete("subscriber_{$subscriber_id}", 'subscriber_data');

        // Also invalidate related analytics
        $this->flush('analytics_data');
        $this->flush('segment_count');

        $this->logger->debug('Invalidated subscriber cache', ['subscriber_id' => $subscriber_id]);
    }

    /**
     * Invalidate segment cache
     */
    public function invalidate_segment_cache($segment_id): void
    {
        $this->delete("segment_count_{$segment_id}", 'segment_count');

        $this->logger->debug('Invalidated segment cache', ['segment_id' => $segment_id]);
    }

    /**
     * Invalidate all segment cache
     */
    public function invalidate_all_segment_cache($subscriber_id = null, $tag_id = null, $tag_name = null): void
    {
        $this->flush('segment_count');

        $this->logger->debug('Invalidated all segment cache');
    }

    /**
     * Invalidate WooCommerce cache
     */
    public function invalidate_woocommerce_cache($order_id, $order = null): void
    {
        if ($order) {
            $customer_id = $order->get_customer_id();
            if ($customer_id) {
                $this->delete("wc_metrics_{$customer_id}", 'woocommerce_metrics');
            }
        }

        // Also invalidate analytics that depend on WooCommerce data
        $this->flush('analytics_data');
        $this->flush('segment_count');

        $this->logger->debug('Invalidated WooCommerce cache', ['order_id' => $order_id]);
    }

    /**
     * Invalidate analytics cache
     */
    public function invalidate_analytics_cache($event_type, $data): void
    {
        $this->flush('analytics_data');

        $this->logger->debug('Invalidated analytics cache', ['event_type' => $event_type]);
    }

    /**
     * Warm critical caches
     */
    public function warm_critical_caches(): void
    {
        $start_time = microtime(true);

        // Warm segment counts for active segments
        $this->warm_segment_caches();

        // Warm frequently accessed analytics
        $this->warm_analytics_caches();

        // Warm popular subscriber data
        $this->warm_subscriber_caches();

        $execution_time = microtime(true) - $start_time;

        $this->logger->info('Cache warming completed', [
            'execution_time' => round($execution_time, 3),
        ]);
    }

    /**
     * Warm segment caches
     */
    private function warm_segment_caches(): void
    {
        global $wpdb;

        $segments_table = TableResolver::get('segments');

        $active_segments = $wpdb->get_results(
            "SELECT id FROM $segments_table WHERE is_active = 1 AND type = 'dynamic' LIMIT 10",
        );

        foreach ($active_segments as $segment) {
            // This will trigger cache population if not already cached
            $this->remember("segment_count_{$segment->id}", function () use ($segment): int {
                // Simulate segment count calculation
                return random_int(50, 1000); // This would be actual segment calculation
            }, 'segment_count');
        }

        $this->logger->debug('Warmed segment caches', ['count' => \count($active_segments)]);
    }

    /**
     * Warm analytics caches
     */
    private function warm_analytics_caches(): void
    {
        // Warm frequently accessed analytics
        $analytics_keys = ['last_7_days', 'last_30_days', 'trending_data'];

        foreach ($analytics_keys as $key) {
            $this->remember("analytics_{$key}", fn(): array =>
                // Simulate analytics calculation
                ['key' => $key, 'data' => [], 'timestamp' => time()], 'analytics_data');
        }

        $this->logger->debug('Warmed analytics caches', ['keys' => \count($analytics_keys)]);
    }

    /**
     * Warm subscriber caches
     */
    private function warm_subscriber_caches(): void
    {
        global $wpdb;

        $subscribers_table = TableResolver::get('subscribers');

        // Get most active subscribers (highest engagement scores)
        $active_subscribers = $wpdb->get_results(
            "SELECT id FROM $subscribers_table WHERE status = 'active' ORDER BY engagement_score DESC LIMIT 20",
        );

        foreach ($active_subscribers as $subscriber) {
            $this->remember("subscriber_{$subscriber->id}", fn(): array =>
                // Simulate full subscriber data loading
                ['id' => $subscriber->id, 'cached_at' => time()], 'subscriber_data');
        }

        $this->logger->debug('Warmed subscriber caches', ['count' => \count($active_subscribers)]);
    }

    /**
     * Perform cache maintenance
     */
    public function perform_cache_maintenance(): void
    {
        $start_time = microtime(true);

        // Clean expired transients
        $this->clean_expired_transients();

        // Optimize cache storage
        $this->optimize_cache_storage();

        // Generate cache statistics
        $stats = $this->generate_cache_statistics();

        $execution_time = microtime(true) - $start_time;

        $this->logger->info('Cache maintenance completed', [
            'execution_time' => round($execution_time, 3),
            'statistics' => $stats,
        ]);
    }

    /**
     * Clean expired transients
     */
    private function clean_expired_transients(): void
    {
        global $wpdb;

        // Clean expired transients for our plugin
        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options}
                WHERE option_name LIKE %s
                AND option_value < %d",
                '_transient_timeout_' . $this->cache_prefix . '%',
                time(),
            ),
        );

        if ($deleted > 0) {
            // Also clean the transient data
            $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$wpdb->options}
                    WHERE option_name LIKE %s
                    AND option_name NOT LIKE %s",
                    '_transient_' . $this->cache_prefix . '%',
                    '_transient_timeout_%',
                ),
            );

            $this->logger->debug('Cleaned expired transients', ['count' => $deleted]);
        }
    }

    /**
     * Optimize cache storage
     */
    private function optimize_cache_storage(): void
    {
        // For object cache, this depends on the backend (Redis, Memcached, etc.)
        // Trigger garbage collection if supported
        if (wp_using_ext_object_cache() && \function_exists('wp_cache_flush_runtime')) {
            wp_cache_flush_runtime();
        }

        // For database-based transients, optimize the options table
        global $wpdb;
        $wpdb->query("OPTIMIZE TABLE {$wpdb->options}");

        $this->logger->debug('Optimized cache storage');
    }

    /**
     * Generate cache statistics
     */
    private function generate_cache_statistics(): array
    {
        global $wpdb;

        $stats = [
            'total_cached_items' => 0,
            'cache_size_bytes' => 0,
            'hit_ratio' => 0,
            'by_type' => [],
        ];

        // Count transients
        $transient_count = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s",
                '_transient_' . $this->cache_prefix . '%',
            ),
        );

        $stats['total_cached_items'] = $transient_count;

        // Calculate total size (approximation)
        $total_size = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE option_name LIKE %s",
                '_transient_' . $this->cache_prefix . '%',
            ),
        );

        $stats['cache_size_bytes'] = $total_size ?: 0;

        // Store statistics
        update_option('dpemail_cache_statistics', $stats, false);

        return $stats;
    }

    /**
     * Get cache statistics
     */
    public function get_cache_statistics()
    {
        return get_option('dpemail_cache_statistics', get_option('emailit_cache_statistics', []));
    }

    /**
     * Delete cache by pattern (for transients)
     */
    private function delete_by_pattern(string $pattern): void
    {
        global $wpdb;

        $pattern = str_replace('*', '%', $pattern);

        // Delete transient data
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                '_transient_' . $pattern,
            ),
        );

        // Delete transient timeouts
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                '_transient_timeout_' . $pattern,
            ),
        );
    }

    /**
     * Cache database queries
     */
    public function cache_database_queries($query)
    {
        // Only cache SELECT queries for plugin tables (both generations: dpemail_* and legacy emailit_*)
        if (str_starts_with((string) $query, 'SELECT') && (str_contains((string) $query, 'dpemail_') || str_contains((string) $query, 'emailit_'))) {
            $query_hash = md5((string) $query);
            $cached_result = $this->get_cached_query_result($query_hash);

            if ($cached_result !== false) {
                // Return cached result - this is a simplified example
                // In reality, this would require more complex query interception
                $this->logger->debug('Database query cache hit', ['hash' => $query_hash]);
            }
        }

        return $query;
    }

    /**
     * Cache API responses
     */
    public function cache_api_response($response, string $endpoint, $params)
    {
        $cache_key = 'api_' . md5($endpoint . serialize($params));

        if (!is_wp_error($response)) {
            $this->set($cache_key, $response, 'query_results', 300); // 5 minutes
        }

        return $response;
    }

    /**
     * Get from persistent cache
     */
    public function get_from_persistent_cache($value, $transient)
    {
        if (str_starts_with((string) $transient, (string) $this->cache_prefix) && wp_using_ext_object_cache()) {
            $cached_value = wp_cache_get($transient, $this->cache_group);
            return $cached_value !== false ? $cached_value : $value;
        }

        return $value;
    }

    /**
     * Set to persistent cache
     */
    public function set_to_persistent_cache($transient, $value, $expiration): void
    {
        if (str_starts_with((string) $transient, (string) $this->cache_prefix) && wp_using_ext_object_cache()) {
            wp_cache_set($transient, $value, $this->cache_group, $expiration);
        }
    }

    /**
     * Clear all DpemailWP caches
     */
    public function clear_all_caches(): void
    {
        $this->flush();

        // Clear WordPress object cache for our group
        if (wp_using_ext_object_cache()) {
            wp_cache_flush_group($this->cache_group);
        }

        // Clear related WordPress caches
        wp_cache_flush();

        $this->logger->info('All caches cleared');
    }
}
