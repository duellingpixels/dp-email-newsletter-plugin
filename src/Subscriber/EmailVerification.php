<?php

declare(strict_types=1);

namespace DpemailWP\Subscriber;

use DpemailWP\Api\TurnstileVerifier;
use DpemailWP\Api\ZeruhClient;
use DpemailWP\Database\TableResolver;
use DpemailWP\Utils\Logger;

/**
 * Email Verification Handler
 *
 * Handles email verification for WordPress and WooCommerce registrations
 * using Zeruh API and existing double opt-in infrastructure.
 *
 * @since 3.0.0
 */
class EmailVerification
{
    /**
     * Zeruh API client
     */
    private \DpemailWP\Api\ZeruhClient $zeruh_client;

    /**
     * Turnstile verifier
     */
    private \DpemailWP\Api\TurnstileVerifier $turnstile;

    /**
     * Subscriber manager
     */
    private \DpemailWP\Subscriber\Manager $subscriber_manager;

    /**
     * Logger instance
     */
    private \DpemailWP\Utils\Logger $logger;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->zeruh_client = new ZeruhClient();
        $this->turnstile = new TurnstileVerifier();
        $this->subscriber_manager = new Manager();
        $this->logger = new Logger();

        // Hook into WordPress user registration (after user is created)
        add_action('user_register', $this->handle_wordpress_registration(...), 15, 1);

        // Hook into WooCommerce customer registration (after customer is created)
        add_action('dpemail_wc_customer_registered', $this->handle_woocommerce_registration(...), 10, 2);

        // Add Turnstile to WordPress registration form (always add hooks, check config at render time)
        add_action('register_form', $this->render_wordpress_turnstile(...));
        add_filter('registration_errors', $this->verify_wordpress_turnstile(...), 10, 3);
        add_action('login_enqueue_scripts', $this->enqueue_turnstile_script(...));

        // Add Turnstile to WooCommerce registration form (always add hooks, check config at render time)
        add_action('woocommerce_register_form', $this->render_woocommerce_turnstile(...));
        add_filter('woocommerce_registration_errors', $this->verify_woocommerce_turnstile(...), 10, 3);
        add_action('wp_enqueue_scripts', $this->enqueue_woocommerce_turnstile_script(...));

        // Add email verification column to WordPress Users admin page
        add_filter('manage_users_columns', $this->add_verification_column(...));
        add_filter('manage_users_custom_column', $this->display_verification_column(...), 10, 3);
        add_action('admin_enqueue_scripts', $this->enqueue_verification_column_styles(...));

        // Add email verification section to user profile page
        add_action('show_user_profile', $this->display_verification_profile_section(...));
        add_action('edit_user_profile', $this->display_verification_profile_section(...));

        // Register batch re-verification cron job
        add_action('dpemail_batch_reverify_emails', $this->batch_reverify_emails(...));

        // Schedule the cron job if not already scheduled
        if (!wp_next_scheduled('dpemail_batch_reverify_emails')) {
            // Schedule to run daily at 2 AM
            wp_schedule_event(strtotime('tomorrow 2:00 AM'), 'daily', 'dpemail_batch_reverify_emails');
        }
    }

    /**
     * Handle WordPress user registration
     *
     * @param int $user_id User ID
     */
    public function handle_wordpress_registration($user_id): void
    {
        $user = get_userdata($user_id);
        if (!$user) {
            return;
        }

        // Track WordPress user registration with WP-Tao (always track, regardless of verification setting)
        $this->track_wordpress_registration($user_id, $user->user_email);

        // Check if verification is enabled for WordPress registration
        $settings = get_option('dpemail_verification_settings', []);
        if (empty($settings['verify_wordpress_registration'])) {
            return;
        }

        $this->logger->info('Processing WordPress user registration for email verification', [
            'user_id' => $user_id,
            'email' => $user->user_email,
        ]);

        // Verify email with Zeruh API
        $verification = $this->verify_email_with_zeruh($user->user_email);

        // Track email verification with WP-Tao
        $this->track_email_verification($user->user_email, $verification, 'wordpress_registration');

        // Find the subscriber that was just created
        $subscriber = $this->subscriber_manager->get_subscriber_by_email($user->user_email);
        if (!$subscriber) {
            $this->logger->warning('Subscriber not found for WordPress user', [
                'user_id' => $user_id,
                'email' => $user->user_email,
            ]);
            return;
        }

        // Update subscriber for verification
        $this->update_subscriber_for_verification(
            $subscriber->id,
            $user->user_email,
            'wordpress_registration',
            $verification,
            [
                'first_name' => $user->first_name ?: '',
                'last_name' => $user->last_name ?: '',
            ],
        );
    }

    /**
     * Handle WooCommerce customer registration
     *
     * @param int $customer_id WooCommerce customer ID
     * @param string $email Customer email
     */
    public function handle_woocommerce_registration($customer_id, $email): void
    {
        if (!class_exists('WC_Customer')) {
            return;
        }

        // Track WooCommerce customer registration with WP-Tao (always track, regardless of verification setting)
        $this->track_woocommerce_registration($customer_id, $email);

        // Check if verification is enabled for WooCommerce registration
        $settings = get_option('dpemail_verification_settings', []);
        if (empty($settings['verify_woocommerce_registration'])) {
            return;
        }

        $this->logger->info('Processing WooCommerce customer registration for email verification', [
            'customer_id' => $customer_id,
            'email' => $email,
        ]);

        // Verify email with Zeruh API
        $verification = $this->verify_email_with_zeruh($email);

        // Track email verification with WP-Tao
        $this->track_email_verification($email, $verification, 'woocommerce_registration');

        // Find the subscriber
        $subscriber = $this->subscriber_manager->get_subscriber_by_email($email);
        if (!$subscriber) {
            $this->logger->warning('Subscriber not found for WooCommerce customer', [
                'customer_id' => $customer_id,
                'email' => $email,
            ]);
            return;
        }

        // Get customer details
        $customer = new \WC_Customer($customer_id);

        // Update subscriber for verification
        $this->update_subscriber_for_verification(
            $subscriber->id,
            $email,
            'woocommerce_registration',
            $verification,
            [
                'first_name' => $customer->get_first_name() ?: '',
                'last_name' => $customer->get_last_name() ?: '',
            ],
        );
    }

    /**
     * Verify email with Zeruh API
     *
     * @param string $email Email address to verify
     * @return array|\WP_Error Verification result
     */
    private function verify_email_with_zeruh($email)
    {
        // Check if we have a recent verification cached
        $cached = $this->get_cached_verification($email);
        if ($cached) {
            $this->logger->info('Using cached email verification', [
                'email' => $email,
                'status' => $cached['verification_status'],
            ]);
            return $cached;
        }

        // Verify with Zeruh API
        $this->logger->info('Verifying email with Zeruh API', ['email' => $email]);
        $result = $this->zeruh_client->verify_email($email);

        // Parse and store result
        $verification_data = $this->zeruh_client->parse_verification_result($result);
        $this->store_verification_result($email, $verification_data);

        return $verification_data;
    }

    /**
     * Update subscriber for email verification
     *
     * @param int $subscriber_id Subscriber ID
     * @param string $email Email address
     * @param string $consent_method Consent method
     * @param array $verification_result Zeruh verification result
     * @param array $user_data Additional user data (first_name, last_name)
     */
    private function update_subscriber_for_verification($subscriber_id, $email, string $consent_method, $verification_result, array $user_data = []): void
    {
        // Generate confirmation token
        $token = wp_generate_password(32, false);

        // Update subscriber status to pending and set confirmation token
        $this->subscriber_manager->update_subscriber($subscriber_id, [
            'status' => 'pending',
            'confirmation_token' => $token,
            'consent_method' => $consent_method,
        ]);

        $this->logger->info('Subscriber updated for email verification', [
            'subscriber_id' => $subscriber_id,
            'email' => $email,
            'consent_method' => $consent_method,
            'email_valid' => $verification_result['is_valid'] ?? false,
        ]);

        // Send verification email
        $this->send_verification_email($email, $token, $user_data);
    }

    /**
     * Send verification email
     *
     * @param string $email Email address
     * @param string $token Confirmation token
     * @param array $user_data User data (first_name, last_name)
     */
    private function send_verification_email($email, $token, $user_data = []): void
    {
        // Build confirmation URL (same format as SignupForm.php).
        // Newly generated links use the canonical dpemail_confirm action; the
        // handler still accepts the legacy emailit_confirm for old emails.
        $confirmation_url = add_query_arg([
            'action' => 'dpemail_confirm',
            'token' => $token,
            'email' => rawurlencode($email),
        ], home_url());

        // Get plugin email settings
        $plugin_settings = get_option('dpemail_wp_settings', []);
        $from_name = $plugin_settings['default_from_name'] ?? get_bloginfo('name');
        $from_email = $plugin_settings['default_from_email'] ?? get_option('admin_email');

        $subject = \sprintf(__('Please confirm your email address for %s', 'dp-email-newsletter'), $from_name);

        $first_name = $user_data['first_name'] ?? '';
        $greeting   = $first_name !== '' ? \sprintf(__('Hi %s,', 'dp-email-newsletter'), $first_name) : __('Hello,', 'dp-email-newsletter');

        $message = $this->load_email_template('registration-verification', [
            'header'           => $this->build_transactional_header(),
            'footer'           => $this->build_transactional_footer(),
            'greeting'         => esc_html($greeting),
            'from_name'        => esc_html($from_name),
            'confirmation_url' => esc_url($confirmation_url),
            'button_text'      => esc_html(__('Confirm Email Address', 'dp-email-newsletter')),
        ]);

        // Set proper headers
        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            \sprintf('From: %s <%s>', $from_name, $from_email),
            \sprintf('Reply-To: %s <%s>', $from_name, $from_email),
        ];

        // Send email using wp_mail (fallback, not through Maileroo)
        $sent = wp_mail($email, $subject, $message, $headers);

        if ($sent) {
            $this->logger->info('Verification email sent', [
                'email' => $email,
                'confirmation_url' => $confirmation_url,
            ]);
        } else {
            $this->logger->error('Failed to send verification email', [
                'email' => $email,
            ]);
        }
    }

    private function build_transactional_header(): string
    {
        return \DpemailWP\Utils\EmailTemplate::transactional_header();
    }

    private function build_transactional_footer(): string
    {
        return \DpemailWP\Utils\EmailTemplate::transactional_footer();
    }

    /**
     * Load an email template with theme-override support.
     *
     * Looks for the template in (in order):
     *   1. {child-theme}/dp-email-newsletter/emails/{name}.html
     *   2. {parent-theme}/dp-email-newsletter/emails/{name}.html
     *   3. {plugin}/templates/emails/{name}.html
     *
     * Replaces {{placeholder}} tokens with the values in $vars.
     */
    private function load_email_template(string $name, array $vars): string
    {
        $filename = $name . '.html';
        $paths    = [
            get_stylesheet_directory() . '/dp-email-newsletter/emails/' . $filename,
            get_template_directory() . '/dp-email-newsletter/emails/' . $filename,
            DPEMAIL_WP_PATH . 'templates/emails/' . $filename,
        ];

        $html = '';
        foreach ($paths as $path) {
            if (file_exists($path)) {
                $html = (string) file_get_contents($path);
                break;
            }
        }

        if ($html === '') {
            return '';
        }

        $search  = array_map(fn($k) => '{{' . $k . '}}', array_keys($vars));
        $replace = array_values($vars);

        return str_replace($search, $replace, $html);
    }

    /**
     * Get cached verification result
     *
     * @param string $email Email address
     * @return array|null Cached verification or null
     */
    private function get_cached_verification($email): ?array
    {
        global $wpdb;
        $table_name = TableResolver::get('email_verifications');

        $cached = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table_name} WHERE email = %s AND last_verified_at > DATE_SUB(NOW(), INTERVAL 30 DAY)",
            $email,
        ), ARRAY_A);

        if (!$cached) {
            return null;
        }

        return [
            'is_valid' => (bool) $cached['is_valid'],
            'status' => $cached['verification_status'],
            'verification_status' => $cached['verification_status'],
            'is_disposable' => (bool) $cached['is_disposable'],
            'is_role_account' => (bool) $cached['is_role_account'],
            'smtp_valid' => (bool) $cached['smtp_valid'],
            'risk_score' => (int) $cached['risk_score'],
            'provider_response' => $cached['provider_response'],
        ];
    }

    /**
     * Store verification result in database
     *
     * @param string $email Email address
     * @param array $verification_data Verification data
     */
    private function store_verification_result($email, $verification_data): void
    {
        global $wpdb;
        $table_name = TableResolver::get('email_verifications');

        // Check if verification already exists
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table_name} WHERE email = %s",
            $email,
        ));

        $data = [
            'email' => $email,
            'verification_status' => $verification_data['verification_status'] ?? 'unknown',
            'is_valid' => (int) ($verification_data['is_valid'] ?? 0),
            'is_disposable' => (int) ($verification_data['is_disposable'] ?? 0),
            'is_role_account' => (int) ($verification_data['is_role_account'] ?? 0),
            'smtp_valid' => (int) ($verification_data['smtp_valid'] ?? 0),
            'risk_score' => (int) ($verification_data['risk_score'] ?? 0),
            'provider_response' => $verification_data['provider_response'] ?? null,
            'last_verified_at' => current_time('mysql'),
            'next_verification_at' => date('Y-m-d H:i:s', strtotime('+30 days')),
        ];

        if ($exists) {
            // Update existing record
            $data['verification_count'] = $wpdb->get_var($wpdb->prepare(
                "SELECT verification_count FROM {$table_name} WHERE email = %s",
                $email,
            )) + 1;

            $wpdb->update(
                $table_name,
                $data,
                ['email' => $email],
                [
                    '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%d',
                ],
                ['%s'],
            );
        } else {
            // Insert new record
            $data['verification_count'] = 1;
            $data['created_at'] = current_time('mysql');

            $wpdb->insert(
                $table_name,
                $data,
                [
                    '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s',
                ],
            );
        }

        if ($wpdb->last_error) {
            $this->logger->error('Failed to store email verification', [
                'email' => $email,
                'error' => $wpdb->last_error,
            ]);
        } else {
            $this->logger->info('Email verification stored', [
                'email' => $email,
                'status' => $verification_data['verification_status'] ?? 'unknown',
            ]);
        }
    }

    /**
     * Enqueue Turnstile script on login/register pages
     */
    public function enqueue_turnstile_script(): void
    {
        if ($this->turnstile->is_configured()) {
            $this->turnstile->enqueue_script();
        }
    }

    /**
     * Enqueue Turnstile script on WooCommerce pages
     */
    public function enqueue_woocommerce_turnstile_script(): void
    {
        // Only enqueue on my account page
        if (\function_exists('is_account_page') && is_account_page() && $this->turnstile->is_configured()) {
            $this->turnstile->enqueue_script();
        }
    }

    /**
     * Render Turnstile widget on WordPress registration form
     */
    public function render_wordpress_turnstile(): void
    {
        if (!$this->turnstile->is_configured()) {
            return;
        }

        echo '<p>';
        echo $this->turnstile->render_widget(['theme' => 'light']);
        echo '</p>';
    }

    /**
     * Verify Turnstile token on WordPress registration
     *
     * @param \WP_Error $errors Registration errors
     * @param string $sanitized_user_login Sanitized username
     * @param string $user_email User email
     * @return \WP_Error
     */
    public function verify_wordpress_turnstile($errors, $sanitized_user_login, $user_email)
    {
        if (!$this->turnstile->is_configured()) {
            return $errors;
        }

        // WordPress registration may include a nonce depending on theme/customizations.
        // Validate it when present without breaking default flows that omit it.
        $wp_nonce = isset($_POST['_wpnonce']) ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        if ($wp_nonce !== '' && !wp_verify_nonce($wp_nonce, 'register')) {
            $errors->add('turnstile_error', __('Security check failed. Please refresh and try again.', 'dp-email-newsletter'));
            return $errors;
        }

        $turnstile_token = isset($_POST['cf-turnstile-response']) ? sanitize_text_field(wp_unslash($_POST['cf-turnstile-response'])) : '';

        if (empty($turnstile_token)) {
            $errors->add('turnstile_error', __('Please complete the captcha verification.', 'dp-email-newsletter'));
            return $errors;
        }

        $remote_ip = $this->get_client_ip();
        $verification = $this->turnstile->verify_token($turnstile_token, $remote_ip);

        if (!$verification['success']) {
            $this->logger->warning('Turnstile verification failed for WordPress registration', [
                'email' => $user_email,
                'errors' => $verification['error_codes'],
            ]);
            $errors->add('turnstile_error', __('Captcha verification failed. Please try again.', 'dp-email-newsletter'));
        }

        return $errors;
    }

    /**
     * Render Turnstile widget on WooCommerce registration form
     */
    public function render_woocommerce_turnstile(): void
    {
        if (!$this->turnstile->is_configured()) {
            return;
        }

        echo '<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">';
        echo $this->turnstile->render_widget(['theme' => 'light']);
        echo '</p>';
    }

    /**
     * Verify Turnstile token on WooCommerce registration
     *
     * @param \WP_Error $errors Registration errors
     * @param string $username Username
     * @param string $email Email address
     * @return \WP_Error
     */
    public function verify_woocommerce_turnstile($errors, $username, $email)
    {
        if (!$this->turnstile->is_configured()) {
            return $errors;
        }

        $wc_nonce = isset($_POST['woocommerce-register-nonce']) ? sanitize_text_field(wp_unslash($_POST['woocommerce-register-nonce'])) : '';
        if ($wc_nonce !== '' && !wp_verify_nonce($wc_nonce, 'woocommerce-register')) {
            $errors->add('turnstile_error', __('Security check failed. Please refresh and try again.', 'dp-email-newsletter'));
            return $errors;
        }

        $turnstile_token = isset($_POST['cf-turnstile-response']) ? sanitize_text_field(wp_unslash($_POST['cf-turnstile-response'])) : '';

        if (empty($turnstile_token)) {
            $errors->add('turnstile_error', __('Please complete the captcha verification.', 'dp-email-newsletter'));
            return $errors;
        }

        $remote_ip = $this->get_client_ip();
        $verification = $this->turnstile->verify_token($turnstile_token, $remote_ip);

        if (!$verification['success']) {
            $this->logger->warning('Turnstile verification failed for WooCommerce registration', [
                'email' => $email,
                'errors' => $verification['error_codes'],
            ]);
            $errors->add('turnstile_error', __('Captcha verification failed. Please try again.', 'dp-email-newsletter'));
        }

        return $errors;
    }

    /**
     * Best-effort client IP extraction for verification calls.
     */
    private function get_client_ip(): string
    {
        $ip_keys = ['HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'];
        foreach ($ip_keys as $key) {
            if (\array_key_exists($key, $_SERVER)) {
                $header_value = sanitize_text_field(wp_unslash((string) $_SERVER[$key]));
                foreach (explode(',', $header_value) as $ip) {
                    $ip = trim($ip);
                    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                        return $ip;
                    }
                }
            }
        }

        return isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR'])) : '';
    }

    /**
     * Add verification column to WordPress Users table
     *
     * @param array $columns Existing columns
     * @return array Modified columns
     */
    public function add_verification_column($columns): array
    {
        // Insert verification column after email column
        $new_columns = [];
        foreach ($columns as $key => $label) {
            $new_columns[$key] = $label;
            if ($key === 'email') {
                $new_columns['email_verification'] = __('Email Verification', 'dp-email-newsletter');
            }
        }
        return $new_columns;
    }

    /**
     * Display verification status in WordPress Users table
     *
     * @param string $output Custom column output
     * @param string $column_name Column name
     * @param int $user_id User ID
     * @return string Column content
     */
    public function display_verification_column($output, $column_name, $user_id)
    {
        if ($column_name !== 'email_verification') {
            return $output;
        }

        $user = get_userdata($user_id);
        if (!$user) {
            return '—';
        }

        // Get verification data from database
        global $wpdb;
        $verifications_table = TableResolver::get('email_verifications');

        $verification = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $verifications_table WHERE email = %s",
            $user->user_email,
        ));

        if (!$verification) {
            return '<span class="dpemail-verification-badge dpemail-verification-not-checked" title="' . esc_attr__('Not verified', 'dp-email-newsletter') . '">—</span>';
        }

        // Determine badge class, label, and icon based on status
        $verification_class = '';
        $verification_label = '';
        $verification_icon = '';

        switch ($verification->verification_status) {
            case 'deliverable':
                $verification_class = 'dpemail-verification-deliverable';
                $verification_label = __('Verified', 'dp-email-newsletter');
                $verification_icon = '✓';
                break;
            case 'risky':
                $verification_class = 'dpemail-verification-risky';
                $verification_label = __('Risky', 'dp-email-newsletter');
                $verification_icon = '⚠';
                break;
            case 'undeliverable':
                $verification_class = 'dpemail-verification-undeliverable';
                $verification_label = __('Invalid', 'dp-email-newsletter');
                $verification_icon = '✗';
                break;
            default:
                $verification_class = 'dpemail-verification-unknown';
                $verification_label = __('Unknown', 'dp-email-newsletter');
                $verification_icon = '?';
        }

        // Build tooltip with additional details
        $tooltip_parts = [];
        if ($verification->is_disposable) {
            $tooltip_parts[] = __('Disposable email', 'dp-email-newsletter');
        }
        if ($verification->is_role_account) {
            $tooltip_parts[] = __('Role account', 'dp-email-newsletter');
        }
        if (!empty($verification->risk_score)) {
            $tooltip_parts[] = \sprintf(__('Risk: %d%%', 'dp-email-newsletter'), $verification->risk_score);
        }
        if (!empty($verification->last_verified_at)) {
            $tooltip_parts[] = \sprintf(
                __('Verified: %s', 'dp-email-newsletter'),
                human_time_diff(strtotime($verification->last_verified_at)) . ' ago',
            );
        }

        $tooltip = $tooltip_parts === [] ? $verification_label : implode(' | ', $tooltip_parts);

        return \sprintf(
            '<span class="dpemail-verification-badge %s" title="%s"><span class="verification-icon">%s</span> <span class="verification-label">%s</span></span>',
            esc_attr($verification_class),
            esc_attr($tooltip),
            $verification_icon,
            esc_html($verification_label),
        );
    }

    /**
     * Enqueue styles for verification column on users page
     *
     * @param string $hook Current admin page hook
     */
    public function enqueue_verification_column_styles($hook): void
    {
        // Only load on users page and user profile pages
        if ($hook !== 'users.php' && $hook !== 'profile.php' && $hook !== 'user-edit.php') {
            return;
        }

        // Enqueue the subscribers CSS which contains verification badge styles
        wp_enqueue_style(
            'dpemail-verification-badges',
            plugin_dir_url(__FILE__) . '../../assets/css/subscribers.css',
            [],
            '1.0.0',
        );
    }

    /**
     * Display email verification section on user profile page
     *
     * @param \WP_User $user User object
     */
    public function display_verification_profile_section($user): void
    {
        // Get verification data from database
        global $wpdb;
        $verifications_table = TableResolver::get('email_verifications');

        $verification = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $verifications_table WHERE email = %s",
            $user->user_email,
        ));

        ?>
        <h2><?php _e('Email Verification Status', 'dp-email-newsletter'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php _e('Verification Status', 'dp-email-newsletter'); ?></th>
                <td>
                    <?php if (!$verification): ?>
                        <span class="dpemail-verification-badge dpemail-verification-not-checked">
                            <?php _e('Not Verified', 'dp-email-newsletter'); ?>
                        </span>
                        <p class="description">
                            <?php _e('This email address has not been verified yet.', 'dp-email-newsletter'); ?>
                        </p>
                    <?php else: ?>
                        <?php
                        // Determine badge details
                        $verification_class = '';
                        $verification_label = '';
                        $verification_icon = '';

                        switch ($verification->verification_status) {
                            case 'deliverable':
                                $verification_class = 'dpemail-verification-deliverable';
                                $verification_label = __('Deliverable', 'dp-email-newsletter');
                                $verification_icon = '✓';
                                break;
                            case 'risky':
                                $verification_class = 'dpemail-verification-risky';
                                $verification_label = __('Risky', 'dp-email-newsletter');
                                $verification_icon = '⚠';
                                break;
                            case 'undeliverable':
                                $verification_class = 'dpemail-verification-undeliverable';
                                $verification_label = __('Undeliverable', 'dp-email-newsletter');
                                $verification_icon = '✗';
                                break;
                            default:
                                $verification_class = 'dpemail-verification-unknown';
                                $verification_label = __('Unknown', 'dp-email-newsletter');
                                $verification_icon = '?';
                        }
                        ?>
                        <span class="dpemail-verification-badge <?php echo esc_attr($verification_class); ?>">
                            <span class="verification-icon"><?php echo $verification_icon; ?></span>
                            <span class="verification-label"><?php echo esc_html($verification_label); ?></span>
                        </span>

                        <table style="margin-top: 15px; border-collapse: collapse; width: 100%; max-width: 600px;">
                            <tbody>
                                <tr style="border-bottom: 1px solid #ddd;">
                                    <td style="padding: 8px 12px; font-weight: 600; width: 200px;">
                                        <?php _e('Valid Email', 'dp-email-newsletter'); ?>
                                    </td>
                                    <td style="padding: 8px 12px;">
                                        <?php echo $verification->is_valid ? '<span style="color: #155724;">✓ Yes</span>' : '<span style="color: #721c24;">✗ No</span>'; ?>
                                    </td>
                                </tr>
                                <tr style="border-bottom: 1px solid #ddd;">
                                    <td style="padding: 8px 12px; font-weight: 600;">
                                        <?php _e('SMTP Valid', 'dp-email-newsletter'); ?>
                                    </td>
                                    <td style="padding: 8px 12px;">
                                        <?php echo $verification->smtp_valid ? '<span style="color: #155724;">✓ Yes</span>' : '<span style="color: #721c24;">✗ No</span>'; ?>
                                    </td>
                                </tr>
                                <tr style="border-bottom: 1px solid #ddd;">
                                    <td style="padding: 8px 12px; font-weight: 600;">
                                        <?php _e('Disposable Email', 'dp-email-newsletter'); ?>
                                    </td>
                                    <td style="padding: 8px 12px;">
                                        <?php echo $verification->is_disposable ? '<span style="color: #721c24;">✓ Yes</span>' : '<span style="color: #155724;">✗ No</span>'; ?>
                                        <?php if ($verification->is_disposable): ?>
                                            <span class="description" style="display: block; margin-top: 3px;">
                                                <?php _e('Temporary email service detected', 'dp-email-newsletter'); ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <tr style="border-bottom: 1px solid #ddd;">
                                    <td style="padding: 8px 12px; font-weight: 600;">
                                        <?php _e('Role Account', 'dp-email-newsletter'); ?>
                                    </td>
                                    <td style="padding: 8px 12px;">
                                        <?php echo $verification->is_role_account ? '<span style="color: #856404;">✓ Yes</span>' : '<span style="color: #155724;">✗ No</span>'; ?>
                                        <?php if ($verification->is_role_account): ?>
                                            <span class="description" style="display: block; margin-top: 3px;">
                                                <?php _e('Generic role-based address (e.g., admin@, info@)', 'dp-email-newsletter'); ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <tr style="border-bottom: 1px solid #ddd;">
                                    <td style="padding: 8px 12px; font-weight: 600;">
                                        <?php _e('Risk Score', 'dp-email-newsletter'); ?>
                                    </td>
                                    <td style="padding: 8px 12px;">
                                        <strong><?php echo \intval($verification->risk_score); ?>%</strong>
                                        <?php
                                        $risk_color = '#155724'; // green
        if ($verification->risk_score > 70) {
            $risk_color = '#721c24'; // red
        } elseif ($verification->risk_score > 40) {
            $risk_color = '#856404'; // yellow
        }
        ?>
                                        <div style="margin-top: 5px; height: 8px; background: #e0e0e0; border-radius: 4px; overflow: hidden; width: 200px;">
                                            <div style="height: 100%; background: <?php echo esc_attr($risk_color); ?>; width: <?php echo \intval($verification->risk_score); ?>%; transition: width 0.3s;"></div>
                                        </div>
                                        <span class="description" style="display: block; margin-top: 3px;">
                                            <?php _e('Higher score indicates higher risk', 'dp-email-newsletter'); ?>
                                        </span>
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 8px 12px; font-weight: 600;">
                                        <?php _e('Last Verified', 'dp-email-newsletter'); ?>
                                    </td>
                                    <td style="padding: 8px 12px;">
                                        <?php
        echo esc_html(
            \sprintf(
                __('%s ago (%s)', 'dp-email-newsletter'),
                human_time_diff(strtotime($verification->last_verified_at)),
                wp_date(get_option('date_format') . ' ' . get_option('time_format'), strtotime($verification->last_verified_at)),
            ),
        );
        ?>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </td>
            </tr>
        </table>
        <?php
    }

    /**
     * Batch re-verify emails that haven't been checked in 30+ days
     * Automatically removes WordPress user accounts with undeliverable emails
     *
     * Runs daily via WP-Cron
     */
    public function batch_reverify_emails(): ?array
    {
        $this->logger->info('Starting batch email re-verification');

        // Check if batch verification is enabled in settings
        $settings = get_option('dpemail_verification_settings', []);
        if (empty($settings['enable_batch_reverification'])) {
            $this->logger->info('Batch re-verification is disabled in settings');
            return null;
        }

        global $wpdb;
        $verifications_table = TableResolver::get('email_verifications');
        $subscribers_table = TableResolver::get('subscribers');

        // Get emails that need verification:
        // 1. Subscribers with NO verification record (never verified)
        // 2. OR emails with verification older than 30 days (re-verification)
        $thirty_days_ago = date('Y-m-d H:i:s', strtotime('-30 days'));

        $emails_to_verify = $wpdb->get_results($wpdb->prepare(
            "SELECT
                COALESCE(v.email, s.email) AS email,
                v.last_verified_at,
                v.verification_status,
                v.verification_count,
                CASE WHEN v.email IS NULL THEN 1 ELSE 0 END AS never_verified
             FROM $subscribers_table s
             LEFT JOIN $verifications_table v ON v.email = s.email
             WHERE v.email IS NULL
                OR v.last_verified_at < %s
             ORDER BY never_verified DESC, v.last_verified_at ASC
             LIMIT 100",
            $thirty_days_ago,
        ));

        if (empty($emails_to_verify)) {
            $this->logger->info('No emails need re-verification');
            return null;
        }

        $this->logger->info('Found emails to re-verify', [
            'count' => \count($emails_to_verify),
        ]);

        $stats = [
            'total' => \count($emails_to_verify),
            'verified' => 0,
            'failed' => 0,
            'undeliverable' => 0,
            'users_deleted' => 0,
            'deleted_users' => [],
        ];

        foreach ($emails_to_verify as $email_record) {
            // Re-verify with Zeruh
            $result = $this->zeruh_client->verify_email($email_record->email);

            if (is_wp_error($result)) {
                $this->logger->error('Verification failed', [
                    'email' => $email_record->email,
                    'error' => $result->get_error_message(),
                ]);
                $stats['failed']++;
                continue;
            }

            // Parse the verification result
            $parsed = $this->zeruh_client->parse_verification_result($result);

            // Insert or update verification record
            $verification_data = [
                'email' => $email_record->email,
                'verification_status' => $parsed['verification_status'],
                'is_valid' => $parsed['is_valid'],
                'is_disposable' => $parsed['is_disposable'],
                'is_role_account' => $parsed['is_role_account'],
                'smtp_valid' => $parsed['smtp_valid'],
                'risk_score' => $parsed['risk_score'],
                'provider_response' => $parsed['provider_response'],
                'last_verified_at' => current_time('mysql'),
                'next_verification_at' => date('Y-m-d H:i:s', strtotime('+30 days')),
                'verification_count' => ($email_record->verification_count ?? 0) + 1,
            ];

            // Check if record exists
            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM $verifications_table WHERE email = %s",
                $email_record->email,
            ));

            if ($existing) {
                // Update existing record
                $wpdb->update(
                    $verifications_table,
                    $verification_data,
                    ['email' => $email_record->email],
                    ['%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%d'],
                    ['%s'],
                );
            } else {
                // Insert new record
                $wpdb->insert(
                    $verifications_table,
                    $verification_data,
                    ['%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%d'],
                );
            }

            $stats['verified']++;

            // If email is undeliverable, delete the associated WordPress user account and subscriber
            if ($parsed['verification_status'] === 'undeliverable') {
                $stats['undeliverable']++;

                $this->logger->warning('Undeliverable email detected, preparing to delete user account and subscriber', [
                    'email' => $email_record->email,
                    'verification_status' => $parsed['verification_status'],
                    'is_valid' => $parsed['is_valid'],
                ]);

                // Check if deletion is enabled
                if (!empty($settings['delete_undeliverable_users'])) {
                    // Find WordPress user by email
                    $user = get_user_by('email', $email_record->email);

                    if ($user) {
                        // Don't delete administrators
                        if (\in_array('administrator', $user->roles, true)) {
                            $this->logger->warning('Skipping administrator account deletion', [
                                'email' => $email_record->email,
                                'user_id' => $user->ID,
                                'username' => $user->user_login,
                            ]);
                            continue;
                        }

                        // Delete the user account
                        require_once(ABSPATH . 'wp-admin/includes/user.php');
                        $deleted = wp_delete_user($user->ID);

                        if ($deleted) {
                            $stats['users_deleted']++;
                            $stats['deleted_users'][] = [
                                'user_id' => $user->ID,
                                'username' => $user->user_login,
                                'email' => $email_record->email,
                                'roles' => $user->roles,
                            ];

                            $this->logger->warning('WordPress user deleted due to undeliverable email', [
                                'user_id' => $user->ID,
                                'username' => $user->user_login,
                                'email' => $email_record->email,
                                'roles' => $user->roles,
                                'verification_status' => $parsed['verification_status'],
                            ]);
                        } else {
                            $this->logger->error('Failed to delete WordPress user', [
                                'user_id' => $user->ID,
                                'email' => $email_record->email,
                            ]);
                        }
                    }

                    // Always delete the subscriber record (whether or not there was a WordPress user)
                    $subscriber = $this->subscriber_manager->get_subscriber_by_email($email_record->email);
                    if ($subscriber) {
                        global $wpdb;
                        $subscribers_table = TableResolver::get('subscribers');
                        $subscriber_deleted = $wpdb->delete(
                            $subscribers_table,
                            ['id' => $subscriber->id],
                            ['%d'],
                        );

                        if ($subscriber_deleted) {
                            $this->logger->info('Subscriber record deleted', [
                                'subscriber_id' => $subscriber->id,
                                'email' => $email_record->email,
                                'had_user_account' => !empty($user),
                            ]);
                        } else {
                            $this->logger->error('Failed to delete subscriber record', [
                                'subscriber_id' => $subscriber->id,
                                'email' => $email_record->email,
                            ]);
                        }
                    }
                } else {
                    $this->logger->info('User deletion disabled, skipping account removal', [
                        'email' => $email_record->email,
                    ]);
                }
            }

            // Small delay to respect API rate limits (30 req/sec = ~33ms)
            usleep(35000);
        }

        $this->logger->info('Batch email re-verification completed', $stats);

        // Send admin notification if users were deleted
        if ($stats['users_deleted'] > 0) {
            $this->send_batch_verification_notification($stats);
        }

        return $stats;
    }

    /**
     * Send admin notification about batch verification results
     *
     * @param array $stats Verification statistics
     */
    private function send_batch_verification_notification(array $stats): void
    {
        $admin_email = get_option('admin_email');

        $subject = \sprintf(
            __('[%s] Email Verification Report: %d User Account(s) Deleted', 'dp-email-newsletter'),
            get_bloginfo('name'),
            $stats['users_deleted'],
        );

        $message = __("Email Verification Batch Report\n\n", 'dp-email-newsletter');

        $message .= \sprintf(
            __("Total emails re-verified: %d\n", 'dp-email-newsletter'),
            $stats['verified'],
        );

        $message .= \sprintf(
            __("Undeliverable emails found: %d\n", 'dp-email-newsletter'),
            $stats['undeliverable'],
        );

        $message .= \sprintf(
            __("User accounts deleted: %d\n\n", 'dp-email-newsletter'),
            $stats['users_deleted'],
        );

        if (!empty($stats['deleted_users'])) {
            $message .= __("Deleted Users:\n", 'dp-email-newsletter');
            $message .= "-------------------\n";

            foreach ($stats['deleted_users'] as $deleted) {
                $message .= \sprintf(
                    "• %s (%s) - %s\n",
                    $deleted['username'],
                    $deleted['email'],
                    implode(', ', $deleted['roles']),
                );
            }

            $message .= "\n";
        }

        $message .= \sprintf(
            __("Failed verifications: %d\n\n", 'dp-email-newsletter'),
            $stats['failed'],
        );

        $message .= \sprintf(
            __("Report generated: %s\n\n", 'dp-email-newsletter'),
            wp_date(get_option('date_format') . ' ' . get_option('time_format')),
        );

        $message .= \sprintf(
            __("You can manage email verification settings at:\n%s\n", 'dp-email-newsletter'),
            admin_url('admin.php?page=dpemail-settings&tab=advanced'),
        );

        wp_mail($admin_email, $subject, $message);

        $this->logger->info('Batch verification notification sent to admin', [
            'admin_email' => $admin_email,
            'users_deleted' => $stats['users_deleted'],
        ]);
    }

    /**
     * Track email verification with WP-Tao
     *
     * @param string $email Email address
     * @param array $verification_result Verification result from Zeruh
     * @param string $source Source of verification (contact_form, wordpress_registration, woocommerce_registration, etc.)
     */
    private function track_email_verification($email, $verification_result, string $source = 'unknown'): void
    {
        if (!\function_exists('do_action') || !has_action('wptao_track_event')) {
            return;
        }

        do_action('wptao_track_event', 'email_verified', [
            'title' => 'Email Verified',
            'value' => $email,
            'category' => 'verification',
            'tags' => [
                'email_verification',
                $verification_result['status'] ?? 'unknown',
                $source,
            ],
            'meta' => [
                'email' => $email,
                'verification_status' => $verification_result['status'] ?? 'unknown',
                'is_valid' => $verification_result['is_valid'] ?? false,
                'is_disposable' => $verification_result['is_disposable'] ?? false,
                'is_role_account' => $verification_result['is_role_account'] ?? false,
                'smtp_valid' => $verification_result['smtp_valid'] ?? false,
                'risk_score' => $verification_result['risk_score'] ?? 0,
                'source' => $source,
            ],
        ]);
    }

    /**
     * Track WordPress user registration with WP-Tao
     *
     * @param int $user_id User ID
     * @param string $email Email address
     */
    private function track_wordpress_registration($user_id, $email): void
    {
        if (!\function_exists('do_action') || !has_action('wptao_track_event')) {
            return;
        }

        $user = get_userdata($user_id);

        do_action('wptao_track_event', 'user_registered', [
            'title' => 'WordPress User Registered',
            'value' => $email,
            'category' => 'registration',
            'tags' => ['wordpress_registration', 'user_created'],
            'meta' => [
                'user_id' => $user_id,
                'registration_type' => 'wordpress',
            ],
            'user_data' => [
                'email' => $email,
                'first_name' => $user->first_name ?? '',
                'last_name' => $user->last_name ?? '',
            ],
        ]);
    }

    /**
     * Track WooCommerce customer registration with WP-Tao
     *
     * @param int $customer_id Customer ID
     * @param string $email Email address
     */
    private function track_woocommerce_registration($customer_id, $email): void
    {
        if (!\function_exists('do_action') || !has_action('wptao_track_event')) {
            return;
        }

        if (!class_exists('WC_Customer')) {
            return;
        }

        $customer = new \WC_Customer($customer_id);

        do_action('wptao_track_event', 'customer_registered', [
            'title' => 'WooCommerce Customer Registered',
            'value' => $email,
            'category' => 'registration',
            'tags' => ['woocommerce_registration', 'customer_created'],
            'meta' => [
                'customer_id' => $customer_id,
                'registration_type' => 'woocommerce',
            ],
            'user_data' => [
                'email' => $email,
                'first_name' => $customer->get_first_name() ?? '',
                'last_name' => $customer->get_last_name() ?? '',
            ],
        ]);
    }
}
