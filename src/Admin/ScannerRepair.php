<?php

declare(strict_types=1);

namespace DpemailWP\Admin;

class ScannerRepair
{
    public function __construct()
    {
        add_action('wp_ajax_dpemail_fix_scanner_events', $this->handle_fix_scanner_events(...));
    }

    public function add_admin_menu(): void
    {
        add_submenu_page(
            'tools.php',
            'Fix Scanner Events',
            'Fix Scanner Events',
            'manage_options',
            'dpemail-fix-scanner-events',
            $this->admin_page(...),
        );
    }

    public function admin_page(): void
    {
        ?>
        <div class="wrap">
            <h1>Fix Scanner Events</h1>
            <p>This tool identifies and flags email security scanner events (e.g. Microsoft Defender for Office 365) that have inflated your analytics. Run this once after upgrading to correct historical data.</p>

            <div class="notice notice-info">
                <p><strong>What this does:</strong></p>
                <ul style="list-style: disc; padding-left: 2em;">
                    <li>Backfills the <code>ip_address</code> column from stored JSON event data</li>
                    <li>Marks events from known Microsoft Defender / EOP IP subnets as <code>is_bot = 1</code></li>
                    <li>Flags any IP that clicked for 3+ distinct recipients in 24h as a scanner</li>
                    <li>Clears the analytics cache so the dashboard reloads with corrected numbers</li>
                </ul>
                <p>This operation is safe to run multiple times.</p>
            </div>

            <div id="dpemail-scanner-status">
                <button type="button" id="preview-scanner-events" class="button">Preview Affected Events</button>
                <div id="preview-results" style="margin-top: 1em;"></div>
            </div>

            <div id="dpemail-scanner-fix" style="margin-top: 1.5em;">
                <button type="button" id="fix-scanner-events" class="button button-primary">Fix Scanner Events</button>
                <div id="fix-results" style="margin-top: 1em;"></div>
            </div>
        </div>

        <script>
        jQuery(document).ready(function($) {
            var nonce = '<?php echo wp_create_nonce('dpemail_fix_scanner_events'); ?>';

            $('#preview-scanner-events').click(function() {
                var btn = $(this);
                btn.prop('disabled', true).text('Checking...');
                $.post(ajaxurl, { action: 'dpemail_fix_scanner_events', operation: 'preview', nonce: nonce }, function(response) {
                    $('#preview-results').html(response.data);
                    btn.prop('disabled', false).text('Preview Affected Events');
                });
            });

            $('#fix-scanner-events').click(function() {
                if (!confirm('This will permanently mark scanner events as bots and clear the analytics cache. Proceed?')) {
                    return;
                }
                var btn = $(this);
                btn.prop('disabled', true).text('Fixing...');
                $.post(ajaxurl, { action: 'dpemail_fix_scanner_events', operation: 'fix', nonce: nonce }, function(response) {
                    $('#fix-results').html(response.data);
                    btn.prop('disabled', false).text('Fix Scanner Events');
                });
            });

            // Auto-preview on load
            $('#preview-scanner-events').click();
        });
        </script>
        <?php
    }

    public function handle_fix_scanner_events(): void
    {
        check_ajax_referer('dpemail_fix_scanner_events', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        $operation = sanitize_text_field($_POST['operation'] ?? '');

        if ($operation === 'preview') {
            $this->preview_scanner_events();
        } elseif ($operation === 'fix') {
            $this->run_scanner_fix();
        } else {
            wp_send_json_error('Invalid operation');
        }
    }

    /**
     * SQL WHERE fragment matching all known scanner subnets.
     * Assumes the ip_address column has already been populated.
     * Covers: Microsoft Defender/EOP, Broadcom/Symantec, Fortinet FortiMail.
     * Proofpoint/Mimecast/Barracuda are caught by the behavioural heuristic instead.
     */
    private function scanner_subnet_sql(): string
    {
        return "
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
        ";
    }

    private function preview_scanner_events(): void
    {
        global $wpdb;
        $events_table = \DpemailWP\Database\TableResolver::get('events');
        $subnet_sql   = $this->scanner_subnet_sql();

        $total           = (int) $wpdb->get_var("SELECT COUNT(*) FROM $events_table WHERE event_type IN ('clicked','opened')");
        $already_flagged = (int) $wpdb->get_var("SELECT COUNT(*) FROM $events_table WHERE is_bot = 1");
        $null_ip         = (int) $wpdb->get_var("SELECT COUNT(*) FROM $events_table WHERE ip_address IS NULL AND JSON_EXTRACT(event_data, '$.ip_address') IS NOT NULL");

        $subnet_count = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM $events_table
            WHERE event_type IN ('clicked', 'opened')
              AND ip_address IS NOT NULL
              AND is_bot = 0
              AND ($subnet_sql)",
        );

        $no_open_count = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM $events_table e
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

        $output  = '<table class="widefat" style="max-width:500px;"><tbody>';
        $output .= '<tr><td>Total click/open events</td><td><strong>' . number_format($total) . '</strong></td></tr>';
        $output .= '<tr><td>Already flagged as bots</td><td><strong>' . number_format($already_flagged) . '</strong></td></tr>';
        $output .= '<tr><td>Rows with IP to backfill from JSON</td><td><strong>' . number_format($null_ip) . '</strong></td></tr>';
        $output .= '<tr><td>Events in known scanner subnets (unflagged)</td><td><strong>' . number_format($subnet_count) . '</strong></td></tr>';
        $output .= '<tr><td>Click-only events with no matching open (unflagged)</td><td><strong>' . number_format($no_open_count) . '</strong></td></tr>';
        $output .= '</tbody></table>';

        wp_send_json_success($output);
    }

    private function run_scanner_fix(): void
    {
        global $wpdb;
        $events_table = \DpemailWP\Database\TableResolver::get('events');
        $subnet_sql   = $this->scanner_subnet_sql();

        // Step 1: Backfill ip_address from JSON
        $backfilled = $wpdb->query(
            "UPDATE $events_table
            SET ip_address = JSON_UNQUOTE(JSON_EXTRACT(event_data, '$.ip_address'))
            WHERE ip_address IS NULL
              AND JSON_EXTRACT(event_data, '$.ip_address') IS NOT NULL",
        );

        // Step 2: Flag known scanner subnets (Microsoft, Broadcom, Fortinet)
        $subnet_flagged = $wpdb->query(
            "UPDATE $events_table SET is_bot = 1
            WHERE event_type IN ('clicked', 'opened')
              AND ip_address IS NOT NULL
              AND is_bot = 0
              AND ($subnet_sql)",
        );

        // Step 3: Behavioural — flag IPs that clicked for 3+ recipients in any 24h window
        $scanner_ips = $wpdb->get_col(
            "SELECT ip_address
            FROM $events_table
            WHERE event_type = 'clicked'
              AND ip_address IS NOT NULL AND ip_address != ''
              AND is_bot = 0
            GROUP BY ip_address, DATE(created_at)
            HAVING COUNT(DISTINCT recipient) >= 3",
        );

        $behavioral_flagged = 0;
        foreach ($scanner_ips as $ip) {
            $rows = $wpdb->query($wpdb->prepare(
                "UPDATE $events_table SET is_bot = 1
                WHERE ip_address = %s
                  AND event_type IN ('clicked', 'opened')
                  AND is_bot = 0",
                $ip,
            ));
            if ($rows !== false) {
                $behavioral_flagged += $rows;
            }
        }

        // Step 4: Flag clicks with no corresponding open (historical events with NULL ip)
        $no_open_flagged = $wpdb->query(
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

        // Step 5: Clear analytics cache
        delete_option('dpemail_analytics_cache');
        delete_option('dpemail_analytics_cache_timestamp');

        $output  = '<div class="notice notice-success"><p><strong>Done!</strong></p></div>';
        $output .= '<table class="widefat" style="max-width:500px;"><tbody>';
        $output .= '<tr><td>IP addresses backfilled from JSON</td><td><strong>' . number_format((int) $backfilled) . '</strong></td></tr>';
        $output .= '<tr><td>Events flagged via known subnets</td><td><strong>' . number_format((int) $subnet_flagged) . '</strong></td></tr>';
        $output .= '<tr><td>Events flagged via behavioural heuristic</td><td><strong>' . number_format($behavioral_flagged) . '</strong></td></tr>';
        $output .= '<tr><td>Events flagged via click-without-open heuristic</td><td><strong>' . number_format((int) $no_open_flagged) . '</strong></td></tr>';
        $output .= '<tr><td>Analytics cache</td><td><strong>Cleared</strong></td></tr>';
        $output .= '</tbody></table>';
        $output .= '<p>Reload the <a href="' . esc_url(admin_url('admin.php?page=dpemail-analytics')) . '">Analytics Dashboard</a> to see corrected numbers.</p>';

        wp_send_json_success($output);
    }
}
