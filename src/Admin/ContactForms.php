<?php

declare(strict_types=1);

namespace DpemailWP\Admin;

use DpemailWP\Database\ContactSubmissions;
use DpemailWP\Utils\Logger;

/**
 * Contact Forms Admin Management
 *
 * Admin interface for viewing and managing contact form submissions.
 * Provides list view, filters, search, export, and statistics.
 *
 * @since 3.0.0
 */
class ContactForms
{
    /**
     * Database helper for contact submissions
     */
    private \DpemailWP\Database\ContactSubmissions $submissions_db;

    /**
     * Logger instance
     */
    private \DpemailWP\Utils\Logger $logger;

    /**
     * Page slug
     */
    private string $page_slug = 'dpemail-contact-forms';

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->submissions_db = new ContactSubmissions();
        $this->logger = new Logger();

        // Register AJAX handlers
        add_action('wp_ajax_dpemail_get_submission', $this->ajax_get_submission(...));
        add_action('wp_ajax_dpemail_update_submission_status', $this->ajax_update_submission_status(...));
        add_action('wp_ajax_dpemail_bulk_action_submissions', $this->ajax_bulk_action(...));
        add_action('wp_ajax_dpemail_export_submissions_csv', $this->ajax_export_csv(...));

        // Keep the screen's nonce alive in long-lived tabs.
        // `wp_refresh_nonces` is the load-bearing one: when the heartbeat's own
        // nonce is dead, wp_ajax_heartbeat() answers and returns *before*
        // `heartbeat_received` ever fires. See refresh_heartbeat_nonce().
        add_filter('wp_refresh_nonces', $this->refresh_heartbeat_nonce(...), 10, 2);
        add_filter('heartbeat_received', $this->refresh_heartbeat_nonce(...), 10, 2);

        // Enqueue admin scripts
        add_action('admin_enqueue_scripts', $this->enqueue_admin_assets(...));
    }

    /**
     * Re-issue the screen's nonce over the WordPress heartbeat.
     *
     * WordPress hashes every nonce against the current session token. Security
     * plugins that rotate that token on a timer (on some hardened hosting stacks,
     * for example) therefore kill every nonce already printed into an open
     * page: the user stays logged in and the page still renders, but the next
     * AJAX call fails its nonce check. That is invisible to the user, who just
     * sees "Security check failed" until they think to reload.
     *
     * Refreshing on each heartbeat keeps tabs that sit open — a phone left on
     * the submissions list, typically — working across a rotation.
     *
     * Hooked to both `wp_refresh_nonces` and `heartbeat_received`. The former
     * carries the fix: a rotation kills the heartbeat's own nonce too, and
     * wp_ajax_heartbeat() short-circuits on `false === $nonce_state` — sending
     * the response straight after `wp_refresh_nonces` and never reaching
     * `heartbeat_received`. This is the same hook core uses to re-issue its
     * post and heartbeat nonces.
     *
     * @param array<string, mixed> $response Heartbeat response payload.
     * @param array<string, mixed> $data     Data sent by the browser.
     * @return array<string, mixed>
     */
    public function refresh_heartbeat_nonce(array $response, array $data): array
    {
        if (empty($data['dpemail_contact_forms_refresh_nonce'])) {
            return $response;
        }

        if (!current_user_can('manage_dpemail_contacts')) {
            return $response;
        }

        $response['dpemail_contact_forms_nonce'] = wp_create_nonce('dpemail_contact_forms_nonce');

        return $response;
    }

    /**
     * Payload returned when a nonce fails verification.
     *
     * Carries a machine-readable code so the browser can pull a fresh nonce
     * off the heartbeat and retry once, rather than dead-ending the user.
     *
     * @return array{message: string, code: string}
     */
    private function invalid_nonce_response(): array
    {
        return [
            'message' => __('Your session was refreshed. Please try again.', 'dp-email-newsletter'),
            'code' => 'invalid_nonce',
        ];
    }

    /**
     * Convert a CSV field list into one RFC4180-compatible line.
     *
     * @param array<int, scalar|null> $fields
     */
    private function to_csv_line(array $fields): string
    {
        $escaped = array_map(
            static function ($value): string {
                $string_value = (string) ($value ?? '');
                $string_value = str_replace('"', '""', $string_value);
                return '"' . $string_value . '"';
            },
            $fields,
        );

        return implode(',', $escaped) . "\r\n";
    }

    /**
     * Add admin menu
     */
    public function add_admin_menu(): void
    {
        // Add top-level menu
        add_menu_page(
            __('Contacts', 'dp-email-newsletter'),
            __('Contacts', 'dp-email-newsletter'),
            'manage_dpemail_contacts',
            $this->page_slug,
            $this->render_admin_page(...),
            'dashicons-feedback',
            31,
        );

        // Rename the auto-created first submenu item to "Contact Forms"
        global $submenu;
        if (isset($submenu[$this->page_slug])) {
            $submenu[$this->page_slug][0][0] = __('Contact Forms', 'dp-email-newsletter');
        }
    }

    /**
     * Enqueue admin assets
     *
     * @param string $hook Current admin page hook
     */
    public function enqueue_admin_assets($hook): void
    {
        // Only load on our admin page
        if (!str_contains($hook, $this->page_slug)) {
            return;
        }

        // Enqueue admin CSS
        wp_enqueue_style(
            'dpemail-admin-contact-forms',
            plugins_url('assets/css/admin-contact-forms.css', \dirname(__DIR__)),
            ['dpemail-admin-common'],
            DPEMAIL_WP_VERSION,
        );

        // Enqueue admin JS
        // `heartbeat` carries the nonce refresh — see refresh_heartbeat_nonce()
        wp_enqueue_script(
            'dpemail-admin-contact-forms',
            plugins_url('assets/js/admin-contact-forms.js', \dirname(__DIR__)),
            ['jquery', 'heartbeat'],
            DPEMAIL_WP_VERSION,
            true,
        );

        // Localize script with AJAX settings
        wp_localize_script('dpemail-admin-contact-forms', 'dpemailContactForms', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('dpemail_contact_forms_nonce'),
            // Submission to open on load, from the "View" link in notification emails
            'open_submission' => isset($_GET['id']) ? absint(wp_unslash($_GET['id'])) : 0,
            'strings' => [
                'confirm_delete' => __('Are you sure you want to delete the selected submissions?', 'dp-email-newsletter'),
                'confirm_bulk_delete' => __('Are you sure you want to delete %d submissions?', 'dp-email-newsletter'),
                'error_loading' => __('Error loading submission details', 'dp-email-newsletter'),
                'export_success' => __('Export completed successfully', 'dp-email-newsletter'),
                'export_error' => __('Error exporting submissions', 'dp-email-newsletter'),
            ],
        ]);
    }

    /**
     * Render admin page
     */
    public function render_admin_page(): void
    {
        // Get current tab
        $current_tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : 'submissions';

        // Handle settings save before any output
        if ($current_tab === 'settings') {
            $this->maybe_save_settings();
            $this->maybe_send_weekly_summary();
        }

        ?>
        <div class="wrap dpemail-admin-page">
            <h1 class="wp-heading-inline"><?php _e('Contact Forms', 'dp-email-newsletter'); ?></h1>

            <!-- Tabs -->
            <nav class="nav-tab-wrapper wp-clearfix" style="margin-top: 20px;">
                <a href="<?php echo esc_url(admin_url('admin.php?page=' . $this->page_slug . '&tab=submissions')); ?>"
                   class="nav-tab <?php echo $current_tab === 'submissions' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('Submissions', 'dp-email-newsletter'); ?>
                </a>
                <a href="<?php echo esc_url(admin_url('admin.php?page=' . $this->page_slug . '&tab=statistics')); ?>"
                   class="nav-tab <?php echo $current_tab === 'statistics' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('Statistics', 'dp-email-newsletter'); ?>
                </a>
                <a href="<?php echo esc_url(admin_url('admin.php?page=' . $this->page_slug . '&tab=settings')); ?>"
                   class="nav-tab <?php echo $current_tab === 'settings' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('Settings', 'dp-email-newsletter'); ?>
                </a>
            </nav>

            <div class="tab-content">
                <?php
                match ($current_tab) {
                    'statistics' => $this->render_statistics_tab(),
                    'settings'   => $this->render_settings_tab(),
                    default      => $this->render_submissions_tab(),
                };
        ?>
            </div>
        </div>
        <?php
    }

    /**
     * Render submissions tab
     */
    private function render_submissions_tab(): void
    {
        // Get filter parameters
        $page = isset($_GET['paged']) ? max(1, \intval(wp_unslash($_GET['paged']))) : 1;
        $per_page = 50;
        $offset = ($page - 1) * $per_page;
        $filters = [
            'status' => isset($_GET['filter_status']) ? sanitize_text_field(wp_unslash($_GET['filter_status'])) : '',
            'subject' => isset($_GET['filter_subject']) ? sanitize_text_field(wp_unslash($_GET['filter_subject'])) : '',
            'email_verified' => isset($_GET['filter_verified']) ? sanitize_text_field(wp_unslash($_GET['filter_verified'])) : '',
            'search' => isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '',
            'date_from' => isset($_GET['date_from']) ? sanitize_text_field(wp_unslash($_GET['date_from'])) : '',
            'date_to' => isset($_GET['date_to']) ? sanitize_text_field(wp_unslash($_GET['date_to'])) : '',
            'limit' => $per_page,
            'offset' => $offset,
        ];
        // Get submissions
        $submissions = $this->submissions_db->get_submissions($filters);
        $total_items = $this->submissions_db->get_submissions_count($filters);
        $total_pages = ceil($total_items / $per_page);
        // Get unique subjects for filter dropdown
        $subjects = $this->get_unique_subjects();
        ?>
        <div class="dpemail-submissions-wrapper">
            <!-- Toolbar -->
            <div class="dpemail-submissions-toolbar">

                <!-- Filter form -->
                <form method="get" id="submissions-filter-form" class="dpemail-filter-group">
                    <input type="hidden" name="page" value="<?php echo esc_attr($this->page_slug); ?>">
                    <input type="hidden" name="tab" value="submissions">

                    <input type="search" name="s"
                           value="<?php echo esc_attr($filters['search']); ?>"
                           placeholder="<?php esc_attr_e('Search by name or email…', 'dp-email-newsletter'); ?>">

                    <select name="filter_status">
                        <option value=""><?php _e('All Statuses', 'dp-email-newsletter'); ?></option>
                        <option value="unread"    <?php selected($filters['status'], 'unread'); ?>><?php _e('Unread', 'dp-email-newsletter'); ?></option>
                        <option value="read"      <?php selected($filters['status'], 'read'); ?>><?php _e('Read', 'dp-email-newsletter'); ?></option>
                        <option value="responded" <?php selected($filters['status'], 'responded'); ?>><?php _e('Responded', 'dp-email-newsletter'); ?></option>
                    </select>

                    <select name="filter_subject">
                        <option value=""><?php _e('All Subjects', 'dp-email-newsletter'); ?></option>
                        <?php foreach ($subjects as $subject) : ?>
                            <option value="<?php echo esc_attr($subject); ?>" <?php selected($filters['subject'], $subject); ?>><?php echo esc_html($subject); ?></option>
                        <?php endforeach; ?>
                    </select>

                    <select name="filter_verified">
                        <option value=""><?php _e('All Emails', 'dp-email-newsletter'); ?></option>
                        <option value="1" <?php selected($filters['email_verified'], '1'); ?>><?php _e('Verified Only', 'dp-email-newsletter'); ?></option>
                        <option value="0" <?php selected($filters['email_verified'], '0'); ?>><?php _e('Unverified Only', 'dp-email-newsletter'); ?></option>
                    </select>

                    <input type="date" name="date_from" value="<?php echo esc_attr($filters['date_from']); ?>" title="<?php esc_attr_e('From date', 'dp-email-newsletter'); ?>">
                    <input type="date" name="date_to"   value="<?php echo esc_attr($filters['date_to']); ?>"   title="<?php esc_attr_e('To date', 'dp-email-newsletter'); ?>">

                    <button type="submit" class="button button-primary"><?php _e('Filter', 'dp-email-newsletter'); ?></button>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=' . $this->page_slug . '&tab=submissions')); ?>" class="button"><?php _e('Clear', 'dp-email-newsletter'); ?></a>
                </form>

                <!-- Bulk actions -->
                <div class="dpemail-filter-group">
                    <select id="bulk-action-selector-top">
                        <option value="-1"><?php _e('Bulk Actions', 'dp-email-newsletter'); ?></option>
                        <option value="mark_read"><?php _e('Mark as Read', 'dp-email-newsletter'); ?></option>
                        <option value="mark_unread"><?php _e('Mark as Unread', 'dp-email-newsletter'); ?></option>
                        <option value="delete"><?php _e('Delete', 'dp-email-newsletter'); ?></option>
                    </select>
                    <button type="button" class="button" id="doaction"><?php _e('Apply', 'dp-email-newsletter'); ?></button>
                </div>

                <!-- Right-side actions -->
                <div class="dpemail-toolbar-right">
                    <button type="button" class="button" id="export-submissions"><?php _e('Export to CSV', 'dp-email-newsletter'); ?></button>
                    <span class="dpemail-item-count">
                        <?php printf(_n('%s item', '%s items', $total_items, 'dp-email-newsletter'), number_format_i18n($total_items)); ?>
                    </span>
                </div>

            </div>

            <!-- Submissions table -->
            <table class="wp-list-table widefat fixed striped" id="submissions-table">
                <thead>
                    <tr>
                        <td class="check-column">
                            <input type="checkbox" id="cb-select-all">
                        </td>
                        <th><?php
        _e('Name', 'dp-email-newsletter');
        ?></th>
                        <th><?php
        _e('Email', 'dp-email-newsletter');
        ?></th>
                        <th><?php
        _e('Subject', 'dp-email-newsletter');
        ?></th>
                        <th><?php
        _e('Verified', 'dp-email-newsletter');
        ?></th>
                        <th><?php
        _e('Status', 'dp-email-newsletter');
        ?></th>
                        <th><?php
        _e('Date', 'dp-email-newsletter');
        ?></th>
                        <th><?php
        _e('Actions', 'dp-email-newsletter');
        ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php
        if (empty($submissions)) : ?>
                        <tr>
                            <td colspan="8" style="text-align: center; padding: 40px;">
                                <?php _e('No submissions found.', 'dp-email-newsletter'); ?>
                            </td>
                        </tr>
                    <?php else : ?>
                        <?php foreach ($submissions as $submission) : ?>
                            <tr class="submission-row <?php echo $submission->status === 'unread' ? 'unread' : ''; ?>"
                                data-submission-id="<?php echo esc_attr($submission->id); ?>">
                                <th class="check-column">
                                    <input type="checkbox" class="submission-checkbox" value="<?php echo esc_attr($submission->id); ?>">
                                </th>
                                <td>
                                    <strong><?php echo esc_html($submission->first_name . ' ' . $submission->last_name); ?></strong>
                                    <?php if (!empty($submission->company)) : ?>
                                        <br><small><?php echo esc_html($submission->company); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="mailto:<?php echo esc_attr($submission->email); ?>">
                                        <?php echo esc_html($submission->email); ?>
                                    </a>
                                    <?php if (!empty($submission->phone)) : ?>
                                        <br><small><?php echo esc_html($submission->phone); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo esc_html($submission->subject ?: '—'); ?></td>
                                <td>
                                    <?php if ($submission->email_verified) : ?>
                                        <span class="dashicons dashicons-yes-alt" style="color: #46b450;" title="<?php _e('Email Verified', 'dp-email-newsletter'); ?>"></span>
                                    <?php else : ?>
                                        <span class="dashicons dashicons-warning" style="color: #ffb900;" title="<?php _e('Email Not Verified', 'dp-email-newsletter'); ?>"></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php
                                    $status_labels = [
                                        'unread' => __('Unread', 'dp-email-newsletter'),
                                        'read' => __('Read', 'dp-email-newsletter'),
                                        'responded' => __('Responded', 'dp-email-newsletter'),
                                    ];
                            echo esc_html($status_labels[$submission->status] ?? $submission->status);
                            ?>
                                </td>
                                <td><?php echo esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $submission->created_at)); ?></td>
                                <td>
                                    <button type="button"
                                            class="button button-small view-submission"
                                            data-submission-id="<?php echo esc_attr($submission->id); ?>">
                                        <?php _e('View', 'dp-email-newsletter'); ?>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif;
        ?>
                </tbody>
            </table>

            <!-- Pagination -->
            <?php
        if ($total_pages > 1) : ?>
                <div class="tablenav bottom">
                    <div class="tablenav-pages">
                        <?php
                        echo paginate_links([
                            'base' => add_query_arg('paged', '%#%'),
                            'format' => '',
                            'prev_text' => __('&laquo;'),
                            'next_text' => __('&raquo;'),
                            'total' => $total_pages,
                            'current' => $page,
                        ]);
            ?>
                    </div>
                </div>
            <?php endif;
        ?>
        </div>

        <!-- Submission detail modal -->
        <div id="submission-modal" class="dpemail-modal">
            <div class="dpemail-modal-overlay"></div>
            <div class="dpemail-modal-content">
                <div class="dpemail-modal-header">
                    <h2><?php
        _e('Submission Details', 'dp-email-newsletter');
        ?></h2>
                    <button type="button" class="dpemail-modal-close">&times;</button>
                </div>
                <div class="dpemail-modal-body" id="submission-detail-content">
                    <div class="loading"><?php
        _e('Loading...', 'dp-email-newsletter');
        ?></div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render statistics tab
     */
    private function render_statistics_tab(): void
    {
        $stats = $this->submissions_db->get_statistics();

        ?>
        <div class="dpemail-statistics-wrapper">
            <!-- Summary cards -->
            <div class="dpemail-stats-cards">
                <div class="dpemail-stat-card">
                    <div class="stat-number"><?php echo number_format_i18n($stats['total']); ?></div>
                    <div class="stat-label"><?php _e('Total Submissions', 'dp-email-newsletter'); ?></div>
                </div>

                <div class="dpemail-stat-card">
                    <div class="stat-number"><?php echo number_format_i18n($stats['unread']); ?></div>
                    <div class="stat-label"><?php _e('Unread', 'dp-email-newsletter'); ?></div>
                </div>

                <div class="dpemail-stat-card">
                    <div class="stat-number"><?php echo number_format_i18n($stats['today']); ?></div>
                    <div class="stat-label"><?php _e('Today', 'dp-email-newsletter'); ?></div>
                </div>

                <div class="dpemail-stat-card">
                    <div class="stat-number"><?php echo number_format_i18n($stats['this_week']); ?></div>
                    <div class="stat-label"><?php _e('This Week', 'dp-email-newsletter'); ?></div>
                </div>

                <div class="dpemail-stat-card">
                    <div class="stat-number"><?php echo number_format_i18n($stats['this_month']); ?></div>
                    <div class="stat-label"><?php _e('This Month', 'dp-email-newsletter'); ?></div>
                </div>

                <div class="dpemail-stat-card">
                    <div class="stat-number"><?php echo number_format_i18n($stats['verification_rate']); ?>%</div>
                    <div class="stat-label"><?php _e('Verification Rate', 'dp-email-newsletter'); ?></div>
                </div>
            </div>

            <!-- Submissions by subject -->
            <?php if (!empty($stats['by_subject'])) : ?>
                <div class="dpemail-stats-section">
                    <h3><?php _e('Submissions by Subject', 'dp-email-newsletter'); ?></h3>
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th><?php _e('Subject', 'dp-email-newsletter'); ?></th>
                                <th><?php _e('Count', 'dp-email-newsletter'); ?></th>
                                <th><?php _e('Percentage', 'dp-email-newsletter'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($stats['by_subject'] as $subject_stat) : ?>
                                <tr>
                                    <td><?php echo esc_html($subject_stat->subject ?: '—'); ?></td>
                                    <td><?php echo number_format_i18n($subject_stat->count); ?></td>
                                    <td>
                                        <div class="progress-bar">
                                            <div class="progress-fill"
                                                 style="width: <?php echo esc_attr($subject_stat->percentage); ?>%;">
                                                <?php echo number_format_i18n($subject_stat->percentage, 1); ?>%
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Get unique subjects from submissions
     *
     * @return array Array of unique subject values
     */
    private function get_unique_subjects()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'dpemail_contact_submissions';

        $subjects = $wpdb->get_col(
            "SELECT DISTINCT subject FROM {$table} WHERE subject != '' ORDER BY subject ASC",
        );

        return $subjects ?: [];
    }

    /**
     * AJAX: Get submission details
     */
    public function ajax_get_submission(): void
    {
        try {
            $this->logger->info('ajax_get_submission called');

            // Verify nonce - don't die on failure
            if (!check_ajax_referer('dpemail_contact_forms_nonce', 'nonce', false)) {
                $this->logger->error('Nonce verification failed');
                wp_send_json_error($this->invalid_nonce_response());
            }

            if (!current_user_can('manage_dpemail_contacts')) {
                $this->logger->error('Permission denied');
                wp_send_json_error(['message' => __('Permission denied', 'dp-email-newsletter')]);
            }

            $submission_id = isset($_POST['submission_id']) ? \intval($_POST['submission_id']) : 0;

            if ($submission_id === 0) {
                $this->logger->error('Invalid submission ID');
                wp_send_json_error(['message' => __('Invalid submission ID', 'dp-email-newsletter')]);
            }

            $submission = $this->submissions_db->get_submission($submission_id);

            if (!$submission) {
                $this->logger->error('Submission not found', ['id' => $submission_id]);
                wp_send_json_error(['message' => __('Submission not found', 'dp-email-newsletter')]);
            }

            // Mark as read
            if ($submission->status === 'unread') {
                $this->submissions_db->update_submission($submission_id, ['status' => 'read']);
            }

            // Build HTML response
            $html = $this->render_submission_detail($submission);

            wp_send_json_success(['html' => $html]);
        } catch (\Exception $e) {
            $this->logger->error('ajax_get_submission exception', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            wp_send_json_error(['message' => __('An error occurred', 'dp-email-newsletter')]);
        }
    }

    /**
     * Render submission detail HTML
     *
     * @param object $submission Submission object
     * @return string HTML content
     */
    private function render_submission_detail($submission): string|false
    {
        ob_start();
        ?>
        <div class="submission-detail">
            <div class="detail-section">
                <h3><?php _e('Contact Information', 'dp-email-newsletter'); ?></h3>
                <table class="detail-table">
                    <tr>
                        <th><?php _e('Name:', 'dp-email-newsletter'); ?></th>
                        <td><?php echo esc_html($submission->first_name . ' ' . $submission->last_name); ?></td>
                    </tr>
                    <tr>
                        <th><?php _e('Email:', 'dp-email-newsletter'); ?></th>
                        <td>
                            <a href="mailto:<?php echo esc_attr($submission->email); ?>">
                                <?php echo esc_html($submission->email); ?>
                            </a>
                            <?php if ($submission->email_verified) : ?>
                                <span class="verified-badge"><?php _e('Verified', 'dp-email-newsletter'); ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php if (!empty($submission->phone)) : ?>
                        <tr>
                            <th><?php _e('Phone:', 'dp-email-newsletter'); ?></th>
                            <td><?php echo esc_html($submission->phone); ?></td>
                        </tr>
                    <?php endif; ?>
                    <?php if (!empty($submission->company)) : ?>
                        <tr>
                            <th><?php _e('Company:', 'dp-email-newsletter'); ?></th>
                            <td><?php echo esc_html($submission->company); ?></td>
                        </tr>
                    <?php endif; ?>
                    <?php if (!empty($submission->subject)) : ?>
                        <tr>
                            <th><?php _e('Subject:', 'dp-email-newsletter'); ?></th>
                            <td><?php echo esc_html($submission->subject); ?></td>
                        </tr>
                    <?php endif; ?>
                    <?php
                    if (!empty($submission->custom_fields)) {
                        $custom = json_decode($submission->custom_fields, true);
                        if (\is_array($custom)) {
                            foreach ($custom as $cf) {
                                $label = esc_html($cf['label'] ?? '');
                                $type  = $cf['type']  ?? '';
                                $value = $cf['value'] ?? '';
                                if (($value === '' || $value === null) && $type !== 'hidden') {
                                    continue;
                                }
                                if ($value === 1 || $value === '1') {
                                    $display = __('Yes', 'dp-email-newsletter');
                                } elseif ($value === 0 || $value === '0') {
                                    $display = __('No', 'dp-email-newsletter');
                                } elseif ($value === '' || $value === null) {
                                    $display = '—';
                                } else {
                                    $display = esc_html($value);
                                }
                                echo '<tr><th>' . $label . ':</th><td>' . $display . '</td></tr>';
                            }
                        }
                    }
        ?>
                </table>
            </div>

            <div class="detail-section">
                <h3><?php _e('Message', 'dp-email-newsletter'); ?></h3>
                <div class="message-content">
                    <?php echo nl2br(esc_html($submission->message)); ?>
                </div>
            </div>

            <?php if ($submission->subscribed_to_newsletter) : ?>
                <div class="detail-section">
                    <p class="subscribed-notice">
                        <span class="dashicons dashicons-email"></span>
                        <?php _e('This person subscribed to the newsletter', 'dp-email-newsletter'); ?>
                    </p>
                </div>
            <?php endif; ?>

            <div class="detail-section">
                <h3><?php _e('Email Verification Details', 'dp-email-newsletter'); ?></h3>
                <table class="detail-table">
                    <tr>
                        <th><?php _e('Verification Status:', 'dp-email-newsletter'); ?></th>
                        <td><?php echo esc_html(ucfirst($submission->email_verification_status)); ?></td>
                    </tr>
                    <tr>
                        <th><?php _e('Verified:', 'dp-email-newsletter'); ?></th>
                        <td><?php echo $submission->email_verified ? __('Yes', 'dp-email-newsletter') : __('No', 'dp-email-newsletter'); ?></td>
                    </tr>
                </table>
            </div>

            <div class="detail-section">
                <h3><?php _e('Submission Details', 'dp-email-newsletter'); ?></h3>
                <table class="detail-table">
                    <tr>
                        <th><?php _e('Status:', 'dp-email-newsletter'); ?></th>
                        <td><?php echo esc_html(ucfirst($submission->status)); ?></td>
                    </tr>
                    <tr>
                        <th><?php _e('Submitted:', 'dp-email-newsletter'); ?></th>
                        <td><?php echo esc_html(mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $submission->created_at)); ?></td>
                    </tr>
                    <tr>
                        <th><?php _e('IP Address:', 'dp-email-newsletter'); ?></th>
                        <td><?php echo esc_html($submission->ip_address ?: '—'); ?></td>
                    </tr>
                    <?php if (!empty($submission->source_url)) : ?>
                        <tr>
                            <th><?php _e('Source URL:', 'dp-email-newsletter'); ?></th>
                            <td><a href="<?php echo esc_url($submission->source_url); ?>" target="_blank"><?php echo esc_html($submission->source_url); ?></a></td>
                        </tr>
                    <?php endif; ?>
                    <?php if (!empty($submission->referrer)) : ?>
                        <tr>
                            <th><?php _e('Came from page:', 'dp-email-newsletter'); ?></th>
                            <td><a href="<?php echo esc_url($submission->referrer); ?>" target="_blank"><?php echo esc_html($submission->referrer); ?></a></td>
                        </tr>
                    <?php endif; ?>
                </table>
            </div>

            <?php if (!empty($submission->admin_notes)) : ?>
                <div class="detail-section">
                    <h3><?php _e('Admin Notes', 'dp-email-newsletter'); ?></h3>
                    <div class="admin-notes">
                        <?php echo nl2br(esc_html($submission->admin_notes)); ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="detail-actions">
                <button type="button" class="button button-primary" onclick="window.location.href='mailto:<?php echo esc_attr($submission->email); ?>'">
                    <?php _e('Reply via Email', 'dp-email-newsletter'); ?>
                </button>
                <button type="button"
                        class="button mark-responded"
                        data-submission-id="<?php echo esc_attr($submission->id); ?>">
                    <?php _e('Mark as Responded', 'dp-email-newsletter'); ?>
                </button>
                <button type="button"
                        class="button button-link-delete delete-submission"
                        data-submission-id="<?php echo esc_attr($submission->id); ?>">
                    <?php _e('Delete', 'dp-email-newsletter'); ?>
                </button>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * AJAX: Update submission status
     */
    public function ajax_update_submission_status(): void
    {
        if (!check_ajax_referer('dpemail_contact_forms_nonce', 'nonce', false)) {
            $this->logger->error('Update status nonce verification failed');
            wp_send_json_error($this->invalid_nonce_response());
        }

        if (!current_user_can('manage_dpemail_contacts')) {
            wp_send_json_error(['message' => __('Permission denied', 'dp-email-newsletter')]);
        }

        $submission_id = isset($_POST['submission_id']) ? \intval($_POST['submission_id']) : 0;
        $status = isset($_POST['status']) ? sanitize_text_field($_POST['status']) : '';

        if (!$submission_id || !\in_array($status, ['read', 'unread', 'responded'], true)) {
            wp_send_json_error(['message' => __('Invalid parameters', 'dp-email-newsletter')]);
        }

        $data = ['status' => $status];
        if ($status === 'responded') {
            $data['responded_at'] = current_time('mysql');
        }

        $updated = $this->submissions_db->update_submission($submission_id, $data);

        if ($updated) {
            wp_send_json_success(['message' => __('Status updated successfully', 'dp-email-newsletter')]);
        } else {
            wp_send_json_error(['message' => __('Failed to update status', 'dp-email-newsletter')]);
        }
    }

    /**
     * AJAX: Bulk action handler
     */
    public function ajax_bulk_action(): void
    {
        try {
            $this->logger->info('ajax_bulk_action called');

            // Verify nonce - don't die on failure
            if (!check_ajax_referer('dpemail_contact_forms_nonce', 'nonce', false)) {
                $this->logger->error('Bulk action nonce verification failed');
                wp_send_json_error($this->invalid_nonce_response());
            }

            if (!current_user_can('manage_dpemail_contacts')) {
                $this->logger->error('Bulk action permission denied');
                wp_send_json_error(['message' => __('Permission denied', 'dp-email-newsletter')]);
            }

            $action = isset($_POST['bulk_action']) ? sanitize_text_field($_POST['bulk_action']) : '';
            $submission_ids = isset($_POST['submission_ids']) ? array_map('intval', $_POST['submission_ids']) : [];

            $this->logger->info('Bulk action parameters', [
                'action' => $action,
                'submission_ids' => $submission_ids,
            ]);

            if (empty($action) || $submission_ids === []) {
                $this->logger->error('Invalid bulk action parameters');
                wp_send_json_error(['message' => __('Invalid parameters', 'dp-email-newsletter')]);
            }

            $count = 0;

            switch ($action) {
                case 'mark_read':
                    foreach ($submission_ids as $id) {
                        if ($this->submissions_db->update_submission($id, ['status' => 'read'])) {
                            $count++;
                        }
                    }
                    break;

                case 'mark_unread':
                    foreach ($submission_ids as $id) {
                        if ($this->submissions_db->update_submission($id, ['status' => 'unread'])) {
                            $count++;
                        }
                    }
                    break;

                case 'delete':
                    foreach ($submission_ids as $id) {
                        if ($this->submissions_db->delete_submission($id)) {
                            $count++;
                        }
                    }
                    break;

                default:
                    $this->logger->error('Invalid bulk action', ['action' => $action]);
                    wp_send_json_error(['message' => __('Invalid action', 'dp-email-newsletter')]);
            }

            $this->logger->info('Bulk action completed', ['count' => $count]);

            wp_send_json_success([
                'message' => \sprintf(_n('%d submission updated', '%d submissions updated', $count, 'dp-email-newsletter'), $count),
            ]);
        } catch (\Exception $e) {
            $this->logger->error('ajax_bulk_action exception', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            wp_send_json_error(['message' => __('An error occurred', 'dp-email-newsletter')]);
        }
    }

    /**
     * AJAX: Export submissions to CSV
     */
    public function ajax_export_csv(): void
    {
        if (!check_ajax_referer('dpemail_contact_forms_nonce', 'nonce', false)) {
            $this->logger->error('CSV export nonce verification failed');
            wp_send_json_error($this->invalid_nonce_response());
        }

        if (!current_user_can('manage_dpemail_contacts')) {
            wp_send_json_error(['message' => __('Permission denied', 'dp-email-newsletter')]);
        }

        // Get all submissions (no pagination for export)
        $filters = [
            'status' => isset($_POST['filter_status']) ? sanitize_text_field(wp_unslash($_POST['filter_status'])) : '',
            'subject' => isset($_POST['filter_subject']) ? sanitize_text_field(wp_unslash($_POST['filter_subject'])) : '',
            'email_verified' => isset($_POST['filter_verified']) ? sanitize_text_field(wp_unslash($_POST['filter_verified'])) : '',
            'search' => isset($_POST['search']) ? sanitize_text_field(wp_unslash($_POST['search'])) : '',
            'date_from' => isset($_POST['date_from']) ? sanitize_text_field(wp_unslash($_POST['date_from'])) : '',
            'date_to' => isset($_POST['date_to']) ? sanitize_text_field(wp_unslash($_POST['date_to'])) : '',
        ];

        $submissions = $this->submissions_db->get_submissions($filters);

        if (empty($submissions)) {
            wp_send_json_error(['message' => __('No submissions to export', 'dp-email-newsletter')]);
        }

        // Generate CSV in memory (VIP-safe: no filesystem writes)
        $filename = 'contact-submissions-' . date('Y-m-d-H-i-s') . '.csv';
        $rows = [];
        $rows[] = [
            __('ID', 'dp-email-newsletter'),
            __('First Name', 'dp-email-newsletter'),
            __('Last Name', 'dp-email-newsletter'),
            __('Email', 'dp-email-newsletter'),
            __('Phone', 'dp-email-newsletter'),
            __('Company', 'dp-email-newsletter'),
            __('Subject', 'dp-email-newsletter'),
            __('Message', 'dp-email-newsletter'),
            __('Email Verified', 'dp-email-newsletter'),
            __('Verification Status', 'dp-email-newsletter'),
            __('Subscribed to Newsletter', 'dp-email-newsletter'),
            __('Status', 'dp-email-newsletter'),
            __('IP Address', 'dp-email-newsletter'),
            __('Source URL', 'dp-email-newsletter'),
            __('Submitted At', 'dp-email-newsletter'),
        ];

        // CSV Data
        foreach ($submissions as $submission) {
            $rows[] = [
                $submission->id,
                $submission->first_name,
                $submission->last_name,
                $submission->email,
                $submission->phone,
                $submission->company,
                $submission->subject,
                $submission->message,
                $submission->email_verified ? __('Yes', 'dp-email-newsletter') : __('No', 'dp-email-newsletter'),
                $submission->email_verification_status,
                $submission->subscribed_to_newsletter ? __('Yes', 'dp-email-newsletter') : __('No', 'dp-email-newsletter'),
                $submission->status,
                $submission->ip_address,
                $submission->source_url,
                $submission->created_at,
            ];
        }

        $csv_content = '';
        foreach ($rows as $row) {
            $csv_content .= $this->to_csv_line($row);
        }

        wp_send_json_success([
            'download_url' => 'data:text/csv;charset=utf-8;base64,' . base64_encode($csv_content),
            'filename' => $filename,
        ]);
    }

    /**
     * Save contact form settings if the nonce-verified form was submitted.
     */
    private function maybe_save_settings(): void
    {
        if (empty($_POST['dpemail_cf_settings_nonce'])) {
            return;
        }

        if (!check_admin_referer('dpemail_cf_settings_save', 'dpemail_cf_settings_nonce')) {
            wp_die(__('Security check failed.', 'dp-email-newsletter'));
        }

        if (!current_user_can('manage_dpemail_contacts')) {
            wp_die(__('Permission denied.', 'dp-email-newsletter'));
        }

        $allowed_types = ['text', 'email', 'tel', 'textarea', 'select', 'number', 'url', 'checkbox', 'hidden'];

        $weekly_day_raw = isset($_POST['weekly_summary_day']) ? (int) sanitize_text_field(wp_unslash($_POST['weekly_summary_day'])) : 1;
        $weekly_time_raw = isset($_POST['weekly_summary_time']) ? sanitize_text_field(wp_unslash($_POST['weekly_summary_time'])) : '05:00';
        $subject_options_raw = isset($_POST['subject_options']) ? sanitize_textarea_field(wp_unslash($_POST['subject_options'])) : '';
        $weekly_summary_email = isset($_POST['weekly_summary_email'])
            ? wp_unslash($_POST['weekly_summary_email'])
            : null;

        $sanitized = [
            'from_name'                => isset($_POST['from_name']) ? sanitize_text_field(wp_unslash($_POST['from_name'])) : '',
            'admin_notification_email' => isset($_POST['admin_notification_email']) ? sanitize_email(wp_unslash($_POST['admin_notification_email'])) : '',
            'auto_responder_enabled'   => !empty($_POST['auto_responder_enabled']),
            'auto_responder_message'   => isset($_POST['auto_responder_message']) ? wp_kses_post(wp_unslash($_POST['auto_responder_message'])) : '',
            'subject_options'          => array_map(
                'sanitize_text_field',
                array_filter(array_map('trim', explode("\n", $subject_options_raw)))
            ),
            'weekly_summary_enabled'   => !empty($_POST['weekly_summary_enabled']),
            'weekly_summary_email'     => \is_string($weekly_summary_email) ? \DpemailWP\Forms\WeeklySummary::normalize_recipients($weekly_summary_email) : '',
            'weekly_summary_day'       => \in_array($weekly_day_raw, range(1, 7), true) ? $weekly_day_raw : 1,
            'weekly_summary_time'      => preg_match('/^\d{2}:\d{2}$/', $weekly_time_raw) ? $weekly_time_raw : '05:00',
        ];

        update_option('dpemail_contact_form_settings', $sanitized);

        \DpemailWP\Forms\WeeklySummary::reschedule();

        add_settings_error(
            'dpemail_cf_settings',
            'saved',
            __('Settings saved.', 'dp-email-newsletter'),
            'updated'
        );
    }

    /**
     * Send the weekly summary immediately if the trigger button was clicked.
     */
    private function maybe_send_weekly_summary(): void
    {
        if (empty($_POST['dpemail_cf_send_summary_nonce'])) {
            return;
        }

        if (!check_admin_referer('dpemail_cf_send_summary', 'dpemail_cf_send_summary_nonce')) {
            wp_die(__('Security check failed.', 'dp-email-newsletter'));
        }

        if (!current_user_can('manage_dpemail_contacts')) {
            wp_die(__('Permission denied.', 'dp-email-newsletter'));
        }

        $summary = new \DpemailWP\Forms\WeeklySummary();
        $summary->send_summary();

        add_settings_error(
            'dpemail_cf_settings',
            'summary_sent',
            __('Weekly summary email has been sent.', 'dp-email-newsletter'),
            'updated',
        );
    }

    /**
     * Render the Settings tab.
     */
    private function render_settings_tab(): void
    {
        $settings          = get_option('dpemail_contact_form_settings', []);
        $from_name         = $settings['from_name'] ?? '';
        $notify_email      = $settings['admin_notification_email'] ?? '';
        $auto_enabled      = !empty($settings['auto_responder_enabled']);
        $auto_message      = $settings['auto_responder_message'] ?? 'Thanks for contacting us, we will be in contact with you shortly.';
        $subject_options   = $settings['subject_options'] ?? ['General Inquiry', 'Support', 'Sales', 'Partnership', 'Other'];
        $weekly_enabled    = !empty($settings['weekly_summary_enabled']);
        $weekly_email      = $settings['weekly_summary_email'] ?? '';
        $weekly_day        = (int) ($settings['weekly_summary_day'] ?? 1);
        $weekly_time       = $settings['weekly_summary_time'] ?? '05:00';
        $fallback_email    = get_option('admin_email');
        $fallback_name     = get_bloginfo('name');
        $day_options = [
            1 => __('Monday', 'dp-email-newsletter'),
            2 => __('Tuesday', 'dp-email-newsletter'),
            3 => __('Wednesday', 'dp-email-newsletter'),
            4 => __('Thursday', 'dp-email-newsletter'),
            5 => __('Friday', 'dp-email-newsletter'),
            6 => __('Saturday', 'dp-email-newsletter'),
            7 => __('Sunday', 'dp-email-newsletter'),
        ];

        settings_errors('dpemail_cf_settings');
        ?>
        <form method="post" action="">
            <?php wp_nonce_field('dpemail_cf_settings_save', 'dpemail_cf_settings_nonce'); ?>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">
                        <label for="from_name"><?php _e('From Name', 'dp-email-newsletter'); ?></label>
                    </th>
                    <td>
                        <input type="text" id="from_name" name="from_name"
                               class="regular-text"
                               value="<?php echo esc_attr($from_name); ?>"
                               placeholder="<?php echo esc_attr($fallback_name); ?>">
                        <p class="description">
                            <?php printf(
                                __('The sender name on notification emails. Leave blank to use the site title (%s).', 'dp-email-newsletter'),
                                '<strong>' . esc_html($fallback_name) . '</strong>'
                            ); ?>
                        </p>
                    </td>
                </tr>

                <tr>
                    <th scope="row">
                        <label for="admin_notification_email"><?php _e('Admin Notification Email', 'dp-email-newsletter'); ?></label>
                    </th>
                    <td>
                        <input type="email" id="admin_notification_email" name="admin_notification_email"
                               class="regular-text"
                               value="<?php echo esc_attr($notify_email); ?>"
                               placeholder="<?php echo esc_attr($fallback_email); ?>">
                        <p class="description">
                            <?php printf(
                                __('Where new submission notifications are sent. Leave blank to use the site admin email (%s).', 'dp-email-newsletter'),
                                '<strong>' . esc_html($fallback_email) . '</strong>'
                            ); ?>
                        </p>
                    </td>
                </tr>

                <tr>
                    <th scope="row"><?php _e('Auto-Responder', 'dp-email-newsletter'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="auto_responder_enabled" value="1" <?php checked($auto_enabled); ?>>
                            <?php _e('Send an automatic reply to the person who submitted the form', 'dp-email-newsletter'); ?>
                        </label>
                    </td>
                </tr>

                <tr>
                    <th scope="row">
                        <label for="auto_responder_message"><?php _e('Auto-Responder Message', 'dp-email-newsletter'); ?></label>
                    </th>
                    <td>
                        <textarea id="auto_responder_message" name="auto_responder_message"
                                  class="large-text" rows="4"><?php echo esc_textarea($auto_message); ?></textarea>
                        <p class="description"><?php _e('The body of the auto-reply email. Basic HTML is allowed.', 'dp-email-newsletter'); ?></p>
                    </td>
                </tr>

                <tr>
                    <th scope="row">
                        <label for="subject_options"><?php _e('Subject Dropdown Options', 'dp-email-newsletter'); ?></label>
                    </th>
                    <td>
                        <textarea id="subject_options" name="subject_options"
                                  class="large-text" rows="6"><?php echo esc_textarea(implode("\n", $subject_options)); ?></textarea>
                        <p class="description"><?php _e('One option per line. These populate the Subject field dropdown on the contact form.', 'dp-email-newsletter'); ?></p>
                    </td>
                </tr>
            </table>

            <h2 class="title"><?php _e('Weekly Summary Email', 'dp-email-newsletter'); ?></h2>
            <p><?php _e('Send a weekly digest of contact form submissions to a nominated address.', 'dp-email-newsletter'); ?></p>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php _e('Enable Weekly Summary', 'dp-email-newsletter'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="weekly_summary_enabled" value="1" <?php checked($weekly_enabled); ?>>
                            <?php _e('Send a weekly summary email of contact form submissions', 'dp-email-newsletter'); ?>
                        </label>
                    </td>
                </tr>

                <tr>
                    <th scope="row">
                        <label for="weekly_summary_email"><?php _e('Summary Recipient', 'dp-email-newsletter'); ?></label>
                    </th>
                    <td>
                        <input type="text" id="weekly_summary_email" name="weekly_summary_email"
                               class="regular-text"
                               value="<?php echo esc_attr($weekly_email); ?>"
                               placeholder="<?php echo esc_attr($fallback_email); ?>">
                        <p class="description">
                            <?php printf(
                                __('Who receives the weekly summary. Separate multiple addresses with commas. Leave blank to use the Admin Notification Email (%s).', 'dp-email-newsletter'),
                                '<strong>' . esc_html($notify_email ?: $fallback_email) . '</strong>'
                            ); ?>
                        </p>
                    </td>
                </tr>

                <tr>
                    <th scope="row">
                        <label for="weekly_summary_day"><?php _e('Send On', 'dp-email-newsletter'); ?></label>
                    </th>
                    <td>
                        <select id="weekly_summary_day" name="weekly_summary_day">
                            <?php foreach ($day_options as $value => $label): ?>
                                <option value="<?php echo esc_attr((string) $value); ?>" <?php selected($weekly_day, $value); ?>>
                                    <?php echo esc_html($label); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description"><?php _e('Day of the week to send the summary. Default: Monday.', 'dp-email-newsletter'); ?></p>
                    </td>
                </tr>

                <tr>
                    <th scope="row">
                        <label for="weekly_summary_time"><?php _e('Send At', 'dp-email-newsletter'); ?></label>
                    </th>
                    <td>
                        <input type="time" id="weekly_summary_time" name="weekly_summary_time"
                               value="<?php echo esc_attr($weekly_time); ?>">
                        <p class="description"><?php _e('Time to send the summary (site timezone). Default: 05:00.', 'dp-email-newsletter'); ?></p>
                    </td>
                </tr>
            </table>

            <?php submit_button(__('Save Settings', 'dp-email-newsletter')); ?>
        </form>

        <?php if ($weekly_enabled): ?>
        <form method="post" action="" style="margin-top:8px;">
            <?php wp_nonce_field('dpemail_cf_send_summary', 'dpemail_cf_send_summary_nonce'); ?>
            <?php submit_button(
                __('Send Weekly Summary Now', 'dp-email-newsletter'),
                'secondary',
                'send_weekly_summary',
                false,
            ); ?>
            <span style="margin-left:8px;color:#666;font-size:13px;">
                <?php _e('Sends the summary for the past 7 days immediately.', 'dp-email-newsletter'); ?>
            </span>
        </form>
        <?php endif; ?>
        <?php
    }
}
