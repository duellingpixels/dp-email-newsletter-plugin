<?php

declare(strict_types=1);

namespace DpemailWP\Admin;

class DatabaseFix
{
    public function __construct()
    {
        add_action('wp_ajax_dpemail_fix_database', $this->handle_database_fix(...));
    }

    public function add_admin_menu(): void
    {
        add_submenu_page(
            'tools.php',
            'EmailitWP Database Fix',
            'EmailitWP Database Fix',
            'manage_options',
            'dpemail-database-fix',
            $this->admin_page(...),
        );
    }

    public function admin_page(): void
    {
        ?>
        <div class="wrap">
            <h1>EmailitWP Database Fix</h1>
            <p>This tool will check and fix the database structure for the EmailitWP signup forms.</p>

            <div id="dpemail-db-status">
                <h2>Current Status</h2>
                <button type="button" id="check-database" class="button">Check Database Structure</button>
                <div id="check-results"></div>
            </div>

            <div id="dpemail-db-fix" style="display: none;">
                <h2>Fix Database</h2>
                <button type="button" id="fix-database" class="button button-primary">Add Missing Columns</button>
                <div id="fix-results"></div>
            </div>
        </div>

        <script>
        jQuery(document).ready(function($) {
            $('#check-database').click(function() {
                var button = $(this);
                button.prop('disabled', true).text('Checking...');

                $.post(ajaxurl, {
                    action: 'dpemail_fix_database',
                    operation: 'check',
                    nonce: '<?php echo wp_create_nonce('emailit_db_fix'); ?>'
                }, function(response) {
                    $('#check-results').html(response.data);
                    if (response.success && response.needs_fix) {
                        $('#dpemail-db-fix').show();
                    }
                    button.prop('disabled', false).text('Check Database Structure');
                });
            });

            $('#fix-database').click(function() {
                var button = $(this);
                button.prop('disabled', true).text('Fixing...');

                $.post(ajaxurl, {
                    action: 'dpemail_fix_database',
                    operation: 'fix',
                    nonce: '<?php echo wp_create_nonce('emailit_db_fix'); ?>'
                }, function(response) {
                    $('#fix-results').html(response.data);
                    button.prop('disabled', false).text('Add Missing Columns');

                    if (response.success) {
                        setTimeout(function() {
                            $('#check-database').click(); // Re-check after fix
                        }, 1000);
                    }
                });
            });

            // Auto-check on page load
            $('#check-database').click();
        });
        </script>
        <?php
    }

    public function handle_database_fix(): void
    {
        check_ajax_referer('emailit_db_fix', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        $operation = isset($_POST['operation']) ? sanitize_key(wp_unslash($_POST['operation'])) : '';

        if ($operation === 'check') {
            $this->check_database_structure();
        } elseif ($operation === 'fix') {
            $this->fix_database_structure();
        } else {
            wp_send_json_error('Invalid operation');
        }
    }

    private function check_database_structure(): void
    {
        global $wpdb;

        $table_name = \DpemailWP\Database\TableResolver::get('subscribers');

        // Check if table exists
        $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$table_name'") === $table_name;

        if (!$table_exists) {
            wp_send_json_error('<div class="notice notice-error"><p><strong>ERROR:</strong> Table ' . $table_name . ' does not exist!</p></div>');
            return;
        }

        // Get current columns
        $columns = $wpdb->get_results("DESCRIBE $table_name");
        $existing_columns = array_column($columns, 'Field');

        // Required columns for signup form
        $required_columns = [
            'email', 'first_name', 'last_name', 'phone', 'status', 'source',
            'ip_address', 'user_agent', 'consent_date', 'consent_method',
            'privacy_consent', 'terms_consent', 'confirmation_token', 'confirmed_at',
        ];

        $missing_columns = array_diff($required_columns, $existing_columns);

        $output = '<div class="notice notice-info"><p><strong>Table:</strong> ' . $table_name . '</p></div>';

        $output .= '<h3>Current Columns</h3>';
        $output .= '<ul>';
        foreach ($existing_columns as $column) {
            $output .= '<li>' . esc_html($column) . '</li>';
        }
        $output .= '</ul>';

        if ($missing_columns === []) {
            $output .= '<div class="notice notice-success"><p><strong>✅ All required columns exist!</strong></p></div>';
            wp_send_json_success($output, 200);
        } else {
            $output .= '<h3>Missing Columns</h3>';
            $output .= '<div class="notice notice-warning"><p><strong>⚠️ Missing ' . \count($missing_columns) . ' required columns:</strong></p>';
            $output .= '<ul>';
            foreach ($missing_columns as $column) {
                $output .= '<li style="color: red;"><strong>' . esc_html($column) . '</strong></li>';
            }
            $output .= '</ul></div>';

            $response_data = ['needs_fix' => true];
            wp_send_json_success($output, 200, $response_data);
        }
    }

    private function fix_database_structure(): void
    {
        global $wpdb;

        $table_name = \DpemailWP\Database\TableResolver::get('subscribers');

        // Get existing columns
        $existing_columns = $wpdb->get_col("DESCRIBE $table_name", 0);

        // Define columns to add
        $columns_to_add = [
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

        $added = [];
        $failed = [];
        $already_exists = [];

        foreach ($columns_to_add as $column_name => $column_definition) {
            // Check if column already exists
            if (\in_array($column_name, $existing_columns, true)) {
                $already_exists[] = $column_name;
                continue;
            }

            // Add the column
            $sql = "ALTER TABLE $table_name ADD COLUMN $column_name $column_definition";
            $result = $wpdb->query($sql);

            if ($result !== false) {
                $added[] = $column_name;
            } else {
                $failed[] = [
                    'column' => $column_name,
                    'error' => $wpdb->last_error,
                ];
            }
        }

        // Build response
        $output = '<h3>Database Fix Results</h3>';

        if ($already_exists !== []) {
            $output .= '<div class="notice notice-info"><p><strong>Already existed:</strong> ' . implode(', ', $already_exists) . '</p></div>';
        }

        if ($added !== []) {
            $output .= '<div class="notice notice-success"><p><strong>✅ Successfully added ' . \count($added) . ' columns:</strong></p>';
            $output .= '<ul>';
            foreach ($added as $column) {
                $output .= '<li>' . esc_html($column) . '</li>';
            }
            $output .= '</ul></div>';
        }

        if ($failed !== []) {
            $output .= '<div class="notice notice-error"><p><strong>❌ Failed to add ' . \count($failed) . ' columns:</strong></p>';
            $output .= '<ul>';
            foreach ($failed as $failure) {
                $output .= '<li>' . esc_html($failure['column']) . ' - Error: ' . esc_html($failure['error']) . '</li>';
            }
            $output .= '</ul></div>';
        }

        if ($added === [] && $failed === []) {
            $output .= '<div class="notice notice-info"><p>No changes were needed.</p></div>';
        }

        wp_send_json_success($output);
    }
}
