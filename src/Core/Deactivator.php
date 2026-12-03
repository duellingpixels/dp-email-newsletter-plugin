<?php

declare(strict_types=1);

namespace DpemailWP\Core;

class Deactivator
{
    public static function deactivate(): void
    {
        // Clear scheduled cron jobs
        self::clear_scheduled_hooks();

        // Flush rewrite rules
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules -- Deactivation lifecycle only.
        flush_rewrite_rules();
    }

    private static function clear_scheduled_hooks(): void
    {
        // Clear WP cron events (legacy — replaced by Action Scheduler)
        $timestamp = wp_next_scheduled('dpemail_wp_process_newsletter_queue');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'dpemail_wp_process_newsletter_queue');
        }

        $timestamp = wp_next_scheduled('dpemail_wp_cleanup_old_events');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'dpemail_wp_cleanup_old_events');
        }

        $timestamp = wp_next_scheduled('dpemail_batch_reverify_emails');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'dpemail_batch_reverify_emails');
        }

        // Clear Action Scheduler recurring and pending actions
        if (\function_exists('as_unschedule_all_actions')) {
            \as_unschedule_all_actions('dpemail_wp_process_newsletter_queue', [], 'dpemail');
            \as_unschedule_all_actions('dpemail_wp_process_newsletter_queue_frequent', [], 'dpemail');
            \as_unschedule_all_actions('dpemail_wp_fix_stuck_newsletters', [], 'dpemail');
        }
    }
}
