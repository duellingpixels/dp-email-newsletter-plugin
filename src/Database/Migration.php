<?php

declare(strict_types=1);

namespace DpemailWP\Database;

use DpemailWP\Utils\Encryption;
use DpemailWP\Utils\Logger;
use Throwable;

class Migration
{
    private Logger $logger;
    private Schema $schema;

    public function __construct()
    {
        $this->logger = new Logger();
        $this->schema = new Schema();
    }

    /**
     * Run migrations based on current and target versions
     */
    public function migrate($from_version = null, $to_version = null)
    {
        $from_version = $from_version ?: get_option('dpemail_wp_version', get_option('emailit_wp_version', '0.0.0'));
        $to_version = $to_version ?: DPEMAIL_WP_VERSION;

        $this->logger->info('Starting migration', [
            'from_version' => $from_version,
            'to_version' => $to_version,
        ]);

        // If this is a fresh install
        if ($from_version === '0.0.0' || !$this->schema->tables_exist()) {
            return $this->fresh_install();
        }

        // Run version-specific migrations
        $migrations_run = [];

        if (version_compare($from_version, '1.0.0', '<')) {
            $migrations_run[] = $this->migrate_to_1_0_0();
        }

        if (version_compare($from_version, '2.0.38', '<')) {
            $migrations_run[] = $this->migrate_to_2_0_38();
        }

        if (version_compare($from_version, '2.0.39', '<')) {
            $migrations_run[] = $this->migrate_to_2_0_39();
        }

        if (version_compare($from_version, '2.1.0', '<')) {
            $migrations_run[] = $this->migrate_to_2_1_0_extract_secrets();
            $migrations_run[] = $this->migrate_to_2_1_0_header_blocks();
        }

        if (version_compare($from_version, '2.3.0', '<')) {
            $migrations_run[] = $this->migrate_to_2_3_0();
        }

        if (version_compare($from_version, '2.3.4', '<')) {
            $migrations_run[] = $this->migrate_to_2_3_4();
        }

        if (version_compare($from_version, '2.3.5', '<')) {
            $migrations_run[] = $this->migrate_to_2_3_5();
        }

        if (version_compare($from_version, '2.4.0', '<')) {
            $migrations_run[] = $this->migrate_to_2_4_0();
        }

        if (version_compare($from_version, '2.7.19', '<')) {
            $migrations_run[] = $this->migrate_to_2_7_19_queue_unique();
        }

        if (version_compare($from_version, '2.9.0', '<')) {
            $migrations_run[] = $this->migrate_to_2_9_0_rename_copy();
        }

        if (version_compare($from_version, '2.10.0', '<')) {
            $migrations_run[] = $this->migrate_to_2_10_0_theme_inherit();
        }

        if (version_compare($from_version, '2.10.2', '<')) {
            $migrations_run[] = $this->migrate_to_2_10_2_route_system_emails();
        }

        if (version_compare($from_version, '2.10.25', '<')) {
            $migrations_run[] = $this->migrate_to_2_10_25_enable_tracking();
        }

        // Update version in database
        update_option('dpemail_wp_version', $to_version);

        $this->logger->info('Migration completed', [
            'from_version' => $from_version,
            'to_version' => $to_version,
            'migrations_run' => \count($migrations_run),
        ]);

        return true;
    }

    /**
     * Fresh installation setup
     */
    private function fresh_install(): bool
    {
        $this->logger->info('Performing fresh installation');
        // Prefer new dpemail_* prefix for fresh installs
        update_option('dpemail_use_new_prefix', true);
        if (class_exists(TableResolver::class)) {
            TableResolver::reset();
        }

        // Create database tables
        $this->schema->create_tables();

        // Set default options
        $this->set_default_options();

        // Set initial version
        update_option('dpemail_wp_version', DPEMAIL_WP_VERSION);

        return true;
    }

    /**
     * Migration to version 2.0.38
     *
     * Adds composite index (email_id, event_type, created_at) on the events table
     * to accelerate webhook reconciliation and per-email event filtering.
     * Delegates to Schema::create_indexes() which is idempotent.
     */
    private function migrate_to_2_0_38(): string
    {
        $this->logger->info('Migrating to version 2.0.38');
        $this->schema->create_indexes();
        return '2.0.38';
    }

    /**
     * Migration to version 2.0.39
     *
     * Disables autoload on large settings blobs, growth-prone state options, and
     * secrets so they don't inflate the wp_options alloptions cache on every page
     * load for the whole site. Small boolean feature flags are left autoloaded
     * because the cost is negligible and they're read on every request.
     *
     * The flip is idempotent — running it twice is harmless. It uses a single
     * UPDATE bounded by an IN clause, then invalidates the alloptions object
     * cache so the change takes effect on the next request.
     */
    private function migrate_to_2_0_39(): string
    {
        global $wpdb;

        $this->logger->info('Migrating to version 2.0.39: disabling autoload on large options');

        $non_autoloaded_options = [
            // Large settings blobs
            'dpemail_wp_settings',
            'emailit_wp_settings',
            'dpemail_wp_admin_settings',
            'dpemail_advanced_options',
            'dpemail_verification_settings',
            'dpemail_contact_form_settings',
            'dpemail_report_settings',
            // Secrets — should never have been autoloaded
            'dpemail_wp_webhook_secret',
            'emailit_wp_webhook_secret',
            'emailit_wp_encryption_key',
            // Growth-prone state
            'dpemail_wp_failure_counts',
            'dpemail_analytics_cache',
            'dpemail_analytics_cache_timestamp',
            'dpemail_performance_alerts',
            'emailit_daily_performance_metrics',
            'emailit_performance_reports',
            'emailit_webhook_queue',
            'emailit_cache_statistics',
            'dpemail_bg_verify_state',
            'dpemail_verify_debug',
            'dpemail_verify_run_number',
        ];

        $placeholders = implode(',', array_fill(0, \count($non_autoloaded_options), '%s'));
        $sql = "UPDATE {$wpdb->options} SET autoload = 'no' WHERE option_name IN ($placeholders) AND autoload != 'no'";
        $affected = $wpdb->query($wpdb->prepare($sql, ...$non_autoloaded_options));

        // Invalidate the alloptions cache so the change takes effect immediately.
        // Without this, cached page loads keep seeing the stale autoload list until
        // something else invalidates it.
        wp_cache_delete('alloptions', 'options');

        $this->logger->info('Autoload disabled on large options', [
            'rows_affected' => $affected === false ? 0 : (int) $affected,
            'options_checked' => \count($non_autoloaded_options),
        ]);

        return '2.0.39';
    }

    /**
     * Migration to version 2.1.0
     *
     * Extracts secret-shaped values (API keys, webhook secrets, bearer tokens)
     * from the `dpemail_wp_settings` blob into dedicated, non-autoloaded, encrypted
     * options so the settings blob is safe to dump/share for support. Each secret
     * is stored via `DpemailWP\Utils\Encryption::encrypt()` under `dpemail_secret_*`.
     *
     * Idempotent — once the secret key has been removed from the settings blob,
     * re-running this is a no-op.
     */
    private function migrate_to_2_1_0_extract_secrets(): string
    {
        $this->logger->info('Migrating to version 2.1.0: extracting secrets from settings blob');

        $settings = get_option('dpemail_wp_settings', []);
        if (!\is_array($settings)) {
            return '2.1.0-secrets';
        }

        // Map of settings blob key => dedicated encrypted option name.
        // Keys ending in _api_key / _webhook_secret / _queue_api_key are bearer
        // credentials and must live outside the shareable settings blob.
        $secret_map = [
            'maileroo_api_key' => 'dpemail_secret_maileroo_api_key',
            'maileroo_webhook_secret' => 'dpemail_secret_maileroo_webhook_secret',
            'emailit_api_key' => 'dpemail_secret_emailit_api_key',
            'queue_api_key' => 'dpemail_secret_queue_api_key',
        ];

        $extracted = 0;
        foreach ($secret_map as $settings_key => $option_name) {
            if (!\array_key_exists($settings_key, $settings)) {
                continue;
            }
            $value = $settings[$settings_key];
            if (!\is_string($value) || $value === '') {
                unset($settings[$settings_key]);
                continue;
            }

            // If it's already encrypted (maileroo/emailit api keys commonly are),
            // decrypt first so we re-encrypt under the current scheme and store
            // a consistent value in the new dedicated option.
            if (Encryption::is_encrypted($value)) {
                $plain = Encryption::decrypt($value);
            } else {
                $plain = $value;
            }

            $encrypted = Encryption::encrypt($plain);
            update_option($option_name, $encrypted, false);
            unset($settings[$settings_key]);
            $extracted++;
        }

        if ($extracted > 0) {
            update_option('dpemail_wp_settings', $settings, false);
        }

        $this->logger->info('Secret extraction complete', [
            'secrets_extracted' => $extracted,
        ]);

        return '2.1.0-secrets';
    }

    /**
     * Rewrite legacy dpemail/newsletter-header block comments to include the
     * logoAlignment attribute introduced in v2.0.42. Idempotent: blocks that
     * already carry logoAlignment are left untouched.
     */
    public static function recover_newsletter_header_blocks(string $content): string
    {
        $pattern = '/<!--\s*wp:dpemail\/newsletter-header(\s+(\{.*?\}))?\s*(\/)?-->/';
        $result = preg_replace_callback($pattern, static function (array $m): string {
            $attrs_json = $m[2] ?? '{}';
            $attrs = json_decode($attrs_json, true);
            if (!\is_array($attrs)) {
                $attrs = [];
            }
            // Already migrated? No-op.
            if (\array_key_exists('logoAlignment', $attrs)) {
                return $m[0];
            }
            $attrs['logoAlignment'] = 'center';
            $new_json = wp_json_encode($attrs);
            if ($new_json === false) {
                return $m[0];
            }
            $self_closing = ($m[3] ?? '') === '/';
            return '<!-- wp:dpemail/newsletter-header ' . $new_json . ($self_closing ? ' /-->' : ' -->');
        }, $content);

        return $result ?? $content;
    }

    /**
     * Migration to version 2.1.0 — newsletter header block recovery.
     *
     * Walks all newsletter posts with a newsletter-header block and rewrites the
     * stored block comment attributes to include logoAlignment=center. This
     * prevents Gutenberg's block validator from requiring manual "Attempt Block
     * Recovery" on first-open after upgrade.
     */
    private function migrate_to_2_1_0_header_blocks(): string
    {
        global $wpdb;

        $this->logger->info('Migrating to version 2.1.0: newsletter header block recovery');

        $newsletters = $wpdb->get_results(
            "SELECT ID, post_content FROM {$wpdb->posts}
             WHERE post_type = 'dpemail_newsletter'
               AND post_content LIKE '%wp:dpemail/newsletter-header%'",
        );

        if (empty($newsletters)) {
            $this->logger->info('Block recovery: no newsletters to migrate');
            return '2.1.0-blocks';
        }

        $updated = 0;
        foreach ($newsletters as $newsletter) {
            $new_content = self::recover_newsletter_header_blocks((string) $newsletter->post_content);
            if ($new_content !== $newsletter->post_content) {
                wp_update_post([
                    'ID' => (int) $newsletter->ID,
                    'post_content' => $new_content,
                ]);
                $updated++;
            }
        }

        $this->logger->info('Block recovery complete', [
            'newsletters_updated' => $updated,
        ]);

        return '2.1.0-blocks';
    }

    /**
     * Migration to version 1.0.0
     */
    private function migrate_to_1_0_0(): string
    {
        $this->logger->info('Migrating to version 1.0.0');

        // Ensure tables exist with current schema
        if (!$this->schema->tables_exist()) {
            $this->schema->create_tables();
        }

        // Add any missing columns or indexes
        $this->add_missing_columns_1_0_0();
        $this->add_missing_indexes_1_0_0();

        // Migrate any existing data if needed
        $this->migrate_data_1_0_0();

        // Update settings format if needed
        $this->update_settings_format_1_0_0();

        return '1.0.0';
    }

    /**
     * Add missing columns for version 1.0.0
     */
    private function add_missing_columns_1_0_0(): void
    {
        global $wpdb;

        $events_table = TableResolver::get('events');
        $queue_table = TableResolver::get('queue');

        // Check and add missing columns to events table
        $events_columns = $wpdb->get_col("DESCRIBE $events_table");

        if (!\in_array('processed_at', $events_columns, true)) {
            $wpdb->query("ALTER TABLE $events_table ADD COLUMN processed_at datetime NULL AFTER created_at");
            $this->logger->info('Added processed_at column to events table');
        }

        // Check and add missing columns to queue table
        $queue_columns = $wpdb->get_col("DESCRIBE $queue_table");

        if (!\in_array('priority', $queue_columns, true)) {
            $wpdb->query("ALTER TABLE $queue_table ADD COLUMN priority int(11) NOT NULL DEFAULT 10 AFTER error_message");
            $this->logger->info('Added priority column to queue table');
        }

        if (!\in_array('last_attempt_at', $queue_columns, true)) {
            $wpdb->query("ALTER TABLE $queue_table ADD COLUMN last_attempt_at datetime NULL AFTER attempts");
            $this->logger->info('Added last_attempt_at column to queue table');
        }
    }

    /**
     * Add missing indexes for version 1.0.0
     */
    private function add_missing_indexes_1_0_0(): void
    {
        global $wpdb;

        $events_table = TableResolver::get('events');
        $queue_table = TableResolver::get('queue');

        // Add composite indexes if they don't exist
        $indexes = [
            "CREATE INDEX IF NOT EXISTS idx_events_type_created ON $events_table (event_type, created_at)",
            "CREATE INDEX IF NOT EXISTS idx_queue_status_scheduled ON $queue_table (status, scheduled_at)",
            "CREATE INDEX IF NOT EXISTS idx_queue_priority_scheduled ON $queue_table (priority, scheduled_at)",
        ];

        foreach ($indexes as $sql) {
            $result = $wpdb->query($sql);
            if ($result !== false) {
                $this->logger->debug('Added database index', ['sql' => $sql]);
            }
        }
    }

    /**
     * Migrate existing data for version 1.0.0
     */
    private function migrate_data_1_0_0(): void
    {
        global $wpdb;

        // Encrypt existing API keys if they exist and aren't encrypted
        $api_key = get_option('dpemail_wp_api_key', '');
        if (!empty($api_key) && !$this->is_encrypted($api_key)) {
            $encrypted_key = Encryption::encrypt($api_key);
            update_option('dpemail_wp_api_key', $encrypted_key);
            $this->logger->info('Encrypted existing API key');
        }

        // Update any old event types or data formats
        $events_table = TableResolver::get('events');

        // Example: Update old event type names
        $wpdb->query("UPDATE $events_table SET event_type = 'delivered' WHERE event_type = 'delivery'");
        $wpdb->query("UPDATE $events_table SET event_type = 'bounced' WHERE event_type = 'bounce'");
    }

    /**
     * Update settings format for version 1.0.0
     */
    private function update_settings_format_1_0_0(): void
    {
        $settings = get_option('emailit_wp_settings', []);

        // Ensure all required settings exist with defaults
        $default_settings = [
            'enable_tracking' => true,
            'enable_attachments' => true,
            'max_attachment_size' => 5242880, // 5MB
            'send_rate_limit' => 100, // per minute
            'fallback_enabled' => true,
            'fallback_threshold' => 3,
            'double_optin' => false,
        ];

        $updated_settings = array_merge($default_settings, $settings);

        if ($settings !== $updated_settings) {
            update_option('emailit_wp_settings', $updated_settings, false);
            $this->logger->info('Updated settings format');
        }

        // Generate webhook secret if it doesn't exist
        if (!get_option('emailit_wp_webhook_secret')) {
            $webhook_secret = wp_generate_password(32, false);
            update_option('emailit_wp_webhook_secret', $webhook_secret, false);
            $this->logger->info('Generated webhook secret');
        }
    }

    /**
     * Set default options for fresh installation
     */
    private function set_default_options(): void
    {
        // Plugin settings. All options below are created with autoload='no' so they don't
        // inflate the wp_options alloptions cache on every page load for the whole site.
        // Small boolean flags read on every request can still be added with default autoload.
        add_option('dpemail_wp_api_key', '', '', false);
        add_option(
            'dpemail_wp_settings',
            [
                'enable_tracking' => true,
                'enable_attachments' => true,
                'max_attachment_size' => 5242880, // 5MB
                'send_rate_limit' => 100, // per minute
                'fallback_enabled' => true,
                'fallback_threshold' => 3,
                'double_optin' => false,
                // Route WordPress system emails (password resets, notifications) through
                // the plugin's mailer by default. Requires a configured API key to deliver.
                'route_system_emails' => 1,
            ],
            '',
            false,
        );
        add_option('dpemail_wp_webhook_secret', wp_generate_password(32, false), '', false);
        add_option('dpemail_wp_failure_counts', [], '', false);

        // Admin settings
        add_option(
            'dpemail_wp_admin_settings',
            [
                'show_dashboard_widget' => true,
                'email_logs_retention' => 90, // days
                'enable_debug_logging' => false,
            ],
            '',
            false,
        );

        $settings = get_option('dpemail_wp_settings', []);
        $settings = \is_array($settings) ? $settings : [];
        $settings['theme_inherit'] = array_fill_keys(\DpemailWP\Utils\ThemeTokens::TOKENS, true);
        update_option('dpemail_wp_settings', $settings);

        $this->logger->info('Set default options for fresh installation');
    }

    /**
     * Check if a string is encrypted
     */
    private function is_encrypted($string): bool
    {
        return Encryption::is_encrypted($string);
    }

    /**
     * Rollback to previous version (emergency use)
     */
    public function rollback($to_version): bool
    {
        $current_version = get_option('dpemail_wp_version', DPEMAIL_WP_VERSION);

        $this->logger->warning('Rolling back plugin version', [
            'from_version' => $current_version,
            'to_version' => $to_version,
        ]);

        if ($to_version === '0.9.0') {
            // Remove any 1.0.0 specific features
            $this->rollback_from_1_0_0();
        }

        update_option('dpemail_wp_version', $to_version);

        return true;
    }

    /**
     * Rollback changes made in 1.0.0
     */
    private function rollback_from_1_0_0(): void
    {
        global $wpdb;

        // This would remove 1.0.0 specific columns, indexes, etc.
        // Implementation depends on what needs to be rolled back

        $this->logger->info('Rolled back 1.0.0 changes');
    }

    /**
     * Get migration status and history
     */
    public function get_migration_status(): array
    {
        $current_version = get_option('dpemail_wp_version', '0.0.0');
        $plugin_version = DPEMAIL_WP_VERSION;

        return [
            'current_version' => $current_version,
            'plugin_version' => $plugin_version,
            'needs_migration' => version_compare($current_version, $plugin_version, '<'),
            'tables_exist' => $this->schema->tables_exist(),
            'database_health' => $this->schema->get_health_status(),
        ];
    }

    /**
     * Backup critical data before migration
     */
    public function backup_data(): string
    {
        global $wpdb;

        $backup_data = [
            'timestamp' => current_time('mysql'),
            'version' => get_option('dpemail_wp_version'),
            'options' => [
                'dpemail_wp_api_key' => get_option('dpemail_wp_api_key'),
                'dpemail_wp_settings' => get_option('dpemail_wp_settings'),
                'dpemail_wp_webhook_secret' => get_option('dpemail_wp_webhook_secret'),
            ],
        ];

        // Store backup in WordPress options table
        $backup_key = 'dpemail_wp_backup_' . time();
        update_option($backup_key, $backup_data, false);

        $this->logger->info('Created data backup', ['backup_key' => $backup_key]);

        return $backup_key;
    }

    /**
     * Restore from backup
     */
    public function restore_from_backup($backup_key): bool
    {
        $backup_data = get_option($backup_key);

        if (!$backup_data) {
            return false;
        }

        foreach ($backup_data['options'] as $option_name => $option_value) {
            update_option($option_name, $option_value);
        }

        update_option('dpemail_wp_version', $backup_data['version']);

        $this->logger->info('Restored from backup', ['backup_key' => $backup_key]);

        return true;
    }

    /**
     * Migrate tables from one logical prefix to another (e.g., emailit_* -> dpemail_*)
     * The process duplicates tables and data; existing tables remain untouched.
     *
     * Note: Foreign keys copied via CREATE TABLE LIKE will continue to reference the
     * original tables. This is acceptable as an interim step while code still references
     * the legacy tables. A later refactor can re-point FKs when code switches over.
     */
    public function migrate_table_prefix(string $from = 'emailit', string $to = 'dpemail'): array
    {
        global $wpdb;
        $results = [];
        $bases = [
            'subscribers', 'subscriber_meta', 'tags', 'subscriber_tags',
            'segments', 'events', 'queue', 'workflows',
            'workflow_steps', 'workflow_triggers', 'signup_forms',
        ];
        foreach ($bases as $base) {
            $from_table = $wpdb->prefix . $from . '_' . $base;
            $to_table = $wpdb->prefix . $to . '_' . $base;
            $copied = 0;
            try {
                $from_exists = ($wpdb->get_var("SHOW TABLES LIKE '{$from_table}'") === $from_table);
                if (!$from_exists) {
                    $results[$base] = ['status' => 'skipped', 'reason' => 'source_missing'];
                    continue;
                }
                $to_exists = ($wpdb->get_var("SHOW TABLES LIKE '{$to_table}'") === $to_table);
                if (!$to_exists) {
                    // Create structure
                    $wpdb->query("CREATE TABLE {$to_table} LIKE {$from_table}");
                }
                // Copy rows that don't exist by primary key if possible
                // Fallback to full copy
                $copied = $wpdb->query("INSERT IGNORE INTO {$to_table} SELECT * FROM {$from_table}");
                $results[$base] = ['status' => 'ok', 'copied' => $copied];
            } catch (Throwable $e) {
                $results[$base] = ['status' => 'error', 'error' => $e->getMessage()];
                $this->logger->error('Prefix migration failed', [
                    'table' => $base,
                    'from' => $from_table,
                    'to' => $to_table,
                    'error' => $e->getMessage(),
                ]);
            }
        }
        // Mark the system to prefer new prefix moving forward
        update_option('dpemail_use_new_prefix', true);
        // Clear resolver cache if loaded
        if (class_exists(TableResolver::class)) {
            TableResolver::reset();
        }
        return $results;
    }

    /**
     * Migration to version 2.3.0
     *
     * Adds ip_address, is_bot, and click_confidence columns to the events table.
     * Backfills ip_address from the event_data JSON blob for existing rows.
     * Marks known Microsoft Defender / EOP scanner events as is_bot = 1.
     *
     * Idempotent — Schema::upgrade_existing_tables() is called first and handles
     * the ALTER TABLE, so if columns already exist the backfills are safe no-ops.
     */
    private function migrate_to_2_3_0(): string
    {
        global $wpdb;

        $this->logger->info('Migrating to version 2.3.0: analytics accuracy fixes');

        // Ensure columns exist (delegates to the idempotent Schema upgrade)
        $this->schema->upgrade_existing_tables();

        $events_table = TableResolver::get('events');

        // Backfill ip_address from JSON blob for existing rows
        $wpdb->query(
            "UPDATE $events_table
            SET ip_address = JSON_UNQUOTE(JSON_EXTRACT(event_data, '$.ip_address'))
            WHERE ip_address IS NULL
              AND JSON_EXTRACT(event_data, '$.ip_address') IS NOT NULL",
        );

        // Mark events from known scanner subnets as bots
        $wpdb->query(
            "UPDATE $events_table SET is_bot = 1
            WHERE event_type IN ('clicked', 'opened')
              AND ip_address IS NOT NULL
              AND is_bot = 0
              AND (
                -- Microsoft Defender / EOP
                INET_ATON(ip_address) BETWEEN INET_ATON('4.192.0.1')   AND INET_ATON('4.255.255.255')
                OR INET_ATON(ip_address) BETWEEN INET_ATON('48.208.0.1')  AND INET_ATON('48.223.255.255')
                OR INET_ATON(ip_address) BETWEEN INET_ATON('68.218.0.1')  AND INET_ATON('68.219.255.255')
                OR INET_ATON(ip_address) BETWEEN INET_ATON('57.155.0.1')  AND INET_ATON('57.155.255.255')
                -- Broadcom / Symantec Email Security.cloud
                OR INET_ATON(ip_address) BETWEEN INET_ATON('216.82.240.1')  AND INET_ATON('216.82.255.255')
                OR INET_ATON(ip_address) BETWEEN INET_ATON('67.219.240.1')  AND INET_ATON('67.219.255.255')
                OR INET_ATON(ip_address) BETWEEN INET_ATON('85.158.136.1')  AND INET_ATON('85.158.143.255')
                OR INET_ATON(ip_address) BETWEEN INET_ATON('95.131.104.1')  AND INET_ATON('95.131.111.255')
                OR INET_ATON(ip_address) BETWEEN INET_ATON('46.226.48.1')   AND INET_ATON('46.226.55.255')
                OR INET_ATON(ip_address) BETWEEN INET_ATON('117.120.16.1')  AND INET_ATON('117.120.23.255')
                OR INET_ATON(ip_address) BETWEEN INET_ATON('193.109.254.1') AND INET_ATON('193.109.255.255')
                OR INET_ATON(ip_address) BETWEEN INET_ATON('194.106.220.1') AND INET_ATON('194.106.221.255')
                OR INET_ATON(ip_address) BETWEEN INET_ATON('195.245.230.1') AND INET_ATON('195.245.231.255')
                OR INET_ATON(ip_address) BETWEEN INET_ATON('103.9.96.1')    AND INET_ATON('103.9.99.255')
                -- Fortinet FortiMail
                OR INET_ATON(ip_address) BETWEEN INET_ATON('154.52.0.1')   AND INET_ATON('154.52.255.255')
              )",
        );

        // Invalidate the analytics cache so the dashboard refreshes with corrected numbers
        delete_option('dpemail_analytics_cache');
        delete_option('dpemail_analytics_cache_timestamp');

        $this->logger->info('Migration 2.3.0 completed');

        return '2.3.0';
    }

    /**
     * Migration to version 2.3.4
     *
     * Adds email_id column to the queue table (needed for webhook reconciliation:
     * reconcile_newsletter_status_for_email() queries queue WHERE email_id = ?).
     * Also ensures email_id and ip_address exist in the events table for installs
     * that had an incomplete 2.3.0 migration due to a botched upgrade.
     *
     * Idempotent — Schema::upgrade_existing_tables() checks column existence first.
     */
    private function migrate_to_2_3_4(): string
    {
        $this->logger->info('Migrating to version 2.3.4: queue email_id + events schema repair');

        $this->schema->upgrade_existing_tables();

        $this->logger->info('Migration 2.3.4 completed');

        return '2.3.4';
    }

    /**
     * Migration to version 2.3.5
     *
     * Retroactive bot cleanup for historical events that have ip_address = NULL
     * (stored before v2.3.4 added the ip_address column). For these rows, scanner
     * subnet detection can't work, so we use a behavioural heuristic instead:
     *
     * A click event with no corresponding open event from the same recipient for
     * the same email is flagged as is_bot = 1. Matching uses email_id when present,
     * falling back to subject + recipient for pre-2.3.4 rows where email_id is empty.
     *
     * False positives (humans with pixel-blocking clients who only click) are
     * accepted as a tradeoff — the pre-2.3.4 data is known to have scanner-inflated
     * click counts that make open rate < click rate, which is impossible for humans.
     */
    private function migrate_to_2_3_5(): string
    {
        global $wpdb;

        $this->logger->info('Migrating to version 2.3.5: retroactive click-without-open bot detection');

        $events_table = TableResolver::get('events');

        $flagged = $wpdb->query(
            "UPDATE $events_table e
            SET e.is_bot = 1
            WHERE e.event_type = 'clicked'
              AND e.is_bot = 0
              AND e.ip_address IS NULL
              AND NOT EXISTS (
                SELECT 1
                FROM (
                  SELECT subject, recipient, email_id
                  FROM $events_table
                  WHERE event_type = 'opened' AND is_bot = 0
                ) AS opens
                WHERE opens.recipient = e.recipient
                  AND (
                    (e.email_id != '' AND opens.email_id = e.email_id)
                    OR (e.email_id = '' AND opens.subject = e.subject)
                  )
              )",
        );

        delete_option('dpemail_analytics_cache');
        delete_option('dpemail_analytics_cache_timestamp');

        $this->logger->info('Migration 2.3.5 completed', [
            'bot_clicks_flagged' => (int) ($flagged ?: 0),
        ]);

        return '2.3.5';
    }

    /**
     * Migration to version 2.4.0
     *
     * Clears legacy WP cron recurring events for queue processing now that the
     * plugin schedules via Action Scheduler instead. Without this, the old cron
     * entries fire indefinitely alongside the new AS recurring actions, causing
     * double-processing on every cron tick.
     */
    private function migrate_to_2_4_0(): string
    {
        $this->logger->info('Migrating to version 2.4.0: clearing legacy WP cron queue events');

        $hooks = [
            'dpemail_wp_process_newsletter_queue',
            'dpemail_wp_process_newsletter_queue_frequent',
            'dpemail_wp_fix_stuck_newsletters',
        ];

        foreach ($hooks as $hook) {
            $timestamp = wp_next_scheduled($hook);
            if ($timestamp) {
                wp_unschedule_event($timestamp, $hook);
                $this->logger->info('Cleared legacy WP cron event', ['hook' => $hook]);
            }
        }

        $this->logger->info('Migration 2.4.0 completed');

        return '2.4.0';
    }

    /**
     * Migration to version 2.7.19
     *
     * Adds UNIQUE KEY (newsletter_id, recipient_email) to the queue table so a
     * recipient can never have more than one queue row per newsletter. This is
     * the database-level guarantee behind the v2.7.18 application-layer dedup
     * checks. It closes the check-then-insert race that could queue the
     * same recipient twice for one newsletter.
     *
     * A UNIQUE index cannot be added while duplicate pairs exist, so existing
     * duplicates are collapsed first, keeping the most-progressed row per pair
     * (sent > sending > pending > failed > cancelled, then lowest id). The
     * 'sent' history is preserved so webhook/event reconciliation keeps working.
     *
     * Idempotent: the dedup DELETE is a no-op once unique, and the ALTER only
     * runs when the index is absent (mirrors Schema::create_indexes()).
     *
     * Requires MySQL 8.0+ for ROW_NUMBER(); all current targets are MySQL 8
     * (the send queue already relies on FOR UPDATE SKIP LOCKED).
     */
    private function migrate_to_2_7_19_queue_unique(): string
    {
        global $wpdb;

        $this->logger->info('Migrating to 2.7.19: adding UNIQUE(newsletter_id, recipient_email) to queue');

        $queue = \DpemailWP\Database\TableResolver::get('queue');

        // Bail quietly if the queue table doesn't exist yet (defensive).
        if ($wpdb->get_var("SHOW TABLES LIKE '$queue'") !== $queue) {
            $this->logger->warning('Queue table missing; skipping 2.7.19 unique-key migration');
            return '2.7.19';
        }

        // Already unique? Then nothing to do (idempotent re-run).
        $index_exists = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = %s
               AND index_name = 'uniq_newsletter_recipient'",
            $queue,
        ));

        if ($index_exists === 0) {
            // 1. Collapse duplicate (newsletter_id, recipient_email) rows, keeping
            //    the most-progressed row per pair. ROW_NUMBER requires MySQL 8.0+.
            $deleted = $wpdb->query(
                "DELETE q FROM $queue q
                 JOIN (
                     SELECT id,
                            ROW_NUMBER() OVER (
                                PARTITION BY newsletter_id, recipient_email
                                ORDER BY FIELD(status, 'sent', 'sending', 'pending', 'failed', 'cancelled'), id
                            ) AS rn
                     FROM $queue
                 ) ranked ON ranked.id = q.id
                 WHERE ranked.rn > 1",
            );

            $this->logger->info('Collapsed duplicate queue rows before adding unique key', [
                'rows_deleted' => $deleted === false ? 'error: ' . $wpdb->last_error : (int) $deleted,
            ]);

            // 2. Add the unique key.
            $altered = $wpdb->query(
                "ALTER TABLE $queue
                 ADD UNIQUE KEY uniq_newsletter_recipient (newsletter_id, recipient_email)",
            );

            if ($altered === false) {
                $this->logger->error('Failed to add unique key to queue table', [
                    'error' => $wpdb->last_error,
                ]);
            } else {
                $this->logger->info('Added UNIQUE KEY uniq_newsletter_recipient to queue table');
            }
        }

        $this->logger->info('Migration 2.7.19 completed');

        return '2.7.19';
    }

    /**
     * Migration to 2.9.0 — emailit -> dpemail rename.
     *
     * COPY-only, never rename/delete: legacy rows stay in place so a rollback
     * to v2.8.x still finds its data, and the new-then-legacy fallback reads
     * stay meaningful. Copies only where the new key is missing.
     *
     * The option keys here never store boolean false, so a null-default
     * get_option() probe reliably distinguishes "missing". User-meta copy is
     * bounded by an explicit allowlist — never a blanket emailit_% match
     * (other plugins may use that prefix).
     */
    private function migrate_to_2_9_0_rename_copy(): string
    {
        global $wpdb;
        $this->logger->info('Migrating to version 2.9.0 (emailit -> dpemail copy)');

        // --- Options: copy legacy -> new where new is missing ---
        $option_map = [
            'emailit_segments_needs_recalc' => 'dpemail_segments_needs_recalc',
            'emailit_cache_statistics' => 'dpemail_cache_statistics',
            'emailit_daily_performance_metrics' => 'dpemail_daily_performance_metrics',
            'emailit_performance_reports' => 'dpemail_performance_reports',
            'emailit_show_admin_performance' => 'dpemail_show_admin_performance',
            'emailit_show_frontend_performance' => 'dpemail_show_frontend_performance',
            'emailit_webhook_queue' => 'dpemail_webhook_queue',
            'emailit_wc_abandonment_delay' => 'dpemail_wc_abandonment_delay',
            'emailit_wc_integration_enabled' => 'dpemail_wc_integration_enabled',
            'emailit_wc_track_opens' => 'dpemail_wc_track_opens',
            'emailit_wp_encryption_key' => 'dpemail_wp_encryption_key',
        ];
        // Small flags can autoload; blobs/state/secrets must not.
        $autoload_ok = [
            'dpemail_show_admin_performance',
            'dpemail_show_frontend_performance',
            'dpemail_wc_abandonment_delay',
            'dpemail_wc_integration_enabled',
            'dpemail_wc_track_opens',
        ];
        foreach ($option_map as $legacy => $new) {
            $legacy_value = get_option($legacy, null);
            if ($legacy_value !== null && get_option($new, null) === null) {
                add_option($new, $legacy_value, '', \in_array($new, $autoload_ok, true));
            }
        }

        // --- User meta: set-based copy-if-missing, allowlist-bounded ---
        $static_keys = "'emailit_subscriber','emailit_unsubscribed','emailit_cart_abandoned','emailit_predicted_clv','emailit_churn_probability'";
        $wpdb->query(
            "INSERT INTO {$wpdb->usermeta} (user_id, meta_key, meta_value)
             SELECT um.user_id, REPLACE(um.meta_key, 'emailit_', 'dpemail_'), um.meta_value
             FROM {$wpdb->usermeta} um
             LEFT JOIN {$wpdb->usermeta} existing
               ON existing.user_id = um.user_id
              AND existing.meta_key = REPLACE(um.meta_key, 'emailit_', 'dpemail_')
             WHERE existing.umeta_id IS NULL
               AND (
                    um.meta_key IN ({$static_keys})
                 OR um.meta_key LIKE 'emailit\\_intelligence\\_%'
                 OR um.meta_key LIKE 'emailit\\_abandonment\\_sent\\_%'
               )",
        );

        return '2.9.0';
    }

    /**
     * Migration to version 2.10.0
     *
     * Decides once, globally, whether this install adopts theme colours. An install
     * still sitting entirely on the legacy defaults was never branded, so it starts
     * tracking the theme. Any customised value preserves every setting, and the
     * administrator opts individual tokens in from the settings screen.
     */
    private function migrate_to_2_10_0_theme_inherit(): string
    {
        $this->logger->info('Migrating to version 2.10.0');

        $settings = get_option('dpemail_wp_settings', []);
        $settings = \is_array($settings) ? $settings : [];

        $settings['theme_inherit'] = \DpemailWP\Utils\ThemeInheritDecision::decide($settings);
        update_option('dpemail_wp_settings', $settings);

        return '2.10.0_theme_inherit';
    }

    /**
     * Migration to version 2.10.2
     *
     * Turns "Route System Emails" on for every existing install. It ships off historically
     * and on by default for fresh installs from 2.10.2; this brings upgraded sites into line
     * so WordPress system email (password resets, notifications) routes through the plugin's
     * mailer everywhere. The value is forced on deliberately, per the release decision, even
     * on sites that previously had it off.
     */
    private function migrate_to_2_10_2_route_system_emails(): string
    {
        $this->logger->info('Migrating to version 2.10.2');

        $settings = get_option('dpemail_wp_settings', []);
        $settings = \is_array($settings) ? $settings : [];

        $settings['route_system_emails'] = 1;
        update_option('dpemail_wp_settings', $settings);

        return '2.10.2_route_system_emails';
    }

    /**
     * Keep open and click tracking on when upgrading to 2.10.25.
     *
     * Before 2.10.25 the "Email Tracking" setting did nothing: tracking was always
     * on, and saving any other settings tab stored the setting as off. From 2.10.25
     * the setting is obeyed, so the stored value is set to on once here. Sites keep
     * behaving as they did until the owner unticks the box.
     */
    private function migrate_to_2_10_25_enable_tracking(): string
    {
        $this->logger->info('Migrating to version 2.10.25');

        $settings = get_option('dpemail_wp_settings', []);
        $settings = \is_array($settings) ? $settings : [];

        $settings['enable_tracking'] = 1;
        update_option('dpemail_wp_settings', $settings);

        return '2.10.25_enable_tracking';
    }
}
