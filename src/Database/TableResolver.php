<?php

declare(strict_types=1);

namespace DpemailWP\Database;

/**
 * Central resolver for plugin table names.
 * Chooses dpemail_* tables when available/opted-in; falls back to emailit_*.
 */
class TableResolver
{
    private static array $cache = [];

    /**
     * Get full table name for a logical table key.
     * Keys: subscribers, subscriber_meta, tags, subscriber_tags, segments,
     * events, queue, workflows, workflow_steps, workflow_triggers, signup_forms
     */
    public static function get(string $key): string
    {
        global $wpdb;
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $from = 'emailit';
        $to = 'dpemail';
        $prefix_opt_in = get_option('dpemail_use_new_prefix', false);
        $candidate = $wpdb->prefix . ($prefix_opt_in ? $to : $from) . '_' . $key;
        $exists = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $candidate)) === $candidate);
        if (!$exists) {
            $alt = $wpdb->prefix . ($prefix_opt_in ? $from : $to) . '_' . $key;
            $alt_exists = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $alt)) === $alt);
            $candidate = $alt_exists ? $alt : $wpdb->prefix . $to . '_' . $key;
        }
        self::$cache[$key] = $candidate;
        return $candidate;
    }

    /** Reset internal cache (useful for tests). */
    public static function reset(): void
    {
        self::$cache = [];
    }
}
