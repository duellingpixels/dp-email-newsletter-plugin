<?php

declare(strict_types=1);

namespace DpemailWP\Utils;

use DpemailWP\Database\TableResolver;
use Exception;

class Logger
{
    private const LOG_LEVEL_ERROR = 'error';
    private const LOG_LEVEL_WARNING = 'warning';
    private const LOG_LEVEL_INFO = 'info';
    private const LOG_LEVEL_DEBUG = 'debug';

    public function error($message, $context = []): void
    {
        $this->log(self::LOG_LEVEL_ERROR, $message, $context);
    }

    public function warning($message, $context = []): void
    {
        $this->log(self::LOG_LEVEL_WARNING, $message, $context);
    }

    public function info($message, $context = []): void
    {
        if ($this->should_log(self::LOG_LEVEL_INFO)) {
            $this->log(self::LOG_LEVEL_INFO, $message, $context);
        }
    }

    public function debug($message, $context = []): void
    {
        if (\defined('WP_DEBUG') && WP_DEBUG && $this->should_log(self::LOG_LEVEL_DEBUG)) {
            $this->log(self::LOG_LEVEL_DEBUG, $message, $context);
        }
    }

    private function should_log(string $level): bool
    {
        // Order of severity
        $order = [
            self::LOG_LEVEL_ERROR => 0,
            self::LOG_LEVEL_WARNING => 1,
            self::LOG_LEVEL_INFO => 2,
            self::LOG_LEVEL_DEBUG => 3,
        ];
        // Default to warning in production, info in debug
        $settings = get_option('dpemail_wp_settings', []);
        $configured = $settings['log_level'] ?? null; // 'error' | 'warning' | 'info' | 'debug'
        $min = $configured ?: (\defined('WP_DEBUG') && WP_DEBUG ? self::LOG_LEVEL_INFO : self::LOG_LEVEL_WARNING);
        // Allow filter override
        $min = apply_filters('dpemail_wp_log_min_level', $min);
        $min = isset($order[$min]) ? $min : self::LOG_LEVEL_WARNING;
        return $order[$level] <= $order[$min];
    }

    private function log(string $level, $message, $context = []): void
    {
        $log_entry = [
            'timestamp' => current_time('mysql'),
            'level' => $level,
            'message' => $message,
            'context' => $context,
            'plugin' => 'dp-email-newsletter',
        ];

        // Only write INFO/DEBUG to error_log when WP_DEBUG is on.
        // WARNING and ERROR always go to error_log.
        $write_to_error_log = ($level === self::LOG_LEVEL_ERROR || $level === self::LOG_LEVEL_WARNING)
            || (\defined('WP_DEBUG') && WP_DEBUG);

        if ($write_to_error_log && \function_exists('error_log')) {
            $formatted_message = \sprintf(
                '[%s] Dpemail WP [%s]: %s %s',
                $log_entry['timestamp'],
                strtoupper($level),
                $message,
                empty($context) ? '' : json_encode($context),
            );

            error_log($formatted_message);
        }

        // Store critical errors in database for admin review
        if ($level === self::LOG_LEVEL_ERROR) {
            $this->store_error_in_database($log_entry);
        }

        // Allow other plugins to hook into logging
        do_action('dpemail_wp_log', $log_entry);
    }

    private function store_error_in_database(array $log_entry): void
    {
        global $wpdb;

        // Only try to store in database if wpdb is available
        if (!$wpdb || !\is_object($wpdb)) {
            return;
        }

        $table_name = TableResolver::get('events');

        // Check if table exists
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") !== $table_name) {
            return;
        }

        try {
            $wpdb->insert(
                $table_name,
                [
                    'email_id' => 'system-error-' . uniqid(),
                    'event_type' => 'system_error',
                    'event_data' => wp_json_encode($log_entry),
                    'recipient' => 'system',
                    'subject' => 'System Error: ' . $log_entry['message'],
                    'created_at' => $log_entry['timestamp'],
                ],
                ['%s', '%s', '%s', '%s', '%s', '%s'],
            );
        } catch (Exception $e) {
            // If database insert fails, just log to error_log
            error_log('DpemailWP Logger: Failed to store error in database: ' . $e->getMessage());
        }
    }

    public static function get_recent_errors($limit = 50)
    {
        global $wpdb;

        // Only try to access database if wpdb is available
        if (!$wpdb || !\is_object($wpdb)) {
            return [];
        }

        $table_name = TableResolver::get('events');

        // Check if table exists
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") !== $table_name) {
            return [];
        }

        try {
            $results = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM $table_name
                    WHERE event_type = 'system_error'
                    ORDER BY created_at DESC
                    LIMIT %d",
                    $limit,
                ),
            );

            return $results ?: [];
        } catch (Exception $e) {
            error_log('DpemailWP Logger: Failed to get recent errors: ' . $e->getMessage());
            return [];
        }
    }

    public static function cleanup_old_logs($days = 30): bool
    {
        global $wpdb;

        // Only try to access database if wpdb is available
        if (!$wpdb || !\is_object($wpdb)) {
            return false;
        }

        $table_name = TableResolver::get('events');

        // Check if table exists
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") !== $table_name) {
            return false;
        }

        try {
            $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM $table_name
                    WHERE event_type = 'system_error'
                    AND created_at < DATE_SUB(NOW(), INTERVAL %d DAY)",
                    $days,
                ),
            );

            return true;
        } catch (Exception $e) {
            error_log('DpemailWP Logger: Failed to cleanup old logs: ' . $e->getMessage());
            return false;
        }
    }
}
