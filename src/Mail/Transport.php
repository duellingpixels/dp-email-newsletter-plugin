<?php

declare(strict_types=1);

namespace DpemailWP\Mail;

use DpemailWP\Database\TableResolver;
use DpemailWP\Services\EmailServiceFactory;
use DpemailWP\Utils\Logger;

class Transport
{
    private $api_client;
    private FallbackHandler $fallback_handler;
    private Logger $logger;

    /**
     * Preserved for backward compatibility. Previously used by the phpmailer_init
     * deferral path; no longer set internally since all emails now short-circuit
     * pre_wp_mail directly to avoid PHPMailer throwing a no-recipients exception.
     */
    private ?array $pending_phpmailer_send = null;

    public function __construct()
    {
        $this->api_client = EmailServiceFactory::create();
        $this->fallback_handler = new FallbackHandler($this);
        $this->logger = new Logger();
    }

    /**
     * Short-circuit wp_mail via the `pre_wp_mail` filter.
     *
     * Returning a non-null value short-circuits wp_mail entirely: `true` signals
     * successful delivery, `false` signals failure, `null` lets WordPress proceed
     * with its normal PHPMailer flow.
     *
     * @param null|bool $pre  Value from earlier filters in the `pre_wp_mail` chain.
     * @param array     $atts wp_mail args: to, subject, message, headers, attachments.
     * @return null|bool
     */
    public function short_circuit_wp_mail($pre, array $atts)
    {
        // Respect any earlier short-circuit
        if (null !== $pre) {
            return $pre;
        }

        if (!$this->should_intercept_email($atts)) {
            return null;
        }

        // Skip if API key is not configured for the current service provider
        $has_api_key = false;
        if (!empty(get_option('dpemail_secret_maileroo_api_key', ''))) {
            $has_api_key = true;
        } elseif (!empty(get_option('dpemail_secret_emailit_api_key', '')) || get_option('dpemail_wp_api_key')) {
            $has_api_key = true;
        }

        if (!$has_api_key) {
            $this->logger->debug('No API key configured for email service provider, using default mail', [
                'to' => $atts['to'],
                'subject' => $atts['subject'],
                'provider' => $this->api_client->get_provider_name(),
            ]);
            return null;
        }

        $this->logger->info('wp_mail intercepted', [
            'to'              => $atts['to'],
            'subject'         => $atts['subject'] ?? '',
            'attachment_type' => \gettype($atts['attachments'] ?? null),
            'attachment_raw'  => \is_string($atts['attachments'] ?? null) ? ($atts['attachments'] ?? '') : wp_json_encode($atts['attachments'] ?? null),
        ]);

        $email_data = $this->transform_wp_mail_args($atts);
        $email_data = apply_filters('dpemail_email_data', $email_data, $atts);

        if (!$this->validate_email_data($email_data)) {
            $this->logger->warning('Invalid email data, using fallback', [
                'to' => $email_data['to'] ?? 'unknown',
                'subject' => $email_data['subject'] ?? 'unknown',
            ]);
            return null;
        }

        $result = $this->api_client->send_email($email_data);

        if (is_wp_error($result)) {
            $this->fallback_handler->record_failure($result->get_error_code());

            if ($this->fallback_handler->should_use_fallback($result)) {
                $fallback_result = $this->fallback_handler->send($atts);
                if ($fallback_result) {
                    return true;
                }
            }

            $this->logger->error('Email service API failed', [
                'provider'   => $this->api_client->get_provider_name(),
                'error'      => $result->get_error_message(),
                'to'         => $email_data['to'],
                'from_email' => $email_data['from_email'],
                'subject'    => $email_data['subject'],
            ]);
            return null;
        }

        $this->fallback_handler->reset_failures();
        $this->store_email_tracking($result['email_id'] ?? null, $email_data);
        do_action('dpemail_email_sent', $result, $email_data, $atts);

        return true;
    }

    /**
     * Determine if an email should be intercepted and sent via Maileroo
     */
    private function should_intercept_email(array $atts): bool
    {
        $settings = get_option('dpemail_wp_settings', []);

        // Allow filtering to skip Dpemail for specific emails
        if (!apply_filters('dpemail_can_send', true, $atts)) {
            $this->logger->debug('Email skipped by filter', [
                'to' => $atts['to'],
                'subject' => $atts['subject'],
            ]);
            return false;
        }

        // Detect email source
        $email_source = $this->detect_email_source($atts);

        // Check routing settings
        $route_system_emails = !empty($settings['route_system_emails']);
        $route_woocommerce_emails = !empty($settings['route_woocommerce_emails']);

        // If email is from WordPress core (system) and routing is disabled, skip
        if ($email_source === 'wordpress_system' && !$route_system_emails) {
            $this->logger->debug('WordPress system email skipped (routing disabled)', [
                'to' => $atts['to'],
                'subject' => $atts['subject'],
            ]);
            return false;
        }

        // If email is from WooCommerce and routing is disabled, skip
        if ($email_source === 'woocommerce' && !$route_woocommerce_emails) {
            $this->logger->debug('WooCommerce email skipped (routing disabled)', [
                'to' => $atts['to'],
                'subject' => $atts['subject'],
            ]);
            return false;
        }

        // If no specific routing settings, default behavior: route everything if API key exists
        // This maintains backward compatibility
        return true;
    }

    /**
     * Detect the source of an email
     */
    private function detect_email_source(array $atts): string
    {
        // Check if it's a newsletter email (highest priority)
        if (isset($atts['newsletter_id']) || isset($atts['headers']['X-Newsletter-ID'])) {
            return 'newsletter';
        }

        // Check for WooCommerce emails
        if (did_action('woocommerce_email') ||
            did_action('woocommerce_order_status_changed') ||
            str_contains($atts['subject'] ?? '', '[WooCommerce]') ||
            str_contains($atts['subject'] ?? '', 'WooCommerce')) {
            return 'woocommerce';
        }

        // Check for WordPress core system emails
        $system_actions = [
            'wp_new_user_notification',
            'wp_password_change_notification',
            'wp_lostpassword_notification',
            'retrieve_password',
            'password_reset',
        ];

        foreach ($system_actions as $action) {
            if (did_action($action)) {
                return 'wordpress_system';
            }
        }

        // Check subject patterns for system emails
        $system_subject_patterns = [
            'password',
            'reset',
            'new user',
            'user account',
            'wordpress',
        ];

        $subject_lower = strtolower($atts['subject'] ?? '');
        foreach ($system_subject_patterns as $pattern) {
            if (str_contains($subject_lower, $pattern)) {
                return 'wordpress_system';
            }
        }

        // Default to unknown/other
        return 'other';
    }

    /**
     * phpmailer_init handler (priority 999).
     *
     * Previously used by the no-attachment deferral path. Now vestigial:
     * pending_phpmailer_send is never set, so this always returns early.
     * Kept registered on the hook to avoid errors; hook removal would require
     * a Plugin.php change.
     *
     * Note: clearAllRecipients() was the original mechanism to cancel PHPMailer
     * after an API send, but it caused PHPMailer to throw a no-recipients exception,
     * making wp_mail() return false even on successful delivery. The deferral path
     * was removed in favour of short-circuiting pre_wp_mail with true directly.
     */
    public function handle_phpmailer_init($phpmailer): void
    {
        if ($this->pending_phpmailer_send === null) {
            return;
        }

        $email_data = $this->pending_phpmailer_send;
        $this->pending_phpmailer_send = null;

        // Pull attachments that third-party plugins added to PHPMailer.
        // getAttachments() returns an array of arrays; index 0 is the file path.
        $phpmailer_attachments = [];
        foreach ($phpmailer->getAttachments() as $attachment) {
            if (!empty($attachment[0])) {
                $phpmailer_attachments[] = $attachment[0];
            }
        }

        if (!empty($phpmailer_attachments)) {
            $email_data['attachments'] = $phpmailer_attachments;
            $this->logger->info('Attachments captured from PHPMailer', [
                'count'   => \count($phpmailer_attachments),
                'files'   => $phpmailer_attachments,
                'subject' => $email_data['subject'],
            ]);
        }

        $result = $this->api_client->send_email($email_data);

        if (is_wp_error($result)) {
            $this->fallback_handler->record_failure($result->get_error_code());
            $this->logger->error('Email service API failed (phpmailer_init path)', [
                'provider'   => $this->api_client->get_provider_name(),
                'error'      => $result->get_error_message(),
                'to'         => $email_data['to'],
                'from_email' => $email_data['from_email'],
                'subject'    => $email_data['subject'],
            ]);
            // Let PHPMailer proceed as fallback — do not clear recipients.
            return;
        }

        $this->fallback_handler->reset_failures();
        $this->store_email_tracking($result['email_id'] ?? null, $email_data);
        do_action('dpemail_email_sent', $result, $email_data, []);

        // Cancel PHPMailer send — our API already delivered the message.
        $phpmailer->clearAllRecipients();
        $this->logger->info('PHPMailer recipients cleared after API send', [
            'to'      => $email_data['to'],
            'subject' => $email_data['subject'],
        ]);
    }

    /**
     * @deprecated kept for any external code that hooked `dpemail_configure_phpmailer`.
     */
    public function configure_phpmailer($phpmailer): void
    {
        do_action('dpemail_configure_phpmailer', $phpmailer);
    }

    private function transform_wp_mail_args(array $atts): array
    {
        // Collect all recipients from array or comma-separated string
        $raw_to = $atts['to'];
        if (\is_array($raw_to)) {
            $to_addresses = array_map('trim', $raw_to);
        } else {
            $to_addresses = array_map('trim', explode(',', (string) $raw_to));
        }
        $to_addresses = array_values(array_filter($to_addresses, 'is_email'));
        $to = implode(', ', $to_addresses);
        $headers = $atts['headers'] ?? [];

        $settings = get_option('dpemail_wp_settings', []);
        $configured_from_email = $settings['default_from_email'] ?? '';
        $configured_from_name = $settings['default_from_name'] ?? '';
        $force_from = !empty($settings['force_from']);

        if ($force_from && is_email($configured_from_email)) {
            // Override whatever the caller set — used when upstream plugins
            // set a From header on a domain that Maileroo won't accept.
            $from_email = $configured_from_email;
            $from_name = $configured_from_name ?: get_bloginfo('name');
        } else {
            $from_email = $this->extract_from_email($headers);
            $from_name = $this->extract_from_name($headers);

            if (empty($from_email)) {
                $from_email = $configured_from_email ?: get_option('admin_email');
            }
            if (empty($from_name)) {
                $from_name = $configured_from_name ?: get_bloginfo('name');
            }
        }

        return [
            'to' => $to,
            'subject' => $atts['subject'],
            'message' => $atts['message'],
            'from_email' => $from_email,
            'from_name' => $from_name,
            'headers' => $headers,
            'attachments' => $atts['attachments'] ?? [],
        ];
    }

    private function extract_from_email($headers): string
    {
        if (empty($headers)) {
            return '';
        }
        if (\is_string($headers)) {
            $headers = explode("\n", str_replace("\r\n", "\n", $headers));
        }

        foreach ($headers as $header) {
            if (\is_string($header) && stripos($header, 'From:') === 0) {
                // Extract email from "From: Name <email@example.com>" format
                if (preg_match('/<([^>]+)>/', $header, $matches)) {
                    return trim($matches[1]);
                }
                // Extract email from "From: email@example.com" format
                if (preg_match('/From:\s*([^\s<]+)/', $header, $matches)) {
                    return trim($matches[1]);
                }
            }
        }

        return '';
    }

    private function extract_from_name($headers): string
    {
        if (empty($headers)) {
            return '';
        }
        if (\is_string($headers)) {
            $headers = explode("\n", str_replace("\r\n", "\n", $headers));
        }

        foreach ($headers as $header) {
            // Extract name from "From: Name <email@example.com>" format
            if (\is_string($header) && stripos($header, 'From:') === 0 && preg_match('/From:\s*([^<]+)</', $header, $matches)) {
                return trim($matches[1]);
            }
        }

        return '';
    }

    private function validate_email_data($email_data): bool
    {
        // Check required fields
        $required_fields = ['to', 'subject', 'message', 'from_email'];

        foreach ($required_fields as $field) {
            if (empty($email_data[$field])) {
                $this->logger->warning('Missing required email field', ['field' => $field]);
                return false;
            }
        }

        // Validate email addresses - support comma-separated multiple recipients
        $to_list = array_map('trim', explode(',', (string) $email_data['to']));
        $valid_recipients = array_filter($to_list, 'is_email');
        if (empty($valid_recipients)) {
            $this->logger->warning('Invalid recipient email', ['to' => $email_data['to']]);
            return false;
        }

        if (!is_email($email_data['from_email'])) {
            $this->logger->warning('Invalid sender email', ['from_email' => $email_data['from_email']]);
            return false;
        }

        return true;
    }

    private function store_email_tracking($email_id, array $email_data): void
    {
        if (empty($email_id)) {
            return;
        }

        global $wpdb;

        $table_name = TableResolver::get('events');

        $result = $wpdb->insert(
            $table_name,
            [
                'email_id' => sanitize_text_field($email_id),
                'event_type' => 'sent',
                'event_data' => wp_json_encode([
                    'from_email' => $email_data['from_email'],
                    'from_name' => $email_data['from_name'],
                    'headers' => $email_data['headers'],
                ]),
                'recipient' => sanitize_text_field($email_data['to']),
                'subject' => sanitize_text_field($email_data['subject']),
                'created_at' => current_time('mysql'),
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s'],
        );

        if ($result === false) {
            $this->logger->error('Failed to store email tracking data', [
                'email_id' => $email_id,
                'db_error' => $wpdb->last_error,
            ]);
        } else {
            $this->logger->debug('Email tracking data stored', ['email_id' => $email_id]);
        }
    }

    /**
     * Get email statistics from local database
     */
    public function get_email_stats($days = 7)
    {
        global $wpdb;

        $table_name = TableResolver::get('events');

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    event_type,
                    COUNT(*) as count,
                    DATE(created_at) as date
                FROM $table_name
                WHERE created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)
                GROUP BY event_type, DATE(created_at)
                ORDER BY date DESC, event_type",
                $days,
            ),
        );
    }

    /**
     * Test the transport system
     */
    public function test_transport(): array
    {
        $test_email_data = [
            'to' => get_option('admin_email'),
            'subject' => 'Dpemail WP Transport Test',
            'message' => '<p>This is a test email from the Dpemail WordPress plugin transport system.</p>',
            'from_email' => get_option('admin_email'),
            'from_name' => get_bloginfo('name'),
            'headers' => [],
            'attachments' => [],
        ];

        $result = $this->api_client->send_email($test_email_data);

        if (is_wp_error($result)) {
            return [
                'success' => false,
                'message' => 'Transport test failed: ' . $result->get_error_message(),
                'error_code' => $result->get_error_code(),
            ];
        }

        return [
            'success' => true,
            'message' => 'Transport test successful',
            'email_id' => $result['email_id'] ?? 'unknown',
        ];
    }
}
