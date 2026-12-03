<?php

declare(strict_types=1);

namespace DpemailWP;

class Plugin
{
    private \DpemailWP\Core\Loader $loader;
    private string $version = DPEMAIL_WP_VERSION;
    private array $admin_instances = [];

    /**
     * Write plugin debug logs only when WP_DEBUG is enabled.
     */
    private function debug_log(string $message): void
    {
        if (\defined('WP_DEBUG') && WP_DEBUG) {
            error_log($message);
        }
    }

    /**
     * Get all WordPress users as normalized ID/email rows.
     *
     * @return array<int, array{ID:int,user_email:string,email_key:string}>
     */
    private function get_all_wp_users_for_verification(): array
    {
        $rows = [];
        $users = get_users([
            'fields'      => ['ID', 'user_email'],
            'orderby'     => 'ID',
            'order'       => 'ASC',
            'number'      => -1,
            'count_total' => false,
        ]);

        foreach ($users as $user) {
            $user_id = 0;
            $raw_email = '';

            if (\is_object($user)) {
                $user_id = isset($user->ID) ? (int) $user->ID : 0;
                $raw_email = isset($user->user_email) ? (string) $user->user_email : '';
            } elseif (\is_array($user)) {
                $user_id = isset($user['ID']) ? (int) $user['ID'] : 0;
                $raw_email = isset($user['user_email']) ? (string) $user['user_email'] : '';
            }

            if ($user_id <= 0) {
                continue;
            }

            $email = sanitize_email($raw_email);
            if ($email === '') {
                continue;
            }

            $rows[] = [
                'ID'         => $user_id,
                'user_email' => $email,
                'email_key'  => strtolower($email),
            ];
        }

        return $rows;
    }

    /**
     * Build a status map keyed by lowercase email.
     *
     * @param array<int, string> $emails
     * @return array<string, string>
     */
    private function get_verification_status_map_for_emails(array $emails): array
    {
        global $wpdb;

        $normalized = [];
        foreach ($emails as $email) {
            $clean = sanitize_email($email);
            if ($clean !== '') {
                $normalized[] = $clean;
            }
        }

        $normalized = array_values(array_unique($normalized));
        if (empty($normalized)) {
            return [];
        }

        $verifications_table = \DpemailWP\Database\TableResolver::get('email_verifications');
        $status_map = [];

        foreach (array_chunk($normalized, 250) as $email_chunk) {
            $placeholders = implode(', ', array_fill(0, \count($email_chunk), '%s'));
            $query = $wpdb->prepare(
                "SELECT email, verification_status FROM $verifications_table WHERE email IN ($placeholders)",
                $email_chunk,
            );

            if (!$query) {
                continue;
            }

            $rows = $wpdb->get_results($query);
            if (empty($rows)) {
                continue;
            }

            foreach ($rows as $row) {
                if (!isset($row->email)) {
                    continue;
                }

                $key = strtolower(sanitize_email((string) $row->email));
                if ($key === '') {
                    continue;
                }

                $status_map[$key] = isset($row->verification_status) ? sanitize_key((string) $row->verification_status) : '';
            }
        }

        return $status_map;
    }

    /**
     * Build user verification counts and IDs by status.
     *
     * @return array{
     *   verified:int,
     *   unverified:int,
     *   invalid:int,
     *   ids:array{verified:array<int,int>,unverified:array<int,int>,invalid:array<int,int>}
     * }
     */
    private function get_user_verification_summary(): array
    {
        $users = $this->get_all_wp_users_for_verification();
        $emails = array_column($users, 'user_email');
        $status_map = $this->get_verification_status_map_for_emails($emails);

        $summary = [
            'verified'   => 0,
            'unverified' => 0,
            'invalid'    => 0,
            'ids'        => [
                'verified'   => [],
                'unverified' => [],
                'invalid'    => [],
            ],
        ];

        foreach ($users as $user) {
            $status = $status_map[$user['email_key']] ?? null;

            if ($status === null || $status === '') {
                $summary['unverified']++;
                $summary['ids']['unverified'][] = $user['ID'];
                continue;
            }

            if ($status === 'deliverable') {
                $summary['verified']++;
                $summary['ids']['verified'][] = $user['ID'];
                continue;
            }

            if (\in_array($status, ['undeliverable', 'risky'], true)) {
                $summary['invalid']++;
                $summary['ids']['invalid'][] = $user['ID'];
            }
        }

        return $summary;
    }

    /**
     * Get a batch of unverified WP users for verification processing.
     *
     * @return array<int, object{ID:int,user_email:string}>
     */
    private function get_unverified_users_batch(int $limit): array
    {
        $limit = max(1, $limit);
        $summary = $this->get_user_verification_summary();

        if (empty($summary['ids']['unverified'])) {
            return [];
        }

        $batch_ids = \array_slice($summary['ids']['unverified'], 0, $limit);
        if (empty($batch_ids)) {
            return [];
        }

        $users = get_users([
            'include'     => $batch_ids,
            'fields'      => ['ID', 'user_email'],
            'orderby'     => 'include',
            'number'      => \count($batch_ids),
            'count_total' => false,
        ]);

        $batch = [];
        foreach ($users as $user) {
            if (!\is_object($user) || !isset($user->ID, $user->user_email)) {
                continue;
            }

            $email = sanitize_email((string) $user->user_email);
            if ($email === '') {
                continue;
            }

            $batch[] = (object) [
                'ID'         => (int) $user->ID,
                'user_email' => $email,
            ];
        }

        return $batch;
    }

    public function __construct()
    {
        $this->loader = new Core\Loader();
        $this->define_ajax_hooks();
        // AJAX handlers must be registered first
        $this->define_admin_hooks();
        $this->define_mail_hooks();
        $this->define_public_hooks();
    }

    public function run(): void
    {
        $this->loader->run();
    }

    private function define_admin_hooks(): void
    {
        // Register admin menu, settings - always needed
        $settings = new Admin\Settings();
        $this->loader->add_action('admin_menu', $settings, 'add_admin_menu');
        $this->loader->add_action('admin_init', $settings, 'register_settings');

        // Store settings instance for menu registration
        $this->admin_instances['settings'] = $settings;

        // Warn an administrator if a bundled library is missing from vendor/
        add_action('admin_notices', [Utils\Dependencies::class, 'render_missing_notice']);

        // Dashboard widget - only load on dashboard
        $this->loader->add_action('wp_dashboard_setup', $this, 'maybe_load_dashboard_widget');

        // Email verification on the WordPress Users page
        $this->loader->add_action('restrict_manage_users', $this, 'render_users_verify_button');
        $this->loader->add_action('admin_footer-users.php', $this, 'render_users_verify_script');
        $this->loader->add_filter('manage_users_columns', $this, 'add_email_verified_column');
        $this->loader->add_filter('manage_users_custom_column', $this, 'render_email_verified_column', 10, 3);

        // Email verification views (subsubsub links) and filtering
        $this->loader->add_filter('views_users', $this, 'add_verification_views');
        $this->loader->add_action('pre_get_users', $this, 'filter_users_by_verification');

        // Email verification on user profile pages
        $this->loader->add_action('show_user_profile', $this, 'render_profile_verify_section');
        $this->loader->add_action('edit_user_profile', $this, 'render_profile_verify_section');

        // Bulk actions for email verification on Users page
        $this->loader->add_filter('bulk_actions-users', $this, 'add_verification_bulk_actions');
        $this->loader->add_filter('handle_bulk_actions-users', $this, 'handle_verification_bulk_actions', 10, 3);
        $this->loader->add_action('admin_notices', $this, 'show_verification_bulk_notices');

        // AJAX handlers for verifying WP user emails (background queue)
        add_action('wp_ajax_dpemail_verify_wp_user_emails', $this->handle_verify_wp_user_emails(...));
        add_action('wp_ajax_dpemail_verify_wp_users_status', $this->handle_verify_wp_users_status(...));
        add_action('wp_ajax_dpemail_verify_single_user_email', $this->handle_verify_single_user_email(...));
        add_action('wp_ajax_dpemail_manual_verify_override', $this->handle_manual_verify_override(...));

        // Background cron hook for processing bulk verification
        add_action('dpemail_bg_verify_wp_users', $this->process_bg_verify_batch(...));

        // Conditional loading for heavy admin components
        $this->loader->add_action('admin_menu', $this, 'setup_admin_menus');
        $this->loader->add_action('admin_enqueue_scripts', $this, 'conditional_admin_assets');

        // Newsletter editor UX enhancements (canvas width constraint + scaffolding
        // for preheader counter, send-test panel, and plain-text preview modal).
        if (is_admin()) {
            (new \DpemailWP\Admin\NewsletterEditorEnhancements())->register_hooks();
        }
    }

    /**
     * Define hooks that need to work during AJAX requests
     */
    private function define_ajax_hooks(): void
    {
        // AJAX handlers must be registered regardless of admin status
        // because AJAX requests can come from anywhere
        $subscribers = new Admin\Subscribers();
        // Note: Menu added in setup_admin_menus() to avoid duplicate

        // Ensure Email Logs AJAX endpoints are registered for admin-ajax.php
        $email_logs = new Admin\EmailLogs();
        // The handler itself hooks `wp_ajax_dpemail_get_log_details` in its constructor,
        // but we instantiate it here to guarantee registration on AJAX requests.
        // Note: Menu will be added to WordPress Tools menu

        // Ensure Analytics AJAX endpoints are registered for admin-ajax.php
        $analytics = new Analytics\Dashboard();

        // Campaign report mailer — hooks into dpemail_newsletter_completed
        new Analytics\CampaignReportMailer();

        // Historical Data Import with AJAX endpoints
        $import = new Admin\HistoricalDataImport();
        // Note: Menu will be added to WordPress Tools menu

        // Contact Forms with AJAX endpoints
        $contact_forms = new Admin\ContactForms();
        // Note: Menu will be added in setup_admin_menus()

        // Database fix tool and scanner repair — AJAX endpoints registered here,
        // menus added in setup_admin_menus() via the stored instances
        $database_fix   = new Admin\DatabaseFix();
        $scanner_repair = new Admin\ScannerRepair();

        // Store instance for reuse in admin area
        $this->admin_instances['subscribers']    = $subscribers;
        $this->admin_instances['email_logs']     = $email_logs;
        $this->admin_instances['analytics']      = $analytics;
        $this->admin_instances['import']         = $import;
        $this->admin_instances['contact_forms']  = $contact_forms;
        $this->admin_instances['database_fix']   = $database_fix;
        $this->admin_instances['scanner_repair'] = $scanner_repair;
    }

    /**
     * Only load dashboard widget when actually on dashboard
     */
    public function maybe_load_dashboard_widget(): void
    {
        // Dashboard widget setup - this is the right place to load it
        $dashboard = new Admin\Dashboard();
        $dashboard->add_dashboard_widget();
    }

    /**
     * Setup admin menus conditionally
     */
    public function setup_admin_menus(): void
    {
        // Subscribers management - reuse instance created in define_ajax_hooks
        if (isset($this->admin_instances['subscribers'])) {
            $this->admin_instances['subscribers']->add_subscribers_menu();
        }

        // Analytics dashboard - store instance for reuse
        if (!isset($this->admin_instances['analytics'])) {
            $this->admin_instances['analytics'] = new Analytics\Dashboard();
        }
        $this->admin_instances['analytics']->add_analytics_menu();

        // Database fix tool and scanner repair
        if (isset($this->admin_instances['database_fix'])) {
            $this->admin_instances['database_fix']->add_admin_menu();
        }
        if (isset($this->admin_instances['scanner_repair'])) {
            $this->admin_instances['scanner_repair']->add_admin_menu();
        }

        // Signup forms management - store instance for reuse
        if (!isset($this->admin_instances['signup_forms'])) {
            $this->admin_instances['signup_forms'] = new Admin\SignupForms();
        }
        $this->admin_instances['signup_forms']->add_admin_menu();

        // Contact forms management - reuse instance created in define_ajax_hooks
        if (isset($this->admin_instances['contact_forms'])) {
            $this->admin_instances['contact_forms']->add_admin_menu();
        }

        // Historical Data Import - add to WordPress Tools menu
        if (isset($this->admin_instances['import'])) {
            $this->admin_instances['import']->add_import_menu();
        }

        // Settings menu - registered here to appear after other menus
        if (isset($this->admin_instances['settings'])) {
            $this->admin_instances['settings']->add_settings_menu();
        }

        // Tools menu - registered here to appear after Settings
        if (isset($this->admin_instances['settings'])) {
            $this->admin_instances['settings']->add_tools_menu();
        }

        // Email Logs - add to WordPress Tools menu
        if (isset($this->admin_instances['email_logs'])) {
            $this->admin_instances['email_logs']->add_logs_menu();
        }
    }

    /**
     * Conditionally load admin assets only on relevant pages
     */
    public function conditional_admin_assets($hook): void
    {
        // Subscribers assets - reuse instance
        if ((str_contains((string) $hook, 'dpemail-subscribers') || str_contains((string) $hook, 'dpemail-tags-segments')) && isset($this->admin_instances['subscribers'])) {
            $this->admin_instances['subscribers']->enqueue_subscribers_assets($hook);
        }

        // Analytics assets - reuse instance
        if ((str_contains((string) $hook, 'dpemail-analytics') ||
            str_contains((string) $hook, 'dpemail-campaign-reports') || str_contains((string) $hook, 'dpemail-subscriber-analytics')) && isset($this->admin_instances['analytics'])) {
            $this->admin_instances['analytics']->enqueue_analytics_assets($hook);
        }

        // Signup forms assets - reuse instance
        if (str_contains((string) $hook, 'dpemail-wp-form-analytics')   && isset($this->admin_instances['signup_forms'])) {
            $this->admin_instances['signup_forms']->enqueue_admin_assets($hook);
        }

        // Import assets - reuse instance (in WordPress Tools menu)
        if (str_contains((string) $hook, 'dpemail-import-data')   && isset($this->admin_instances['import'])) {
            $this->admin_instances['import']->enqueue_import_assets($hook);
        }
    }

    private function define_mail_hooks(): void
    {
        // Hook into WordPress mail system
        $transport = new Mail\Transport();
        $this->loader->add_filter('pre_wp_mail', $transport, 'short_circuit_wp_mail', 10, 2);
        // Priority 999: runs after all other plugins have had a chance to add
        // attachments via phpmailer_init (e.g. Entry Export for Gravity Forms).
        $this->loader->add_action('phpmailer_init', $transport, 'handle_phpmailer_init', 999, 1);
        $this->loader->add_action('phpmailer_init', $transport, 'configure_phpmailer');
    }

    private function define_public_hooks(): void
    {
        // Load plugin text domain for translations
        $this->loader->add_action('init', $this, 'load_plugin_textdomain');

        // Initialize email health check system (runs via cron)
        new Admin\HealthCheck();

        // Initialize subscriber manager (required for WooCommerce hooks).
        // Use the shared instance so sibling plugins calling Manager::instance()
        // reuse this boot instance instead of re-registering its hooks.
        Subscriber\Manager::instance();

        // Initialize WooCommerce integration only when needed
        if (class_exists('WooCommerce') && $this->should_load_woocommerce_integration()) {
            $wc_integration = new WooCommerce\Integration();
        }

        // Initialize newsletter post type
        new Newsletter\PostType();

        // Initialize newsletter send queue (required for cron job registration)
        new Newsletter\SendQueue();

        // Initialize newsletter blocks
        new Newsletter\Blocks();

        // Initialize webhook handler
        new Api\WebhookHandler();

        // REST endpoint for contact form field-name suggestions
        new Api\ContactFormFields();

        // Initialize signup forms
        new Forms\SignupForm();

        // Initialize contact form
        new Forms\ContactForm();

        // Initialize lead magnet form handler + block
        new Forms\LeadMagnetForm();
        new Blocks\LeadMagnetForm();

        // Weekly submission summary (Action Scheduler-based)
        new Forms\WeeklySummary();

        // Initialize email verification for WordPress/WooCommerce registrations
        new Subscriber\EmailVerification();

        // Initialize block categories
        new Blocks\Categories();

        // Initialize contact form block
        new Blocks\ContactForm();
    }

    public function load_plugin_textdomain(): void
    {
        load_plugin_textdomain(
            'dp-email-newsletter',
            false,
            \dirname(DPEMAIL_WP_BASENAME) . '/languages',
        );
    }

    /**
     * Check if WooCommerce integration should be loaded
     */
    private function should_load_woocommerce_integration()
    {
        // Only load WooCommerce integration if explicitly enabled or on relevant pages
        if (get_option('dpemail_wc_integration_enabled', get_option('emailit_wc_integration_enabled')) === 'no') {
            return false;
        }

        // Load on WooCommerce admin pages, shop pages, or if WC hooks are needed
        if (is_admin() && \function_exists('get_current_screen')) {
            $screen = get_current_screen();
            if ($screen && (str_contains($screen->id, 'woocommerce') ||
                           str_contains($screen->base, 'wc-'))) {
                return true;
            }
        }

        // Load on frontend shop pages (check if functions exist first)
        if (\function_exists('is_shop') && \function_exists('is_product') &&
            \function_exists('is_cart') && \function_exists('is_checkout') && \function_exists('is_account_page') && (is_shop() || is_product() || is_cart() || is_checkout() || is_account_page())) {
            return true;
        }

        // Default to enabled for backward compatibility
        return get_option('dpemail_wc_integration_enabled', get_option('emailit_wc_integration_enabled', 'yes')) === 'yes';
    }

    /**
     * Render the Verify All button on the WordPress Users page
     */
    public function render_users_verify_button(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $summary = $this->get_user_verification_summary();
        $unverified_count = (int) $summary['unverified'];

        $bg_state = get_option('dpemail_bg_verify_state', []);
        $is_running = !empty($bg_state['running']);

        $nonce = wp_create_nonce('dpemail_verify_wp_users');
        ?>
        <button id="dpemail-users-verify-all" class="button" style="margin-left: 6px;" data-nonce="<?php echo esc_attr($nonce); ?>">
            <span class="dashicons dashicons-yes-alt" style="font-size: 16px; vertical-align: text-bottom; margin-right: 2px;"></span>
            <?php if ($is_running): ?>
                <?php _e('Stop Verification', 'dp-email-newsletter'); ?>
            <?php else: ?>
                <?php printf(__('Verify User Emails (%s unverified)', 'dp-email-newsletter'), dpemail_num($unverified_count)); ?>
            <?php endif; ?>
        </button>
        <span id="dpemail-users-verify-progress" style="<?php echo $is_running ? '' : 'display: none;'; ?> margin-left: 8px; line-height: 30px;">
            <?php if ($is_running) {
                _e('Background verification running...', 'dp-email-newsletter');
            } ?>
        </span>
        <?php
    }

    /**
     * Render the JS for the verify button on the Users page
     */
    public function render_users_verify_script(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        // Read state here so JS gets the correct initial values
        $bg_state = get_option('dpemail_bg_verify_state', []);
        $is_running = !empty($bg_state['running']);

        ?>
        <script>
        (function() {
            var btn = document.getElementById('dpemail-users-verify-all');
            if (!btn) return;
            var progress = document.getElementById('dpemail-users-verify-progress');
            var nonce = btn.getAttribute('data-nonce');
            var pollTimer = null;
            var isRunning = <?php echo $is_running ? 'true' : 'false'; ?>;

            function updateButton(running) {
                isRunning = running;
                if (running) {
                    btn.innerHTML = '<span class="dashicons dashicons-controls-pause" style="font-size:16px;vertical-align:text-bottom;margin-right:2px;"></span> <?php echo esc_js(__('Stop Verification', 'dp-email-newsletter')); ?>';
                } else {
                    btn.innerHTML = '<span class="dashicons dashicons-yes-alt" style="font-size:16px;vertical-align:text-bottom;margin-right:2px;"></span> Verify User Emails';
                }
            }

            function pollStatus() {
                var fd = new FormData();
                fd.append('action', 'dpemail_verify_wp_users_status');
                fd.append('nonce', nonce);
                fetch(ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function(r) { return r.json(); })
                    .then(function(response) {
                        if (!response.success) return;
                        var d = response.data;
                        if (d.running) {
                            var msg = 'Verified: ' + d.verified + ' | Failed: ' + d.failed;
                            if (d.undeliverable > 0) msg += ' | Undeliverable: ' + d.undeliverable;
                            msg += ' | Remaining: ~' + d.remaining;
                            if (d.stale) msg += ' (resuming...)';
                            progress.textContent = msg;
                            progress.style.display = 'inline';
                            updateButton(true);
                            pollTimer = setTimeout(pollStatus, 4000);
                        } else {
                            updateButton(false);
                            if (d.verified > 0 || d.failed > 0) {
                                var summary = 'Done! ' + d.verified + ' verified';
                                if (d.failed > 0) summary += ', ' + d.failed + ' failed';
                                if (d.undeliverable > 0) summary += ', ' + d.undeliverable + ' undeliverable';
                                progress.textContent = summary;
                                setTimeout(function() { location.reload(); }, 3000);
                            } else {
                                progress.textContent = 'All user emails already verified!';
                            }
                        }
                    })
                    .catch(function() {
                        pollTimer = setTimeout(pollStatus, 8000);
                    });
            }

            if (isRunning) pollStatus();

            btn.addEventListener('click', function(e) {
                e.preventDefault();
                var fd = new FormData();
                fd.append('action', 'dpemail_verify_wp_user_emails');
                fd.append('nonce', nonce);

                if (isRunning) {
                    fd.append('command', 'stop');
                    btn.disabled = true;
                    fetch(ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' })
                        .then(function(r) { return r.json(); })
                        .then(function() {
                            if (pollTimer) clearTimeout(pollTimer);
                            updateButton(false);
                            btn.disabled = false;
                            progress.textContent = 'Stopped.';
                        });
                    return;
                }

                if (!confirm('<?php echo esc_js(__('This will verify all unverified WordPress user emails via Zeruh in the background. You can navigate away and it will continue processing. Continue?', 'dp-email-newsletter')); ?>')) {
                    return;
                }

                fd.append('command', 'start');
                progress.style.display = 'inline';
                progress.textContent = 'Starting background verification...';
                btn.disabled = true;

                fetch(ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function(r) { return r.json(); })
                    .then(function(response) {
                        btn.disabled = false;
                        if (response.success) {
                            updateButton(true);
                            pollStatus();
                        } else {
                            progress.textContent = 'Error: ' + (response.data || 'Failed to start');
                        }
                    });
            });

            // Single user verify buttons (profile page inline)
            document.querySelectorAll('.dpemail-verify-single-user').forEach(function(singleBtn) {
                singleBtn.addEventListener('click', function(e) {
                    e.preventDefault();
                    var userId = this.getAttribute('data-user-id');
                    var sNonce = this.getAttribute('data-nonce');
                    var statusSpan = document.getElementById('dpemail-verify-status-' + userId);
                    this.disabled = true;
                    this.textContent = '<?php echo esc_js(__('Verifying...', 'dp-email-newsletter')); ?>';

                    var fd = new FormData();
                    fd.append('action', 'dpemail_verify_single_user_email');
                    fd.append('nonce', sNonce);
                    fd.append('user_id', userId);

                    fetch(ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' })
                        .then(function(r) { return r.json(); })
                        .then(function(response) {
                            if (response.success) {
                                if (statusSpan) statusSpan.innerHTML = response.data.status_html;
                                singleBtn.textContent = '<?php echo esc_js(__('Verified', 'dp-email-newsletter')); ?>';
                            } else {
                                singleBtn.textContent = response.data || '<?php echo esc_js(__('Failed', 'dp-email-newsletter')); ?>';
                                singleBtn.disabled = false;
                            }
                        })
                        .catch(function() {
                            singleBtn.textContent = '<?php echo esc_js(__('Error', 'dp-email-newsletter')); ?>';
                            singleBtn.disabled = false;
                        });
                });
            });
        })();
        </script>
        <?php
    }

    /**
     * AJAX handler: start or stop background verification
     */
    public function handle_verify_wp_user_emails(): void
    {
        check_ajax_referer('dpemail_verify_wp_users', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
            return;
        }

        $command = sanitize_text_field($_POST['command'] ?? 'start');

        if ($command === 'stop') {
            $this->debug_log('[DPEMAIL_VERIFY] Stop command received');
            $state = get_option('dpemail_bg_verify_state', []);
            $state['running'] = false;
            $state['heartbeat'] = current_time('mysql');
            update_option('dpemail_bg_verify_state', $state, false);
            wp_clear_scheduled_hook('dpemail_bg_verify_wp_users');
            $this->debug_log('[DPEMAIL_VERIFY] Stopped. State: ' . wp_json_encode($state));
            wp_send_json_success(['stopped' => true]);
            return;
        }

        // Start background verification
        $summary = $this->get_user_verification_summary();
        $total_unverified = (int) $summary['unverified'];

        $this->debug_log('[DPEMAIL_VERIFY] Start command received. Unverified: ' . $total_unverified);

        if ($total_unverified === 0) {
            $this->debug_log('[DPEMAIL_VERIFY] No unverified users found, nothing to do');
            wp_send_json_success(['message' => 'All user emails already verified.']);
            return;
        }

        $state = [
            'running'        => true,
            'started_at'     => current_time('mysql'),
            'verified'       => 0,
            'failed'         => 0,
            'undeliverable'  => 0,
            'total_at_start' => $total_unverified,
            'heartbeat'      => current_time('mysql'),
        ];
        update_option('dpemail_bg_verify_state', $state, false);

        // Clear any stale scheduled events (cleanup only — processing is now AJAX-driven)
        wp_clear_scheduled_hook('dpemail_bg_verify_wp_users');

        $this->debug_log('[DPEMAIL_VERIFY] Started. Processing will happen via AJAX status polls (no WP-Cron dependency).');

        wp_send_json_success(['started' => true, 'total' => $total_unverified]);
    }

    /**
     * Verify a single user's email via Zeruh API and store the result.
     *
     * @param object $user  WP user object with ->ID and ->user_email
     * @param array  $state Current bg verify state (passed by reference, updated in place)
     * @return string 'verified'|'failed'|'error'
     */
    private function verify_single_user_email_via_zeruh($user, array &$state): string
    {
        global $wpdb;
        $verifications_table = \DpemailWP\Database\TableResolver::get('email_verifications');
        $zeruh_client = new \DpemailWP\Api\ZeruhClient();

        try {
            $result = $zeruh_client->verify_email($user->user_email);
        } catch (\Exception $e) {
            $this->debug_log('[DPEMAIL_VERIFY] EXCEPTION during verification: ' . $e->getMessage());
            $state['failed'] = ($state['failed'] ?? 0) + 1;
            $state['heartbeat'] = current_time('mysql');
            update_option('dpemail_bg_verify_state', $state, false);
            return 'failed';
        }

        if (is_wp_error($result)) {
            $this->debug_log('[DPEMAIL_VERIFY] WP_ERROR during verification: ' . $result->get_error_message());
            $state['failed'] = ($state['failed'] ?? 0) + 1;
            $state['heartbeat'] = current_time('mysql');
            update_option('dpemail_bg_verify_state', $state, false);
            return 'failed';
        }

        $parsed = $zeruh_client->parse_verification_result($result);

        $verification_data = [
            'email'                => $user->user_email,
            'verification_status'  => $parsed['verification_status'],
            'is_valid'             => $parsed['is_valid'],
            'is_disposable'        => $parsed['is_disposable'],
            'is_role_account'      => $parsed['is_role_account'],
            'smtp_valid'           => $parsed['smtp_valid'],
            'risk_score'           => $parsed['risk_score'],
            'provider_response'    => $parsed['provider_response'],
            'last_verified_at'     => current_time('mysql'),
            'next_verification_at' => date('Y-m-d H:i:s', strtotime('+30 days')),
            'verification_count'   => 1,
        ];

        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $verifications_table WHERE email = %s",
            $user->user_email,
        ));

        if ($existing) {
            $db_result = $wpdb->update($verifications_table, $verification_data, ['email' => $user->user_email]);
        } else {
            $db_result = $wpdb->insert($verifications_table, $verification_data);
        }

        if ($db_result === false) {
            $this->debug_log('[DPEMAIL_VERIFY] DB ERROR: ' . $wpdb->last_error);
        }

        $state['verified'] = ($state['verified'] ?? 0) + 1;
        if ($parsed['verification_status'] === 'undeliverable') {
            $state['undeliverable'] = ($state['undeliverable'] ?? 0) + 1;
        }
        $state['heartbeat'] = current_time('mysql');
        update_option('dpemail_bg_verify_state', $state, false);

        return 'verified';
    }

    /**
     * AJAX handler: return current background verification status.
     * Also processes 2-3 users inline on each poll to bypass WP-Cron/spawn_cron()
     * which fails silently on some nginx configurations.
     */
    public function handle_verify_wp_users_status(): void
    {
        check_ajax_referer('dpemail_verify_wp_users', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
            return;
        }

        $state = get_option('dpemail_bg_verify_state', []);
        $running = !empty($state['running']);

        $summary = $this->get_user_verification_summary();
        $remaining = (int) $summary['unverified'];

        // Process users inline during each status poll (bypasses WP-Cron entirely)
        $processed_this_poll = 0;
        if ($running && $remaining > 0) {
            $batch_size = 3; // Process 3 users per poll (~1s each = ~3s per poll cycle)
            $users_to_verify = $this->get_unverified_users_batch($batch_size);

            foreach ($users_to_verify as $user) {
                // Re-check running flag so stop is responsive
                $current = get_option('dpemail_bg_verify_state', []);
                if (empty($current['running'])) {
                    $state = $current;
                    $running = false;
                    break;
                }

                $this->verify_single_user_email_via_zeruh($user, $state);
                $processed_this_poll++;
                usleep(35000); // Respect API rate limits
            }

            // Recount remaining after processing
            $summary = $this->get_user_verification_summary();
            $remaining = (int) $summary['unverified'];

            // Auto-complete: if no more users remain, mark as done
            if ($remaining === 0) {
                $state['running'] = false;
                $state['heartbeat'] = current_time('mysql');
                update_option('dpemail_bg_verify_state', $state, false);
                $running = false;
                $this->debug_log('[DPEMAIL_VERIFY] === ALL COMPLETE (via AJAX) === Total verified: ' . ($state['verified'] ?? 0));
            }
        }

        $debug = get_option('dpemail_verify_debug', []);

        wp_send_json_success([
            'running'            => $running,
            'stale'              => false,
            'verified'           => $state['verified'] ?? 0,
            'failed'             => $state['failed'] ?? 0,
            'undeliverable'      => $state['undeliverable'] ?? 0,
            'remaining'          => $remaining,
            'started_at'         => $state['started_at'] ?? '',
            'heartbeat'          => $state['heartbeat'] ?? '',
            'processed_this_poll' => $processed_this_poll,
            'debug'              => $debug,
        ]);
    }

    /**
     * Background cron callback: process user email verifications.
     * Runs multiple batches within a single cron execution (up to 90s)
     * to avoid relying on spawn_cron() re-triggering for every batch.
     */
    public function process_bg_verify_batch(): void
    {
        $this->debug_log('[DPEMAIL_VERIFY] === CRON BATCH STARTED ===');

        // Track run number for correlating logs across cron chain
        $run_number = (int) get_option('dpemail_verify_run_number', 0) + 1;
        update_option('dpemail_verify_run_number', $run_number, false);

        $this->debug_log('[DPEMAIL_VERIFY] Run #' . $run_number . ' | PHP memory_limit=' . \ini_get('memory_limit') . ' | max_execution_time=' . \ini_get('max_execution_time'));

        // Register shutdown function to capture fatal errors, timeouts, and OOM kills
        $shutdown_run = $run_number;
        register_shutdown_function(function () use ($shutdown_run): void {
            $error = error_get_last();
            if ($error && \in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE, E_USER_ERROR], true)) {
                $this->debug_log('[DPEMAIL_VERIFY] !!! FATAL SHUTDOWN in run #' . $shutdown_run . ': ' . $error['message'] . ' in ' . $error['file'] . ':' . $error['line']);
            }
            $this->debug_log('[DPEMAIL_VERIFY] SHUTDOWN run #' . $shutdown_run . ': memory_peak=' . round(memory_get_peak_usage(true) / 1048576, 1) . 'MB, memory_current=' . round(memory_get_usage(true) / 1048576, 1) . 'MB');

            // Persist last-known state for post-mortem analysis
            $debug = get_option('dpemail_verify_debug', []);
            $debug['shutdown_at'] = current_time('mysql');
            $debug['shutdown_run'] = $shutdown_run;
            $debug['shutdown_memory_peak'] = round(memory_get_peak_usage(true) / 1048576, 1) . 'MB';
            $debug['shutdown_error'] = $error ? ($error['message'] . ' in ' . $error['file'] . ':' . $error['line']) : 'clean';
            update_option('dpemail_verify_debug', $debug, false);
        });

        $state = get_option('dpemail_bg_verify_state', []);
        if (empty($state['running'])) {
            $this->debug_log('[DPEMAIL_VERIFY] State running=false, exiting early. State: ' . wp_json_encode($state));
            return;
        }

        $this->debug_log('[DPEMAIL_VERIFY] State on entry: verified=' . ($state['verified'] ?? 0) . ' failed=' . ($state['failed'] ?? 0) . ' heartbeat=' . ($state['heartbeat'] ?? 'none'));

        // Extend PHP timeout — we'll run for up to 90 seconds
        if (\function_exists('set_time_limit')) {
            @set_time_limit(120);
        }

        $batch_size = 25;
        $max_runtime = 90;
        $start_time = time();
        $users_processed_this_run = 0;

        global $wpdb;
        $verifications_table = \DpemailWP\Database\TableResolver::get('email_verifications');

        $this->debug_log('[DPEMAIL_VERIFY] Verifications table: ' . $verifications_table);

        $zeruh_client = new \DpemailWP\Api\ZeruhClient();

        // Process multiple batches in a loop until time runs out
        $batch_num = 0;
        while ((time() - $start_time) < $max_runtime) {
            $batch_num++;
            // Update heartbeat at the start of each batch
            $state['heartbeat'] = current_time('mysql');
            update_option('dpemail_bg_verify_state', $state, false);

            $users_to_verify = $this->get_unverified_users_batch($batch_size);

            $batch_count = \count($users_to_verify);
            $this->debug_log('[DPEMAIL_VERIFY] Batch #' . $batch_num . ': fetched ' . $batch_count . ' unverified users');

            if (empty($users_to_verify)) {
                $state['running'] = false;
                $state['heartbeat'] = current_time('mysql');
                update_option('dpemail_bg_verify_state', $state, false);
                $this->debug_log('[DPEMAIL_VERIFY] All done! Total processed this run: ' . $users_processed_this_run);
                return;
            }

            foreach ($users_to_verify as $user) {
                // Re-check running flag so stop is responsive
                $current = get_option('dpemail_bg_verify_state', []);
                if (empty($current['running'])) {
                    $this->debug_log('[DPEMAIL_VERIFY] Stop detected mid-batch, exiting. Processed this run: ' . $users_processed_this_run);
                    return;
                }

                // Write-before-execute: persist what we're about to do so post-mortem analysis works
                update_option('dpemail_verify_debug', [
                    'last_action'     => 'about_to_call_zeruh',
                    'user_id'         => $user->ID,
                    'email'           => $user->user_email,
                    'batch_num'       => $batch_num,
                    'run_number'      => $run_number,
                    'processed_count' => $users_processed_this_run,
                    'memory_mb'       => round(memory_get_usage(true) / 1048576, 1),
                    'memory_peak_mb'  => round(memory_get_peak_usage(true) / 1048576, 1),
                    'elapsed_seconds' => time() - $start_time,
                    'timestamp'       => current_time('mysql'),
                ], false);

                try {
                    $result = $zeruh_client->verify_email($user->user_email);
                } catch (\Exception $e) {
                    $this->debug_log('[DPEMAIL_VERIFY] EXCEPTION during verification: ' . $e->getMessage());
                    $state['failed'] = ($state['failed'] ?? 0) + 1;
                    $state['heartbeat'] = current_time('mysql');
                    update_option('dpemail_bg_verify_state', $state, false);
                    usleep(35000);
                    continue;
                }

                if (is_wp_error($result)) {
                    $this->debug_log('[DPEMAIL_VERIFY] WP_ERROR: ' . $result->get_error_message() . ' (code: ' . $result->get_error_code() . ')');
                    $state['failed'] = ($state['failed'] ?? 0) + 1;
                    $state['heartbeat'] = current_time('mysql');
                    update_option('dpemail_bg_verify_state', $state, false);
                    usleep(35000);
                    continue;
                }

                $parsed = $zeruh_client->parse_verification_result($result);

                $verification_data = [
                    'email'                => $user->user_email,
                    'verification_status'  => $parsed['verification_status'],
                    'is_valid'             => $parsed['is_valid'],
                    'is_disposable'        => $parsed['is_disposable'],
                    'is_role_account'      => $parsed['is_role_account'],
                    'smtp_valid'           => $parsed['smtp_valid'],
                    'risk_score'           => $parsed['risk_score'],
                    'provider_response'    => $parsed['provider_response'],
                    'last_verified_at'     => current_time('mysql'),
                    'next_verification_at' => date('Y-m-d H:i:s', strtotime('+30 days')),
                    'verification_count'   => 1,
                ];

                $existing = $wpdb->get_var($wpdb->prepare(
                    "SELECT id FROM $verifications_table WHERE email = %s",
                    $user->user_email,
                ));

                if ($existing) {
                    $db_result = $wpdb->update($verifications_table, $verification_data, ['email' => $user->user_email]);
                } else {
                    $db_result = $wpdb->insert($verifications_table, $verification_data);
                }

                if ($db_result === false) {
                    $this->debug_log('[DPEMAIL_VERIFY] DB ERROR: ' . $wpdb->last_error);
                }

                $users_processed_this_run++;
                $state['verified'] = ($state['verified'] ?? 0) + 1;
                if ($parsed['verification_status'] === 'undeliverable') {
                    $state['undeliverable'] = ($state['undeliverable'] ?? 0) + 1;
                }
                $state['heartbeat'] = current_time('mysql');
                update_option('dpemail_bg_verify_state', $state, false);

                // Log every 10 users for progress + memory tracking
                if ($users_processed_this_run % 10 === 0) {
                    $this->debug_log(\sprintf(
                        '[DPEMAIL_VERIFY] Progress: %d this run, %d total verified, %d failed | MEM: %dMB used / %dMB peak / %s limit | elapsed: %ds',
                        $users_processed_this_run,
                        $state['verified'] ?? 0,
                        $state['failed'] ?? 0,
                        round(memory_get_usage(true) / 1048576),
                        round(memory_get_peak_usage(true) / 1048576),
                        \ini_get('memory_limit'),
                        time() - $start_time,
                    ));
                }

                usleep(35000); // Respect API rate limits

                // Check time limit after each user
                if ((time() - $start_time) >= $max_runtime) {
                    $this->debug_log('[DPEMAIL_VERIFY] Time limit reached (' . $max_runtime . 's), breaking out. Processed: ' . $users_processed_this_run);
                    break 2;
                }
            }

            // Brief pause between batches to let DB breathe
            sleep(1);
        }

        $this->debug_log('[DPEMAIL_VERIFY] Exited main loop. Processed this run: ' . $users_processed_this_run . ', elapsed: ' . (time() - $start_time) . 's');

        // Re-read state in case stop was issued during processing
        $state = get_option('dpemail_bg_verify_state', []);
        if (empty($state['running'])) {
            $this->debug_log('[DPEMAIL_VERIFY] Stop detected after loop, not rescheduling');
            return;
        }

        // Check if more remain — schedule continuation
        $summary = $this->get_user_verification_summary();
        $remaining = (int) $summary['unverified'];

        $this->debug_log('[DPEMAIL_VERIFY] Remaining users: ' . $remaining);

        if ($remaining > 0) {
            wp_clear_scheduled_hook('dpemail_bg_verify_wp_users');
            $clear_check = wp_next_scheduled('dpemail_bg_verify_wp_users');
            $this->debug_log('[DPEMAIL_VERIFY] After clear, next_scheduled=' . var_export($clear_check, true) . ' (should be false)');

            $schedule_time = time() + 10;
            $scheduled = wp_schedule_single_event($schedule_time, 'dpemail_bg_verify_wp_users');
            $next = wp_next_scheduled('dpemail_bg_verify_wp_users');
            $this->debug_log(\sprintf(
                '[DPEMAIL_VERIFY] RESCHEDULE: run #%d | result=%s | target_ts=%d | next_scheduled=%s | remaining=%d | memory_peak=%dMB',
                $run_number,
                var_export($scheduled, true),
                $schedule_time,
                $next ? date('Y-m-d H:i:s', $next) : 'NONE',
                $remaining,
                round(memory_get_peak_usage(true) / 1048576),
            ));

            if ($scheduled === false || !$next) {
                $this->debug_log('[DPEMAIL_VERIFY] !!! RESCHEDULE FAILED — cron chain will break here. WP cron array: ' . wp_json_encode(array_keys(_get_cron_array() ?? [])));
            }

            spawn_cron();
            $this->debug_log('[DPEMAIL_VERIFY] spawn_cron() called for run #' . $run_number);
        } else {
            $state['running'] = false;
            $state['heartbeat'] = current_time('mysql');
            update_option('dpemail_bg_verify_state', $state, false);
            $this->debug_log('[DPEMAIL_VERIFY] === ALL COMPLETE === Total verified: ' . ($state['verified'] ?? 0));
        }
    }

    /**
     * AJAX handler for verifying a single WordPress user email
     */
    public function handle_verify_single_user_email(): void
    {
        check_ajax_referer('dpemail_verify_wp_users', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
            return;
        }

        $user_id = \intval($_POST['user_id'] ?? 0);
        $user = get_userdata($user_id);

        if (!$user) {
            wp_send_json_error(__('User not found', 'dp-email-newsletter'));
            return;
        }

        global $wpdb;
        $verifications_table = \DpemailWP\Database\TableResolver::get('email_verifications');
        $zeruh_client = new \DpemailWP\Api\ZeruhClient();

        $result = $zeruh_client->verify_email($user->user_email);

        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
            return;
        }

        $parsed = $zeruh_client->parse_verification_result($result);

        $verification_data = [
            'email' => $user->user_email,
            'verification_status' => $parsed['verification_status'],
            'is_valid' => $parsed['is_valid'],
            'is_disposable' => $parsed['is_disposable'],
            'is_role_account' => $parsed['is_role_account'],
            'smtp_valid' => $parsed['smtp_valid'],
            'risk_score' => $parsed['risk_score'],
            'provider_response' => $parsed['provider_response'],
            'last_verified_at' => current_time('mysql'),
            'next_verification_at' => date('Y-m-d H:i:s', strtotime('+30 days')),
            'verification_count' => 1,
        ];

        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $verifications_table WHERE email = %s",
            $user->user_email,
        ));

        if ($existing) {
            $wpdb->update($verifications_table, $verification_data, ['email' => $user->user_email]);
        } else {
            $wpdb->insert($verifications_table, $verification_data);
        }

        wp_send_json_success([
            'status' => $parsed['verification_status'],
            'is_valid' => $parsed['is_valid'],
            'status_html' => $this->get_verification_badge($parsed['verification_status'], $parsed['is_valid']),
        ]);
    }

    /**
     * Add "Email Verified" column to the Users list table
     */
    public function add_email_verified_column(array $columns): array
    {
        $columns['dpemail_verified'] = __('Email Verified', 'dp-email-newsletter');
        return $columns;
    }

    /**
     * Render the "Email Verified" column content
     */
    public function render_email_verified_column($value, $column_name, $user_id)
    {
        if ($column_name !== 'dpemail_verified') {
            return $value;
        }

        global $wpdb;
        $verifications_table = \DpemailWP\Database\TableResolver::get('email_verifications');
        $user = get_userdata($user_id);

        if (!$user) {
            return '—';
        }

        $verification = $wpdb->get_row($wpdb->prepare(
            "SELECT verification_status, is_valid, last_verified_at FROM $verifications_table WHERE email = %s",
            $user->user_email,
        ));

        if (!$verification) {
            return '<span style="color: #999;">' . __('Not checked', 'dp-email-newsletter') . '</span>';
        }

        return $this->get_verification_badge($verification->verification_status, $verification->is_valid);
    }

    /**
     * Add Verified / Unverified / Invalid links to the users subsubsub nav
     */
    public function add_verification_views($views)
    {
        $summary = $this->get_user_verification_summary();
        $verified_count = (int) $summary['verified'];
        $unverified_count = (int) $summary['unverified'];
        $invalid_count = (int) $summary['invalid'];

        $current = isset($_GET['dpemail_verified']) ? sanitize_key(wp_unslash($_GET['dpemail_verified'])) : '';
        $base_url = admin_url('users.php');

        $views['dpemail_verified'] = \sprintf(
            '<a href="%s"%s>%s <span class="count">(%s)</span></a>',
            esc_url(add_query_arg('dpemail_verified', 'verified', $base_url)),
            $current === 'verified' ? ' class="current" aria-current="page"' : '',
            __('Verified', 'dp-email-newsletter'),
            number_format_i18n($verified_count),
        );

        $views['dpemail_unverified'] = \sprintf(
            '<a href="%s"%s>%s <span class="count">(%s)</span></a>',
            esc_url(add_query_arg('dpemail_verified', 'unverified', $base_url)),
            $current === 'unverified' ? ' class="current" aria-current="page"' : '',
            __('Unverified', 'dp-email-newsletter'),
            number_format_i18n($unverified_count),
        );

        $views['dpemail_invalid'] = \sprintf(
            '<a href="%s"%s>%s <span class="count">(%s)</span></a>',
            esc_url(add_query_arg('dpemail_verified', 'invalid', $base_url)),
            $current === 'invalid' ? ' class="current" aria-current="page"' : '',
            __('Invalid', 'dp-email-newsletter'),
            number_format_i18n($invalid_count),
        );

        // Remove "current" class from "All" when one of our views is active
        if ($current && isset($views['all'])) {
            $views['all'] = preg_replace('/class="current"/', '', (string) $views['all']);
            $views['all'] = preg_replace('/aria-current="page"/', '', $views['all']);
        }

        return $views;
    }

    /**
     * Filter the users query when a verification view is selected
     */
    public function filter_users_by_verification($query): void
    {
        global $pagenow;
        if ($pagenow !== 'users.php' || !is_admin()) {
            return;
        }

        $filter = isset($_GET['dpemail_verified']) ? sanitize_key(wp_unslash($_GET['dpemail_verified'])) : '';
        if (!\in_array($filter, ['verified', 'unverified', 'invalid'], true)) {
            return;
        }

        $summary = $this->get_user_verification_summary();
        $user_ids = [];
        if ($filter === 'verified') {
            $user_ids = $summary['ids']['verified'];
        } elseif ($filter === 'unverified') {
            $user_ids = $summary['ids']['unverified'];
        } elseif ($filter === 'invalid') {
            $user_ids = $summary['ids']['invalid'];
        }

        if (empty($user_ids)) {
            $user_ids = [0]; // Force empty result set
        }

        $query->set('include', $user_ids);
    }

    /**
     * Render verify section on user profile pages
     */
    public function render_profile_verify_section($user): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        global $wpdb;
        $verifications_table = \DpemailWP\Database\TableResolver::get('email_verifications');

        $verification = $wpdb->get_row($wpdb->prepare(
            "SELECT verification_status, is_valid, is_disposable, is_role_account, smtp_valid, risk_score, last_verified_at
             FROM $verifications_table WHERE email = %s",
            $user->user_email,
        ));

        $nonce = wp_create_nonce('dpemail_verify_wp_users');
        ?>
        <h2><?php _e('Email Verification', 'dp-email-newsletter'); ?></h2>
        <table class="form-table">
            <tr>
                <th><label><?php _e('Verification Status', 'dp-email-newsletter'); ?></label></th>
                <td>
                    <span id="dpemail-verify-status-<?php echo esc_attr($user->ID); ?>">
                    <?php if ($verification): ?>
                        <?php echo $this->get_verification_badge($verification->verification_status, $verification->is_valid); ?>
                        <br>
                        <span class="description">
                            <?php printf(__('Last checked: %s', 'dp-email-newsletter'), mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $verification->last_verified_at)); ?>
                            <?php if ($verification->is_disposable): ?> | <strong style="color: #d63638;"><?php _e('Disposable', 'dp-email-newsletter'); ?></strong><?php endif; ?>
                            <?php if ($verification->is_role_account): ?> | <?php _e('Role account', 'dp-email-newsletter'); ?><?php endif; ?>
                            <?php if ($verification->risk_score > 0): ?> | <?php printf(__('Risk: %d%%', 'dp-email-newsletter'), $verification->risk_score); ?><?php endif; ?>
                        </span>
                    <?php else: ?>
                        <span style="color: #999;"><?php _e('Not verified yet', 'dp-email-newsletter'); ?></span>
                    <?php endif; ?>
                    </span>
                    <br style="margin-bottom: 8px;">
                    <button type="button" class="button dpemail-verify-single-user" data-user-id="<?php echo esc_attr($user->ID); ?>" data-nonce="<?php echo esc_attr($nonce); ?>">
                        <span class="dashicons dashicons-yes-alt" style="font-size: 16px; vertical-align: text-bottom; margin-right: 2px;"></span>
                        <?php echo $verification ? __('Re-verify Email', 'dp-email-newsletter') : __('Verify Email', 'dp-email-newsletter'); ?>
                    </button>
                </td>
            </tr>
            <tr>
                <th><label><?php _e('Manual Override', 'dp-email-newsletter'); ?></label></th>
                <td>
                    <select id="dpemail-manual-override-<?php echo esc_attr($user->ID); ?>" class="dpemail-manual-override-select">
                        <option value=""><?php _e('— Select action —', 'dp-email-newsletter'); ?></option>
                        <option value="deliverable"><?php _e('Mark as Verified', 'dp-email-newsletter'); ?></option>
                        <option value="undeliverable"><?php _e('Mark as Invalid', 'dp-email-newsletter'); ?></option>
                        <option value="clear"><?php _e('Clear Verification (Unverified)', 'dp-email-newsletter'); ?></option>
                    </select>
                    <button type="button" class="button dpemail-manual-override-btn" data-user-id="<?php echo esc_attr($user->ID); ?>" data-nonce="<?php echo esc_attr($nonce); ?>">
                        <?php _e('Apply', 'dp-email-newsletter'); ?>
                    </button>
                    <span class="description"><?php _e('Override the verification status for this user.', 'dp-email-newsletter'); ?></span>
                </td>
            </tr>
        </table>
        <script>
        (function() {
            document.querySelectorAll('.dpemail-verify-single-user').forEach(function(btn) {
                btn.addEventListener('click', function(e) {
                    e.preventDefault();
                    var userId = this.getAttribute('data-user-id');
                    var nonce = this.getAttribute('data-nonce');
                    var statusSpan = document.getElementById('dpemail-verify-status-' + userId);
                    this.disabled = true;
                    this.textContent = '<?php echo esc_js(__('Verifying...', 'dp-email-newsletter')); ?>';

                    var fd = new FormData();
                    fd.append('action', 'dpemail_verify_single_user_email');
                    fd.append('nonce', nonce);
                    fd.append('user_id', userId);

                    fetch(ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' })
                        .then(function(r) { return r.json(); })
                        .then(function(response) {
                            if (response.success) {
                                if (statusSpan) statusSpan.innerHTML = response.data.status_html;
                                btn.textContent = '<?php echo esc_js(__('Verified!', 'dp-email-newsletter')); ?>';
                                setTimeout(function() { location.reload(); }, 1500);
                            } else {
                                btn.textContent = response.data || '<?php echo esc_js(__('Failed', 'dp-email-newsletter')); ?>';
                                btn.disabled = false;
                            }
                        })
                        .catch(function() {
                            btn.textContent = '<?php echo esc_js(__('Error', 'dp-email-newsletter')); ?>';
                            btn.disabled = false;
                        });
                });
            });

            // Manual override buttons
            document.querySelectorAll('.dpemail-manual-override-btn').forEach(function(btn) {
                btn.addEventListener('click', function(e) {
                    e.preventDefault();
                    var userId = this.getAttribute('data-user-id');
                    var nonce = this.getAttribute('data-nonce');
                    var select = document.getElementById('dpemail-manual-override-' + userId);
                    var status = select.value;
                    var statusSpan = document.getElementById('dpemail-verify-status-' + userId);

                    if (!status) {
                        alert('<?php echo esc_js(__('Please select an action.', 'dp-email-newsletter')); ?>');
                        return;
                    }

                    if (!confirm('<?php echo esc_js(__('Are you sure you want to manually override the verification status?', 'dp-email-newsletter')); ?>')) {
                        return;
                    }

                    this.disabled = true;
                    this.textContent = '<?php echo esc_js(__('Applying...', 'dp-email-newsletter')); ?>';

                    var fd = new FormData();
                    fd.append('action', 'dpemail_manual_verify_override');
                    fd.append('nonce', nonce);
                    fd.append('user_id', userId);
                    fd.append('status', status);

                    fetch(ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' })
                        .then(function(r) { return r.json(); })
                        .then(function(response) {
                            if (response.success) {
                                if (statusSpan) statusSpan.innerHTML = response.data.status_html;
                                btn.textContent = '<?php echo esc_js(__('Done!', 'dp-email-newsletter')); ?>';
                                select.value = '';
                                setTimeout(function() {
                                    btn.textContent = '<?php echo esc_js(__('Apply', 'dp-email-newsletter')); ?>';
                                    btn.disabled = false;
                                }, 2000);
                            } else {
                                btn.textContent = response.data || '<?php echo esc_js(__('Failed', 'dp-email-newsletter')); ?>';
                                btn.disabled = false;
                            }
                        })
                        .catch(function() {
                            btn.textContent = '<?php echo esc_js(__('Error', 'dp-email-newsletter')); ?>';
                            btn.disabled = false;
                        });
                });
            });
        })();
        </script>
        <?php
    }

    /**
     * Add verification bulk actions to Users dropdown
     */
    public function add_verification_bulk_actions(array $actions)
    {
        if (!current_user_can('manage_options')) {
            return $actions;
        }

        $actions['dpemail_mark_verified']   = __('Mark as Verified', 'dp-email-newsletter');
        $actions['dpemail_mark_unverified'] = __('Mark as Unverified', 'dp-email-newsletter');
        $actions['dpemail_mark_invalid']    = __('Mark as Invalid', 'dp-email-newsletter');
        $actions['dpemail_verify_api']      = __('Verify via API', 'dp-email-newsletter');

        return $actions;
    }

    /**
     * Handle verification bulk actions on Users page
     */
    public function handle_verification_bulk_actions($redirect_url, $action, $user_ids)
    {
        if (!current_user_can('manage_options') || empty($user_ids)) {
            return $redirect_url;
        }

        $manual_actions = [
            'dpemail_mark_verified'   => ['status' => 'deliverable', 'is_valid' => 1],
            'dpemail_mark_unverified' => null, // delete the record
            'dpemail_mark_invalid'    => ['status' => 'undeliverable', 'is_valid' => 0],
        ];

        if (isset($manual_actions[$action])) {
            global $wpdb;
            $verifications_table = \DpemailWP\Database\TableResolver::get('email_verifications');
            $count = 0;

            foreach ($user_ids as $user_id) {
                $user = get_userdata($user_id);
                if (!$user) {
                    continue;
                }

                if ($manual_actions[$action] === null) {
                    // Mark as unverified = delete the verification record
                    $wpdb->delete($verifications_table, ['email' => $user->user_email]);
                } else {
                    $data = [
                        'email'               => $user->user_email,
                        'verification_status'  => $manual_actions[$action]['status'],
                        'is_valid'            => $manual_actions[$action]['is_valid'],
                        'is_disposable'       => 0,
                        'is_role_account'     => 0,
                        'smtp_valid'          => $manual_actions[$action]['is_valid'],
                        'risk_score'          => $manual_actions[$action]['is_valid'] !== 0 ? 0 : 100,
                        'provider_response'   => wp_json_encode(['source' => 'manual_override', 'set_by' => get_current_user_id()]),
                        'last_verified_at'    => current_time('mysql'),
                        'next_verification_at' => null,
                        'verification_count'  => 1,
                    ];

                    $existing = $wpdb->get_var($wpdb->prepare(
                        "SELECT id FROM $verifications_table WHERE email = %s",
                        $user->user_email,
                    ));

                    if ($existing) {
                        unset($data['email']);
                        $wpdb->update($verifications_table, $data, ['email' => $user->user_email]);
                    } else {
                        $wpdb->insert($verifications_table, $data);
                    }
                }
                $count++;
            }

            return add_query_arg([
                'dpemail_bulk_verify' => $action,
                'dpemail_bulk_count'  => $count,
            ], $redirect_url);
        }

        if ($action === 'dpemail_verify_api') {
            global $wpdb;
            $verifications_table = \DpemailWP\Database\TableResolver::get('email_verifications');
            $zeruh_client = new \DpemailWP\Api\ZeruhClient();
            $verified = 0;
            $failed = 0;

            foreach ($user_ids as $user_id) {
                $user = get_userdata($user_id);
                if (!$user) {
                    continue;
                }

                try {
                    $result = $zeruh_client->verify_email($user->user_email);

                    if (is_wp_error($result)) {
                        $failed++;
                        usleep(35000);
                        continue;
                    }

                    $parsed = $zeruh_client->parse_verification_result($result);

                    $data = [
                        'email'               => $user->user_email,
                        'verification_status'  => $parsed['verification_status'],
                        'is_valid'            => $parsed['is_valid'] ? 1 : 0,
                        'is_disposable'       => $parsed['is_disposable'] ? 1 : 0,
                        'is_role_account'     => $parsed['is_role_account'] ? 1 : 0,
                        'smtp_valid'          => $parsed['smtp_valid'] ? 1 : 0,
                        'risk_score'          => $parsed['risk_score'],
                        'provider_response'   => wp_json_encode($result),
                        'last_verified_at'    => current_time('mysql'),
                        'next_verification_at' => date('Y-m-d H:i:s', strtotime('+30 days')),
                        'verification_count'  => 1,
                    ];

                    $existing = $wpdb->get_var($wpdb->prepare(
                        "SELECT id FROM $verifications_table WHERE email = %s",
                        $user->user_email,
                    ));

                    if ($existing) {
                        $count_val = (int) $wpdb->get_var($wpdb->prepare(
                            "SELECT verification_count FROM $verifications_table WHERE email = %s",
                            $user->user_email,
                        ));
                        $data['verification_count'] = $count_val + 1;
                        unset($data['email']);
                        $wpdb->update($verifications_table, $data, ['email' => $user->user_email]);
                    } else {
                        $wpdb->insert($verifications_table, $data);
                    }

                    $verified++;
                    usleep(35000); // Rate limit
                } catch (\Exception) {
                    $failed++;
                }
            }

            return add_query_arg([
                'dpemail_bulk_verify' => 'dpemail_verify_api',
                'dpemail_bulk_count'  => $verified,
                'dpemail_bulk_failed' => $failed,
            ], $redirect_url);
        }

        return $redirect_url;
    }

    /**
     * Show admin notice after bulk verification actions
     */
    public function show_verification_bulk_notices(): void
    {
        $screen = get_current_screen();
        if (!$screen || $screen->id !== 'users') {
            return;
        }
        if (!isset($_GET['dpemail_bulk_verify'])) {
            return;
        }

        $action = isset($_GET['dpemail_bulk_verify']) ? sanitize_key(wp_unslash($_GET['dpemail_bulk_verify'])) : '';
        $count  = isset($_GET['dpemail_bulk_count']) ? absint(sanitize_text_field(wp_unslash($_GET['dpemail_bulk_count']))) : 0;
        $failed = isset($_GET['dpemail_bulk_failed']) ? absint(sanitize_text_field(wp_unslash($_GET['dpemail_bulk_failed']))) : 0;

        $messages = [
            'dpemail_mark_verified'   => \sprintf(_n('%s user marked as verified.', '%s users marked as verified.', $count, 'dp-email-newsletter'), dpemail_num($count)),
            'dpemail_mark_unverified' => \sprintf(_n('%s user marked as unverified.', '%s users marked as unverified.', $count, 'dp-email-newsletter'), dpemail_num($count)),
            'dpemail_mark_invalid'    => \sprintf(_n('%s user marked as invalid.', '%s users marked as invalid.', $count, 'dp-email-newsletter'), dpemail_num($count)),
            'dpemail_verify_api'      => \sprintf(_n('%s user verified via API.', '%s users verified via API.', $count, 'dp-email-newsletter'), dpemail_num($count)),
        ];

        if (!isset($messages[$action])) {
            return;
        }

        $message = $messages[$action];
        if ($action === 'dpemail_verify_api' && $failed > 0) {
            $message .= ' ' . \sprintf(_n('%s failed.', '%s failed.', $failed, 'dp-email-newsletter'), dpemail_num($failed));
        }

        printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html($message));
    }

    /**
     * AJAX handler: manual verification override from user profile
     */
    public function handle_manual_verify_override(): void
    {
        check_ajax_referer('dpemail_verify_wp_users', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
            return;
        }

        $user_id = isset($_POST['user_id']) ? absint(sanitize_text_field(wp_unslash($_POST['user_id']))) : 0;
        $status  = isset($_POST['status']) ? sanitize_key(wp_unslash($_POST['status'])) : '';

        if (!$user_id || !\in_array($status, ['deliverable', 'undeliverable', 'clear'], true)) {
            wp_send_json_error(__('Invalid parameters', 'dp-email-newsletter'));
            return;
        }

        $user = get_userdata($user_id);
        if (!$user) {
            wp_send_json_error(__('User not found', 'dp-email-newsletter'));
            return;
        }

        global $wpdb;
        $verifications_table = \DpemailWP\Database\TableResolver::get('email_verifications');

        if ($status === 'clear') {
            $wpdb->delete($verifications_table, ['email' => $user->user_email]);
            wp_send_json_success([
                'status' => 'cleared',
                'status_html' => '<span style="color: #999;">' . __('Not verified yet', 'dp-email-newsletter') . '</span>',
            ]);
        }

        $is_valid = ($status === 'deliverable') ? 1 : 0;
        $data = [
            'email'               => $user->user_email,
            'verification_status'  => $status,
            'is_valid'            => $is_valid,
            'is_disposable'       => 0,
            'is_role_account'     => 0,
            'smtp_valid'          => $is_valid,
            'risk_score'          => $is_valid !== 0 ? 0 : 100,
            'provider_response'   => wp_json_encode(['source' => 'manual_override', 'set_by' => get_current_user_id()]),
            'last_verified_at'    => current_time('mysql'),
            'next_verification_at' => null,
            'verification_count'  => 1,
        ];

        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $verifications_table WHERE email = %s",
            $user->user_email,
        ));

        if ($existing) {
            unset($data['email']);
            $wpdb->update($verifications_table, $data, ['email' => $user->user_email]);
        } else {
            $wpdb->insert($verifications_table, $data);
        }

        wp_send_json_success([
            'status' => $status,
            'is_valid' => $is_valid,
            'status_html' => $this->get_verification_badge($status, $is_valid)
                . '<br><span class="description">'
                . \sprintf(__('Manually set: %s', 'dp-email-newsletter'), mysql2date(get_option('date_format') . ' ' . get_option('time_format'), current_time('mysql')))
                . '</span>',
        ]);
    }

    /**
     * Get a verification status badge HTML
     */
    private function get_verification_badge($status, $is_valid): string
    {
        $colors = [
            'deliverable' => ['bg' => '#d4edda', 'text' => '#155724'],
            'risky'       => ['bg' => '#fff3cd', 'text' => '#856404'],
            'undeliverable' => ['bg' => '#f8d7da', 'text' => '#721c24'],
            'unknown'     => ['bg' => '#e2e3e5', 'text' => '#383d41'],
        ];

        $color = $colors[$status] ?? $colors['unknown'];
        $label = ucfirst((string) $status);

        if ($is_valid) {
            $icon = '<span class="dashicons dashicons-yes" style="font-size: 14px; vertical-align: text-bottom;"></span>';
        } else {
            $icon = '<span class="dashicons dashicons-warning" style="font-size: 14px; vertical-align: text-bottom;"></span>';
        }

        return \sprintf(
            '<span style="display: inline-block; padding: 2px 8px; border-radius: 3px; font-size: 12px; background: %s; color: %s;">%s %s</span>',
            $color['bg'],
            $color['text'],
            $icon,
            esc_html($label),
        );
    }

    public function get_version()
    {
        return $this->version;
    }
}
