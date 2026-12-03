<?php

declare(strict_types=1);

namespace DpemailWP\Core;

use DpemailWP\Database\Migration;
use DpemailWP\Database\Schema;
use DpemailWP\Utils\Logger;
use Exception;

class Activator
{
    public static function activate(): void
    {
        $logger = new Logger();
        $migration = new Migration();

        try {
            // Run database migrations
            $migration->migrate();

            // Set up user capabilities
            self::setup_capabilities();

            // Flush rewrite rules for custom post types
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules -- Activation/upgrade lifecycle only.
            flush_rewrite_rules();

            // Schedule cleanup cron job
            self::schedule_cleanup_cron();

            $logger->info('Plugin activated successfully', [
                'version' => DPEMAIL_WP_VERSION,
                'wp_version' => get_bloginfo('version'),
                'php_version' => PHP_VERSION,
            ]);

        } catch (Exception $e) {
            $logger->error('Plugin activation failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            // Don't prevent activation, but log the error
            wp_die(
                'Dpemail activation failed: ' . $e->getMessage(),
                'Activation Error',
                ['back_link' => true],
            );
        }
    }

    /**
     * Schedule cleanup cron jobs
     */
    private static function schedule_cleanup_cron(): void
    {
        // Schedule daily cleanup of old email events
        if (!wp_next_scheduled('dpemail_wp_cleanup_old_events')) {
            wp_schedule_event(time(), 'daily', 'dpemail_wp_cleanup_old_events');
        }

        // Schedule hourly newsletter queue processing
        if (!wp_next_scheduled('dpemail_wp_process_newsletter_queue')) {
            wp_schedule_event(time(), 'hourly', 'dpemail_wp_process_newsletter_queue');
        }
    }

    /**
     * Check system requirements
     * @return string[]
     */
    public static function check_requirements(): array
    {
        $requirements = [
            'php_version' => '8.0',
            'wp_version' => '6.0',
            'extensions' => ['json', 'curl', 'openssl'],
        ];

        $errors = [];

        // Check WordPress version
        if (version_compare(get_bloginfo('version'), $requirements['wp_version'], '<')) {
            $errors[] = \sprintf(
                __('WordPress version %s or higher is required. You are running %s.', 'dp-email-newsletter'),
                $requirements['wp_version'],
                get_bloginfo('version'),
            );
        }

        // Check required PHP extensions
        foreach ($requirements['extensions'] as $extension) {
            if (!\extension_loaded($extension)) {
                $errors[] = \sprintf(
                    __('The %s PHP extension is required but not installed.', 'dp-email-newsletter'),
                    $extension,
                );
            }
        }

        return $errors;
    }

    /**
     * Create necessary database tables and run migrations
     */
    public static function create_database()
    {
        $schema = new Schema();

        // Create tables if they don't exist
        if (!$schema->tables_exist()) {
            $schema->create_tables();
        }

        return $schema->tables_exist();
    }

    /**
     * Set up user capabilities
     */
    public static function setup_capabilities(): void
    {
        // Add capabilities to administrator role
        $admin_role = get_role('administrator');
        if ($admin_role) {
            $admin_role->add_cap('manage_dpemail_newsletters');
            $admin_role->add_cap('send_dpemail_newsletters');
            $admin_role->add_cap('read_dpemail_newsletters');
            $admin_role->add_cap('delete_dpemail_newsletters');
            $admin_role->add_cap('manage_dpemail_contacts');
        }

        // Add capabilities to editor role (limited)
        $editor_role = get_role('editor');
        if ($editor_role) {
            $editor_role->add_cap('manage_dpemail_newsletters');
            $editor_role->add_cap('read_dpemail_newsletters');
        }

        // Grant contact form access to WooCommerce shop managers.
        // Role only exists when WooCommerce is installed, so the null guard matters.
        $shop_manager_role = get_role('shop_manager');
        if ($shop_manager_role) {
            $shop_manager_role->add_cap('manage_dpemail_contacts');
        }
    }

    /**
     * Perform upgrade tasks when needed
     */
    public static function maybe_upgrade(): void
    {
        $current_version = get_option('dpemail_wp_version', get_option('emailit_wp_version', '0.0.0'));

        if (version_compare($current_version, DPEMAIL_WP_VERSION, '<')) {
            $migration = new Migration();
            $migration->migrate($current_version, DPEMAIL_WP_VERSION);

            // Update capabilities
            self::setup_capabilities();

            // Flush rewrite rules
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules -- Upgrade lifecycle only.
            flush_rewrite_rules();
        }
    }

    /**
     * Get activation status and any issues
     */
    public static function get_activation_status(): array
    {
        $schema = new Schema();
        $status = [
            'success' => true,
            'issues' => [],
            'requirements_met' => true,
        ];

        // Check requirements
        $requirement_errors = self::check_requirements();
        if (!empty($requirement_errors)) {
            $status['success'] = false;
            $status['requirements_met'] = false;
            $status['issues'] = array_merge($status['issues'], $requirement_errors);
        }

        // Check database tables
        if (!$schema->tables_exist()) {
            $status['success'] = false;
            $status['issues'][] = __('Database tables were not created successfully.', 'dp-email-newsletter');
        }

        // Check basic options
        if (!get_option('dpemail_wp_webhook_secret')) {
            $status['issues'][] = __('Webhook secret was not generated.', 'dp-email-newsletter');
        }

        return $status;
    }
}
