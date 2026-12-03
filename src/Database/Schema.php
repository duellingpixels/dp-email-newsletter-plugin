<?php

declare(strict_types=1);

namespace DpemailWP\Database;

use DpemailWP\Utils\Logger;

class Schema
{
    private Logger $logger;

    public function __construct()
    {
        $this->logger = new Logger();
    }

    private function table(string $key): string
    {
        return TableResolver::get($key);
    }

    /**
     * Create all plugin database tables
     */
    public function create_tables(): void
    {
        $this->create_subscribers_table();
        $this->create_subscriber_meta_table();
        $this->create_tags_table();
        $this->create_subscriber_tags_table();
        $this->create_segments_table();
        $this->create_events_table();
        $this->create_queue_table();
        $this->create_workflows_table();
        $this->create_workflow_steps_table();
        $this->create_workflow_triggers_table();
        $this->create_signup_forms_table();
        $this->create_contact_submissions_table();
        $this->create_email_verifications_table();
        $this->create_indexes();

        // Upgrade existing tables if needed
        $this->upgrade_existing_tables();
    }

    /**
     * Upgrade existing tables to add missing columns
     */
    public function upgrade_existing_tables(): ?array
    {
        global $wpdb;

        $table_name = $this->table('subscribers');

        // Check if table exists
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") !== $table_name) {
            return null; // Table doesn't exist, will be created by create_subscribers_table
        }

        // Get existing columns
        $existing_columns = $wpdb->get_col("DESCRIBE $table_name", 0);

        // Define columns that should exist
        $required_columns = [
            'phone' => "VARCHAR(50) DEFAULT '' AFTER last_name",
            'ip_address' => "VARCHAR(45) DEFAULT '' AFTER source",
            'user_agent' => 'TEXT NULL AFTER ip_address',
            'consent_date' => 'DATETIME NULL AFTER user_agent',
            'consent_method' => "VARCHAR(100) DEFAULT '' AFTER consent_date",
            'privacy_consent' => 'TINYINT(1) DEFAULT 0 AFTER consent_method',
            'terms_consent' => 'TINYINT(1) DEFAULT 0 AFTER privacy_consent',
            'confirmation_token' => 'VARCHAR(255) NULL AFTER terms_consent',
            'confirmed_at' => 'DATETIME NULL AFTER confirmation_token',
            'unsubscribed_at' => 'DATETIME NULL AFTER confirmed_at',
        ];

        $added_columns = [];

        foreach ($required_columns as $column_name => $column_definition) {
            if (!\in_array($column_name, $existing_columns, true)) {
                $sql = "ALTER TABLE $table_name ADD COLUMN $column_name $column_definition";
                $result = $wpdb->query($sql);

                if ($result !== false) {
                    $added_columns[] = $column_name;
                    $this->logger->info('Added missing column to subscribers table', [
                        'column' => $column_name,
                        'table' => $table_name,
                    ]);
                } else {
                    $this->logger->error('Failed to add column to subscribers table', [
                        'column' => $column_name,
                        'table' => $table_name,
                        'error' => $wpdb->last_error,
                    ]);
                }
            }
        }

        if ($added_columns !== []) {
            $this->logger->info('Database upgrade completed', [
                'table' => $table_name,
                'added_columns' => $added_columns,
            ]);
        }

        // Upgrade contact_submissions table
        $contact_table = $this->table('contact_submissions');
        if ($wpdb->get_var("SHOW TABLES LIKE '$contact_table'") === $contact_table) {
            $contact_columns = $wpdb->get_col("DESCRIBE $contact_table", 0);
            if (!\in_array('custom_fields', $contact_columns, true)) {
                $wpdb->query("ALTER TABLE $contact_table ADD COLUMN custom_fields text NULL AFTER admin_notes");
                $this->logger->info('Added custom_fields column to contact_submissions table');
            }
        }

        // Upgrade events table — add tracking and scanner detection columns
        $events_table = $this->table('events');
        if ($wpdb->get_var("SHOW TABLES LIKE '$events_table'") === $events_table) {
            $events_columns = $wpdb->get_col("DESCRIBE $events_table", 0);
            $events_required = [
                'email_id'         => "VARCHAR(255) NOT NULL DEFAULT '' AFTER id",
                'ip_address'       => 'VARCHAR(45) NULL AFTER recipient',
                'is_bot'           => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER ip_address',
                'click_confidence' => 'VARCHAR(10) NULL AFTER is_bot',
            ];
            foreach ($events_required as $col_name => $col_def) {
                if (!\in_array($col_name, $events_columns, true)) {
                    $wpdb->query("ALTER TABLE $events_table ADD COLUMN $col_name $col_def");
                    $this->logger->info('Added column to events table', ['column' => $col_name]);
                }
            }

            // Add indexes if not present
            $new_indexes = [
                'idx_ip_address' => "CREATE INDEX idx_ip_address ON $events_table (ip_address)",
                'idx_is_bot'     => "CREATE INDEX idx_is_bot ON $events_table (is_bot)",
                'idx_confidence' => "CREATE INDEX idx_confidence ON $events_table (click_confidence)",
            ];
            foreach ($new_indexes as $idx_name => $idx_sql) {
                $exists = $wpdb->get_var($wpdb->prepare(
                    'SELECT COUNT(*) FROM information_schema.statistics
                    WHERE table_schema = DATABASE() AND table_name = %s AND index_name = %s',
                    $events_table,
                    $idx_name,
                ));
                if (!$exists) {
                    $wpdb->query($idx_sql);
                }
            }
        }

        // Upgrade queue table — add email_id for webhook reconciliation
        $queue_table = $this->table('queue');
        if ($wpdb->get_var("SHOW TABLES LIKE '$queue_table'") === $queue_table) {
            $queue_columns = $wpdb->get_col("DESCRIBE $queue_table", 0);
            if (!\in_array('email_id', $queue_columns, true)) {
                $wpdb->query("ALTER TABLE $queue_table ADD COLUMN email_id VARCHAR(255) NULL AFTER newsletter_id");
                $this->logger->info('Added email_id column to queue table');
                $exists = $wpdb->get_var($wpdb->prepare(
                    'SELECT COUNT(*) FROM information_schema.statistics
                    WHERE table_schema = DATABASE() AND table_name = %s AND index_name = %s',
                    $queue_table,
                    'idx_queue_email_id',
                ));
                if (!$exists) {
                    $wpdb->query("CREATE INDEX idx_queue_email_id ON $queue_table (email_id)");
                }
            }
        }

        return $added_columns;
    }

    /**
     * Create emailit_subscribers table - Unified subscriber management
     */
    public function create_subscribers_table()
    {
        global $wpdb;

        $table_name = $this->table('subscribers');
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            email varchar(255) NOT NULL,
            user_id bigint(20) unsigned NULL,
            status varchar(20) NOT NULL DEFAULT 'active',
            first_name varchar(255) DEFAULT '',
            last_name varchar(255) DEFAULT '',
            phone varchar(50) DEFAULT '',
            source varchar(100) DEFAULT '',
            opt_in_date datetime NULL,
            last_activity datetime NULL,
            engagement_score int(11) DEFAULT 0,
            lifetime_value decimal(10,2) DEFAULT 0.00,
            total_orders int(11) DEFAULT 0,
            last_order_date datetime NULL,
            ip_address varchar(45) DEFAULT '',
            user_agent text DEFAULT NULL,
            consent_date datetime NULL,
            consent_method varchar(100) DEFAULT '',
            privacy_consent tinyint(1) DEFAULT 0,
            terms_consent tinyint(1) DEFAULT 0,
            confirmation_token varchar(255) DEFAULT NULL,
            confirmed_at datetime NULL,
            unsubscribed_at datetime NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY unique_email (email),
            KEY user_id (user_id),
            KEY status (status),
            KEY source (source),
            KEY engagement_score (engagement_score),
            KEY last_activity (last_activity),
            KEY status_active_engagement (status, engagement_score),
            KEY woocommerce_metrics (total_orders, lifetime_value)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        $result = dbDelta($sql);

        if ($result) {
            $this->logger->info('Subscribers table created successfully', ['table' => $table_name]);
        } else {
            $this->logger->error('Failed to create subscribers table', ['table' => $table_name]);
        }

        return $result;
    }

    /**
     * Create emailit_subscriber_meta table - Flexible metadata storage
     */
    public function create_subscriber_meta_table()
    {
        global $wpdb;

        $table_name = $this->table('subscriber_meta');
        $subscribers_table = $this->table('subscribers');
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            meta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            subscriber_id bigint(20) unsigned NOT NULL,
            meta_key varchar(255) NOT NULL,
            meta_value longtext,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (meta_id),
            KEY subscriber_id (subscriber_id),
            KEY meta_key (meta_key),
            KEY subscriber_key (subscriber_id, meta_key),
            FOREIGN KEY (subscriber_id) REFERENCES {$subscribers_table}(id) ON DELETE CASCADE
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        $result = dbDelta($sql);

        if ($result) {
            $this->logger->info('Subscriber meta table created successfully', ['table' => $table_name]);
        } else {
            $this->logger->error('Failed to create subscriber meta table', ['table' => $table_name]);
        }

        return $result;
    }

    /**
     * Create emailit_tags table - Tag management
     */
    public function create_tags_table()
    {
        global $wpdb;

        $table_name = $this->table('tags');
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            slug varchar(255) NOT NULL,
            description text,
            color varchar(7) DEFAULT '#3498db',
            subscriber_count int(11) DEFAULT 0,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY unique_slug (slug),
            KEY name (name),
            KEY subscriber_count (subscriber_count)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        $result = dbDelta($sql);

        if ($result) {
            $this->logger->info('Tags table created successfully', ['table' => $table_name]);
        } else {
            $this->logger->error('Failed to create tags table', ['table' => $table_name]);
        }

        return $result;
    }

    /**
     * Create emailit_subscriber_tags table - Many-to-many relationship
     */
    public function create_subscriber_tags_table()
    {
        global $wpdb;

        $table_name = $this->table('subscriber_tags');
        $subscribers_table = $this->table('subscribers');
        $tags_table = $this->table('tags');
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            subscriber_id bigint(20) unsigned NOT NULL,
            tag_id bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY unique_subscriber_tag (subscriber_id, tag_id),
            KEY subscriber_id (subscriber_id),
            KEY tag_id (tag_id),
            FOREIGN KEY (subscriber_id) REFERENCES {$subscribers_table}(id) ON DELETE CASCADE,
            FOREIGN KEY (tag_id) REFERENCES {$tags_table}(id) ON DELETE CASCADE
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        $result = dbDelta($sql);

        if ($result) {
            $this->logger->info('Subscriber tags table created successfully', ['table' => $table_name]);
        } else {
            $this->logger->error('Failed to create subscriber tags table', ['table' => $table_name]);
        }

        return $result;
    }

    /**
     * Create emailit_segments table - Dynamic segmentation
     */
    public function create_segments_table()
    {
        global $wpdb;

        $table_name = $this->table('segments');
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            slug varchar(255) NOT NULL,
            description text,
            conditions longtext NOT NULL,
            type varchar(20) NOT NULL DEFAULT 'dynamic',
            subscriber_count int(11) DEFAULT 0,
            last_calculated datetime NULL,
            is_active tinyint(1) DEFAULT 1,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY unique_slug (slug),
            KEY type (type),
            KEY is_active (is_active),
            KEY subscriber_count (subscriber_count),
            KEY last_calculated (last_calculated)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        $result = dbDelta($sql);

        if ($result) {
            $this->logger->info('Segments table created successfully', ['table' => $table_name]);
        } else {
            $this->logger->error('Failed to create segments table', ['table' => $table_name]);
        }

        return $result;
    }

    /**
     * Create emailit_workflows table - Automation workflows
     */
    public function create_workflows_table()
    {
        global $wpdb;

        $table_name = $this->table('workflows');
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            description text,
            trigger_type varchar(100) NOT NULL,
            trigger_data longtext,
            status varchar(20) NOT NULL DEFAULT 'active',
            priority int(11) DEFAULT 10,
            total_triggered int(11) DEFAULT 0,
            total_completed int(11) DEFAULT 0,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY trigger_type (trigger_type),
            KEY status (status),
            KEY priority (priority),
            KEY status_priority (status, priority)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        $result = dbDelta($sql);

        if ($result) {
            $this->logger->info('Workflows table created successfully', ['table' => $table_name]);
        } else {
            $this->logger->error('Failed to create workflows table', ['table' => $table_name]);
        }

        return $result;
    }

    /**
     * Create emailit_workflow_steps table - Workflow step definitions
     */
    public function create_workflow_steps_table()
    {
        global $wpdb;

        $table_name = $this->table('workflow_steps');
        $workflows_table = $this->table('workflows');
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            workflow_id bigint(20) unsigned NOT NULL,
            step_order int(11) NOT NULL,
            step_type varchar(50) NOT NULL,
            step_data longtext,
            conditions longtext,
            delay_value int(11) DEFAULT 0,
            delay_unit varchar(20) DEFAULT 'minutes',
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY workflow_id (workflow_id),
            KEY step_order (step_order),
            KEY step_type (step_type),
            KEY workflow_order (workflow_id, step_order),
            FOREIGN KEY (workflow_id) REFERENCES {$workflows_table}(id) ON DELETE CASCADE
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        $result = dbDelta($sql);

        if ($result) {
            $this->logger->info('Workflow steps table created successfully', ['table' => $table_name]);
        } else {
            $this->logger->error('Failed to create workflow steps table', ['table' => $table_name]);
        }

        return $result;
    }

    /**
     * Create emailit_workflow_triggers table - Active workflow instances
     */
    public function create_workflow_triggers_table()
    {
        global $wpdb;

        $table_name = $this->table('workflow_triggers');
        $workflows_table = $this->table('workflows');
        $subscribers_table = $this->table('subscribers');
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            workflow_id bigint(20) unsigned NOT NULL,
            subscriber_id bigint(20) unsigned NOT NULL,
            current_step int(11) DEFAULT 1,
            status varchar(20) NOT NULL DEFAULT 'active',
            trigger_data longtext,
            next_execution datetime NULL,
            started_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            completed_at datetime NULL,
            PRIMARY KEY (id),
            KEY workflow_id (workflow_id),
            KEY subscriber_id (subscriber_id),
            KEY status (status),
            KEY next_execution (next_execution),
            KEY workflow_subscriber (workflow_id, subscriber_id),
            KEY status_execution (status, next_execution),
            FOREIGN KEY (workflow_id) REFERENCES {$workflows_table}(id) ON DELETE CASCADE,
            FOREIGN KEY (subscriber_id) REFERENCES {$subscribers_table}(id) ON DELETE CASCADE
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        $result = dbDelta($sql);

        if ($result) {
            $this->logger->info('Workflow triggers table created successfully', ['table' => $table_name]);
        } else {
            $this->logger->error('Failed to create workflow triggers table', ['table' => $table_name]);
        }

        return $result;
    }

    /**
     * Create emailit_events table
     */
    public function create_events_table()
    {
        global $wpdb;

        $table_name = $this->table('events');
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            email_id varchar(255) NOT NULL,
            event_type varchar(50) NOT NULL,
            event_data longtext,
            recipient varchar(255) NOT NULL,
            subject text,
            ip_address varchar(45) NULL,
            is_bot tinyint(1) NOT NULL DEFAULT 0,
            click_confidence varchar(10) NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            processed_at datetime NULL,
            PRIMARY KEY (id),
            KEY email_id (email_id),
            KEY event_type (event_type),
            KEY created_at (created_at),
            KEY recipient (recipient),
            KEY event_type_created (event_type, created_at),
            KEY idx_events_email_type_created (email_id, event_type, created_at),
            KEY idx_ip_address (ip_address),
            KEY idx_is_bot (is_bot),
            KEY idx_confidence (click_confidence)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        $result = dbDelta($sql);

        if ($result) {
            $this->logger->info('Events table created successfully', ['table' => $table_name]);
        } else {
            $this->logger->error('Failed to create events table', ['table' => $table_name]);
        }

        return $result;
    }

    /**
     * Create emailit_queue table
     */
    public function create_queue_table()
    {
        global $wpdb;

        $table_name = $this->table('queue');
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            newsletter_id bigint(20) unsigned NOT NULL,
            email_id varchar(255) NULL,
            recipient_email varchar(255) NOT NULL,
            recipient_name varchar(255) DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'pending',
            attempts int(11) NOT NULL DEFAULT 0,
            last_attempt_at datetime NULL,
            scheduled_at datetime NOT NULL,
            sent_at datetime NULL,
            error_message text NULL,
            priority int(11) NOT NULL DEFAULT 10,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_newsletter_recipient (newsletter_id,recipient_email),
            KEY status (status),
            KEY scheduled_at (scheduled_at),
            KEY newsletter_id (newsletter_id),
            KEY recipient_email (recipient_email),
            KEY idx_queue_email_id (email_id),
            KEY status_scheduled (status, scheduled_at),
            KEY priority_scheduled (priority, scheduled_at)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        $result = dbDelta($sql);

        if ($result) {
            $this->logger->info('Queue table created successfully', ['table' => $table_name]);
        } else {
            $this->logger->error('Failed to create queue table', ['table' => $table_name]);
        }

        return $result;
    }

    /**
     * Create additional indexes for performance
     */
    public function create_indexes(): void
    {
        global $wpdb;

        $events_table = $this->table('events');
        $queue_table = $this->table('queue');

        // Additional composite indexes for common queries
        $indexes = [
            [
                'name' => 'idx_events_recipient_type',
                'table' => $events_table,
                'sql' => "CREATE INDEX idx_events_recipient_type ON $events_table (recipient, event_type)",
            ],
            [
                'name' => 'idx_events_date_type',
                'table' => $events_table,
                'sql' => "CREATE INDEX idx_events_date_type ON $events_table (created_at, event_type)",
            ],
            [
                // Accelerates webhook reconciliation and per-email event filtering.
                // Covers common WHERE email_id = ? AND event_type = ? ORDER BY created_at queries.
                'name' => 'idx_events_email_type_created',
                'table' => $events_table,
                'sql' => "CREATE INDEX idx_events_email_type_created ON $events_table (email_id, event_type, created_at)",
            ],
            [
                'name' => 'idx_queue_status_priority',
                'table' => $queue_table,
                'sql' => "CREATE INDEX idx_queue_status_priority ON $queue_table (status, priority, scheduled_at)",
            ],
        ];

        foreach ($indexes as $index) {
            // Check if index already exists
            $index_exists = $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT COUNT(*) FROM information_schema.statistics
                    WHERE table_schema = DATABASE()
                    AND table_name = %s
                    AND index_name = %s',
                    $index['table'],
                    $index['name'],
                ),
            );

            if (!$index_exists) {
                $result = $wpdb->query($index['sql']);
                if ($result === false) {
                    $this->logger->warning('Failed to create index', [
                        'index' => $index['name'],
                        'sql' => $index['sql'],
                        'error' => $wpdb->last_error,
                    ]);
                } else {
                    $this->logger->info('Index created successfully', ['index' => $index['name']]);
                }
            }
        }
    }

    /**
     * Drop all plugin tables
     */
    public function drop_tables(): void
    {
        global $wpdb;

        $tables = [
            $this->table('events'),
            $this->table('queue'),
        ];

        foreach ($tables as $table) {
            $result = $wpdb->query("DROP TABLE IF EXISTS $table");
            if ($result !== false) {
                $this->logger->info('Table dropped successfully', ['table' => $table]);
            } else {
                $this->logger->error('Failed to drop table', ['table' => $table, 'error' => $wpdb->last_error]);
            }
        }
    }

    /**
     * Check if tables exist
     */
    public function tables_exist(): bool
    {
        global $wpdb;

        $required_tables = [
            $this->table('subscribers'),
            $this->table('subscriber_meta'),
            $this->table('tags'),
            $this->table('subscriber_tags'),
            $this->table('segments'),
            $this->table('events'),
            $this->table('queue'),
            $this->table('workflows'),
            $this->table('workflow_steps'),
            $this->table('workflow_triggers'),
            $this->table('signup_forms'),
            $this->table('contact_submissions'),
            $this->table('email_verifications'),
        ];

        foreach ($required_tables as $table) {
            if ($wpdb->get_var("SHOW TABLES LIKE '$table'") !== $table) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get table information
     */
    public function get_table_info(): array
    {
        global $wpdb;

        $events_table = $this->table('events');
        $queue_table = $this->table('queue');

        $info = [
            'events_table' => [
                'name' => $events_table,
                'exists' => $wpdb->get_var("SHOW TABLES LIKE '$events_table'") === $events_table,
                'count' => 0,
                'size' => 0,
            ],
            'queue_table' => [
                'name' => $queue_table,
                'exists' => $wpdb->get_var("SHOW TABLES LIKE '$queue_table'") === $queue_table,
                'count' => 0,
                'size' => 0,
            ],
        ];

        // Get row counts and sizes if tables exist
        if ($info['events_table']['exists']) {
            $info['events_table']['count'] = $wpdb->get_var("SELECT COUNT(*) FROM $events_table");
            $size_info = $wpdb->get_row("SELECT ROUND(((data_length + index_length) / 1024 / 1024), 2) AS size_mb FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '$events_table'");
            $info['events_table']['size'] = $size_info->size_mb ?? 0;
        }

        if ($info['queue_table']['exists']) {
            $info['queue_table']['count'] = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table");
            $size_info = $wpdb->get_row("SELECT ROUND(((data_length + index_length) / 1024 / 1024), 2) AS size_mb FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '$queue_table'");
            $info['queue_table']['size'] = $size_info->size_mb ?? 0;
        }

        return $info;
    }

    /**
     * Optimize tables for performance
     */
    public function optimize_tables(): array
    {
        global $wpdb;

        $tables = [
            $this->table('events'),
            $this->table('queue'),
        ];

        $results = [];

        foreach ($tables as $table) {
            $result = $wpdb->query("OPTIMIZE TABLE $table");
            $results[$table] = $result !== false;

            if ($results[$table]) {
                $this->logger->info('Table optimized successfully', ['table' => $table]);
            } else {
                $this->logger->warning('Failed to optimize table', ['table' => $table, 'error' => $wpdb->last_error]);
            }
        }

        return $results;
    }

    /**
     * Clean up old records
     */
    public function cleanup_old_records($days = 90): array
    {
        global $wpdb;

        $events_table = $this->table('events');
        $cutoff_date = date('Y-m-d H:i:s', strtotime("-$days days"));

        // Keep system errors longer (180 days)
        $system_error_cutoff = date('Y-m-d H:i:s', strtotime('-180 days'));

        // Delete old events (except system errors)
        $deleted_events = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM $events_table
                WHERE created_at < %s
                AND event_type != 'system_error'",
                $cutoff_date,
            ),
        );

        // Delete very old system errors
        $deleted_errors = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM $events_table
                WHERE created_at < %s
                AND event_type = 'system_error'",
                $system_error_cutoff,
            ),
        );

        // Clean up completed queue items older than 30 days
        $queue_table = $this->table('queue');
        $queue_cutoff = date('Y-m-d H:i:s', strtotime('-30 days'));

        $deleted_queue = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM $queue_table
                WHERE sent_at < %s
                AND status = 'sent'",
                $queue_cutoff,
            ),
        );

        $this->logger->info('Database cleanup completed', [
            'deleted_events' => $deleted_events,
            'deleted_errors' => $deleted_errors,
            'deleted_queue' => $deleted_queue,
            'cutoff_days' => $days,
        ]);

        return [
            'events_deleted' => $deleted_events,
            'errors_deleted' => $deleted_errors,
            'queue_deleted' => $deleted_queue,
        ];
    }

    /**
     * Get database health status
     */
    public function get_health_status(): array
    {
        $table_info = $this->get_table_info();

        $health = [
            'status' => 'healthy',
            'issues' => [],
            'recommendations' => [],
        ];

        // Check if tables exist
        if (!$table_info['events_table']['exists'] || !$table_info['queue_table']['exists']) {
            $health['status'] = 'critical';
            $health['issues'][] = 'Database tables are missing';
        }

        // Check table sizes
        if ($table_info['events_table']['size'] > 100) { // 100MB
            $health['status'] = 'warning';
            $health['recommendations'][] = 'Consider cleaning up old email events (current size: ' . $table_info['events_table']['size'] . 'MB)';
        }

        if ($table_info['queue_table']['size'] > 50) { // 50MB
            $health['status'] = 'warning';
            $health['recommendations'][] = 'Consider cleaning up old queue items (current size: ' . $table_info['queue_table']['size'] . 'MB)';
        }

        // Check for too many pending queue items
        if ($table_info['queue_table']['exists']) {
            global $wpdb;
            $queue_table = $this->table('queue');
            $pending_count = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'");

            if ($pending_count > 1000) {
                $health['status'] = 'warning';
                $health['issues'][] = "Large number of pending emails in queue ($pending_count)";
            }
        }

        return $health;
    }

    /**
     * Create emailit_signup_forms table - Manage saved signup forms
     */
    public function create_signup_forms_table(): void
    {
        global $wpdb;

        $table_name = $this->table('signup_forms');

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id int(11) NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            slug varchar(255) NOT NULL,
            description text DEFAULT '',
            status varchar(20) DEFAULT 'active',
            fields json NOT NULL,
            settings json NOT NULL,
            style json NOT NULL,
            compliance_settings json NOT NULL,
            submission_count int(11) DEFAULT 0,
            conversion_rate decimal(5,2) DEFAULT 0.00,
            created_by int(11) DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY slug (slug),
            KEY status (status),
            KEY created_by (created_by),
            KEY created_at (created_at)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);

        // Log the creation
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") === $table_name) {
            $this->logger->info('Signup forms table created successfully', ['table' => $table_name]);
        } else {
            $this->logger->error('Failed to create signup forms table', ['table' => $table_name]);
        }
    }

    /**
     * Create dpemail_contact_submissions table - Contact form submissions
     */
    public function create_contact_submissions_table(): void
    {
        global $wpdb;

        $table_name = $this->table('contact_submissions');
        $subscribers_table = $this->table('subscribers');
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            subscriber_id bigint(20) unsigned NULL,
            first_name varchar(255) NOT NULL,
            last_name varchar(255) NOT NULL,
            email varchar(255) NOT NULL,
            phone varchar(50) DEFAULT '',
            company varchar(255) DEFAULT '',
            subject varchar(255) DEFAULT '',
            message text NOT NULL,
            subscribed_to_newsletter tinyint(1) DEFAULT 0,
            email_verified tinyint(1) DEFAULT 0,
            email_verification_status varchar(50) DEFAULT 'pending',
            email_verification_result text NULL,
            ip_address varchar(45) DEFAULT '',
            user_agent text DEFAULT NULL,
            source_url varchar(500) DEFAULT '',
            referrer varchar(500) DEFAULT '',
            status varchar(20) DEFAULT 'unread',
            custom_fields text NULL,
            admin_notes text NULL,
            responded_at datetime NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY email (email),
            KEY subscriber_id (subscriber_id),
            KEY status (status),
            KEY created_at (created_at),
            KEY email_verified (email_verified),
            FOREIGN KEY (subscriber_id) REFERENCES {$subscribers_table}(id) ON DELETE SET NULL
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);

        // Log the creation
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") === $table_name) {
            $this->logger->info('Contact submissions table created successfully', ['table' => $table_name]);
        } else {
            $this->logger->error('Failed to create contact submissions table', ['table' => $table_name]);
        }
    }

    /**
     * Create dpemail_email_verifications table - Email verification cache
     */
    public function create_email_verifications_table(): void
    {
        global $wpdb;

        $table_name = $this->table('email_verifications');
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            email varchar(255) NOT NULL,
            verification_status varchar(50) NOT NULL,
            is_valid tinyint(1) DEFAULT 0,
            is_disposable tinyint(1) DEFAULT 0,
            is_role_account tinyint(1) DEFAULT 0,
            smtp_valid tinyint(1) DEFAULT 0,
            risk_score int(11) DEFAULT 0,
            provider_response text NULL,
            last_verified_at datetime NOT NULL,
            next_verification_at datetime NULL,
            verification_count int(11) DEFAULT 1,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY email (email),
            KEY verification_status (verification_status),
            KEY is_valid (is_valid),
            KEY last_verified_at (last_verified_at),
            KEY next_verification_at (next_verification_at)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);

        // Log the creation
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") === $table_name) {
            $this->logger->info('Email verifications table created successfully', ['table' => $table_name]);
        } else {
            $this->logger->error('Failed to create email verifications table', ['table' => $table_name]);
        }
    }
}
