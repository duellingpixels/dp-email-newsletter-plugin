<?php

declare(strict_types=1);

namespace DpemailWP\Forms;

use DpemailWP\Api\TurnstileVerifier;
use DpemailWP\Api\ZeruhClient;
use DpemailWP\Database\ContactSubmissions;
use DpemailWP\Subscriber\Manager;
use DpemailWP\Utils\Logger;

/**
 * Contact Form Handler
 *
 * Handles contact form submissions with email verification,
 * spam protection, and subscriber integration.
 *
 * @since 3.0.0
 */
class ContactForm
{
    /**
     * Zeruh client
     */
    private \DpemailWP\Api\ZeruhClient $zeruh_client;

    /**
     * Turnstile verifier
     */
    private \DpemailWP\Api\TurnstileVerifier $turnstile;

    /**
     * Contact submissions DB helper
     */
    private \DpemailWP\Database\ContactSubmissions $submissions_db;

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
        $this->submissions_db = new ContactSubmissions();
        $this->subscriber_manager = new Manager();
        $this->logger = new Logger();

        // Register AJAX handlers
        add_action('wp_ajax_dpemail_contact_form', $this->handle_submission(...));
        add_action('wp_ajax_nopriv_dpemail_contact_form', $this->handle_submission(...));

        // Async notification handler (fired via wp-cron after the HTTP response is returned)
        add_action('dpemail_send_contact_notifications', $this->process_scheduled_notifications(...), 10, 2);

        // Register shortcode
        add_shortcode('dpemail_contact_form', $this->render_shortcode(...));

        // Front-end assets are enqueued at render time (see render_form ->
        // enqueue_frontend_assets), so the form's submit script loads wherever
        // it actually renders — including widget areas and FSE template parts —
        // not only when the block/shortcode sits in $post->post_content.
    }

    /**
     * Handle AJAX form submission
     */
    public function handle_submission(): void
    {
        try {
            // Verify nonce
            if (!check_ajax_referer('dpemail_contact_form', 'nonce', false)) {
                wp_send_json_error([
                    'message' => __('Security check failed. Please refresh the page and try again.', 'dp-email-newsletter'),
                ]);
            }

            // Per-IP rate limit (see RateLimiter; adjust with the dpemail_form_rate_limit filter)
            if (!RateLimiter::allow('contact')) {
                wp_send_json_error([
                    'message' => RateLimiter::message(),
                ]);
            }

            // Load block attributes early so server-side config drives all subsequent checks.
            // dpemail_block_id is only a selector key into the trusted server-side post
            // content — recipients themselves are read from that content, never from POST.
            $block_post_id = isset($_POST['dpemail_block_post_id']) ? \absint($_POST['dpemail_block_post_id']) : 0;
            $block_id      = isset($_POST['dpemail_block_id']) ? sanitize_text_field(wp_unslash($_POST['dpemail_block_id'])) : '';
            $block_attrs   = $block_post_id ? $this->get_block_attributes_from_post($block_post_id, $block_id) : null;
            $webhook_url   = $block_attrs['webhookUrl'] ?? '';

            // Verify Turnstile using server-side block attribute — client field is ignored
            $turnstile_enabled = $block_attrs['enableTurnstile'] ?? true;
            if ($this->turnstile->is_configured() && $turnstile_enabled) {
                $turnstile_token = isset($_POST['cf-turnstile-response']) ? sanitize_text_field(wp_unslash($_POST['cf-turnstile-response'])) : '';
                $remote_ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : null;

                $turnstile_result = $this->turnstile->verify_token($turnstile_token, $remote_ip);

                if (!$turnstile_result['success']) {
                    $this->logger->warning('Turnstile verification failed for contact form', [
                        'error_codes' => $turnstile_result['error_codes'] ?? [],
                    ]);

                    wp_send_json_error([
                        'message' => __('Spam protection check failed. Please try again.', 'dp-email-newsletter'),
                    ]);
                }
            }

            // Prefer schema embedded in form over DB lookup (works even when get_the_ID() returns 0).
            // The embedded schema is used only when its signature matches, so a visitor cannot
            // add or rename fields. Without a valid signature the saved block fields are used.
            $block_fields   = null;
            $posted_schema  = isset($_POST['dpemail_cf_schema']) ? (string) wp_unslash($_POST['dpemail_cf_schema']) : '';
            $posted_sig     = isset($_POST['dpemail_cf_schema_sig']) ? sanitize_text_field(wp_unslash((string) $_POST['dpemail_cf_schema_sig'])) : '';
            if ($posted_schema !== '' && SignedConfig::verify('contact_schema', $posted_schema, $posted_sig)) {
                $raw_schema = json_decode($posted_schema, true);
                if (\is_array($raw_schema)) {
                    $allowed_types = ['text', 'email', 'tel', 'textarea', 'select', 'number', 'url', 'checkbox', 'checkbox_group', 'date', 'hidden', 'note'];
                    $validated = array_values(array_filter($raw_schema, fn($f) => preg_match('/^[a-z0-9_]+$/', $f['name'] ?? '') && \in_array($f['type'] ?? 'text', $allowed_types, true)));
                    if (!empty($validated)) {
                        $block_fields = array_map(fn($f) => array_merge(['kind' => 'custom'], $f), $validated);
                    }
                }
            } elseif ($block_attrs !== null) {
                $block_fields = $block_attrs['fields'] ?? null;
            }

            // Sanitize and validate input
            $data = $this->sanitize_form_data($_POST, $block_fields);
            $fields_config = ($block_attrs['fields'] ?? null) ?: $block_fields;
            $validation = $this->validate_form_data($data, $fields_config);

            if (!$validation['valid']) {
                wp_send_json_error([
                    'message' => __('Please correct the errors in the form.', 'dp-email-newsletter'),
                    'errors' => $validation['errors'],
                ]);
            }

            // Verify email with Zeruh if configured
            $email_verification = null;
            $verification_settings = get_option('dpemail_verification_settings', []);

            $this->logger->info('Contact form verification settings', [
                'settings' => $verification_settings,
                'verify_contact_form' => !empty($verification_settings['verify_contact_form']),
            ]);

            if (!empty($verification_settings['verify_contact_form'])) {
                $this->logger->info('Verifying email for contact form', ['email' => $data['email']]);
                $email_verification = $this->zeruh_client->verify_email($data['email']);
                $parsed_verification = $this->zeruh_client->parse_verification_result($email_verification);

                $this->logger->info('Contact form email verification result', [
                    'email' => $data['email'],
                    'status' => $parsed_verification['status'],
                    'is_valid' => $parsed_verification['is_valid'],
                ]);

                // Track email verification with WP-Tao
                $this->track_email_verification($data['email'], $parsed_verification);

                // Block obviously invalid emails
                if ($parsed_verification['status'] === 'undeliverable') {
                    $this->logger->warning('Blocked contact form submission with undeliverable email', [
                        'email' => $data['email'],
                        'verification_status' => $parsed_verification['status'],
                    ]);

                    wp_send_json_error([
                        'message' => __('The email address appears to be invalid. Please check and try again.', 'dp-email-newsletter'),
                    ]);
                }
            }

            // Create/update subscriber if opted in
            $subscriber_id = null;
            if ($data['subscribe_to_newsletter']) {
                $subscriber_id = $this->subscriber_manager->create_or_update_subscriber($data['email'], [
                    'first_name' => $data['first_name'],
                    'last_name' => $data['last_name'],
                    'phone' => $data['phone'],
                    'source' => 'contact_form',
                    'consent_method' => 'contact_form_opt_in',
                    'status' => 'active',
                ]);
            }

            // Prepare submission data
            $submission_data = [
                'subscriber_id' => $subscriber_id,
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'email' => $data['email'],
                'phone' => $data['phone'],
                'company' => $data['company'],
                'subject' => $data['subject'],
                'message' => $data['message'],
                'custom_fields' => $data['custom_fields'] ?? null,
                'subscribed_to_newsletter' => $data['subscribe_to_newsletter'],
                'email_verified' => $email_verification ? ($parsed_verification['is_valid'] ?? 0) : 0,
                'email_verification_status' => $email_verification ? ($parsed_verification['status'] ?? 'not_verified') : 'not_verified',
                'email_verification_result' => $email_verification ? json_encode($parsed_verification) : null,
                'ip_address' => isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '',
                'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '',
                'source_url' => isset($_POST['source_url']) ? esc_url_raw(wp_unslash($_POST['source_url'])) : '',
                'referrer' => $this->resolve_referrer(
                    isset($_POST['page_referrer']) ? (string) wp_unslash($_POST['page_referrer']) : '',
                    isset($_SERVER['HTTP_REFERER']) ? (string) wp_unslash($_SERVER['HTTP_REFERER']) : ''
                ),
                'status' => 'unread',
            ];

            // Save contact submission
            // Use the trusted saved block configuration already validated above.
            // Direct database callers and legacy forms retain their original requirements.
            $required_submission_fields = null;
            if ($block_attrs !== null && !empty($block_attrs['fields'])) {
                $required_submission_fields = ['email'];
                foreach ($block_attrs['fields'] as $field) {
                    if (($field['kind'] ?? '') === 'built_in' && !empty($field['enabled']) && !empty($field['required'])) {
                        $required_submission_fields[] = $field['name'];
                    }
                }
            }
            $submission_id = $this->submissions_db->create_submission($submission_data, $required_submission_fields);

            if (!$submission_id) {
                $this->logger->error('Failed to create contact submission', [
                    'email' => $data['email'],
                ]);

                wp_send_json_error([
                    'message' => __('An error occurred while processing your submission. Please try again.', 'dp-email-newsletter'),
                ]);
            }

            // Where the enquiry came from, for the notification email and the webhook: the tag a button put
            // on its link (/contact/?enquiry=sydney-banner) and the page the visitor was on before the form.
            $data['source_url']     = $submission_data['source_url'];
            $data['referrer']       = $submission_data['referrer'];
            $data['enquiry_source'] = $this->resolve_enquiry_source($submission_data['source_url']);

            // Track with WP-Tao
            $this->track_submission_event($data, $submission_id);

            // Resolve per-block notification recipients from trusted block attrs.
            $notify_raw = (string) ($block_attrs['notificationEmails'] ?? '');
            $data['notification_recipients'] = $this->parse_recipient_emails($notify_raw);
            if ($notify_raw !== '' && $data['notification_recipients'] === []) {
                $this->logger->warning('Contact form notificationEmails produced no valid recipients; using default', [
                    'submission_id' => $submission_id,
                    'raw'           => $notify_raw,
                ]);
            }

            // Send notifications + webhook AFTER the response is flushed to the
            // client (see run_after_response). The submission row is already
            // saved above, so deferring is safe — and a slow mail API or webhook
            // can no longer hold the request open and cause an intermittent
            // ERR_CONNECTION_CLOSED. WP-Cron is unreliable on managed hosts, so
            // the work still runs in THIS request, just after the response.
            $safe_webhook_url = !empty($webhook_url) ? esc_url_raw($webhook_url) : '';
            $webhook_payload  = [
                'submission_id'            => $submission_id,
                'first_name'               => $data['first_name'],
                'last_name'                => $data['last_name'],
                'email'                    => $data['email'],
                'phone'                    => $data['phone'],
                'company'                  => $data['company'],
                'subject'                  => $data['subject'],
                'message'                  => $data['message'],
                'custom_fields'            => $data['custom_fields'] ?? null,
                'subscribed_to_newsletter' => $data['subscribe_to_newsletter'],
                'source_url'               => $submission_data['source_url'],
                'referrer'                 => $submission_data['referrer'],
                'enquiry_source'           => $data['enquiry_source'],
                'submitted_at'             => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            ];

            $this->run_after_response(function () use ($submission_id, $data, $safe_webhook_url, $webhook_payload) {
                $this->process_scheduled_notifications($submission_id, $data);

                if ($safe_webhook_url && \in_array(wp_parse_url($safe_webhook_url, PHP_URL_SCHEME), ['http', 'https'], true)) {
                    $this->dispatch_webhook($safe_webhook_url, $webhook_payload);
                }
            });

            $this->logger->info('Contact form submission successful', [
                'submission_id' => $submission_id,
                'email' => $data['email'],
                'subject' => $data['subject'],
            ]);

            $success_message = !empty($block_attrs['successMessage'])
                ? $block_attrs['successMessage']
                : __('Thank you for your message! We will get back to you shortly.', 'dp-email-newsletter');

            wp_send_json_success([
                'message' => $success_message,
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Contact form submission exception', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            wp_send_json_error([
                'message' => __('An unexpected error occurred. Please try again.', 'dp-email-newsletter'),
            ]);
        } catch (\Error $e) {
            $this->logger->error('Contact form submission fatal error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            wp_send_json_error([
                'message' => __('An unexpected error occurred. Please try again.', 'dp-email-newsletter'),
            ]);
        }
    }

    /**
     * Run a callback AFTER the HTTP response has been flushed to the client.
     *
     * On php-fpm, fastcgi_finish_request() returns the buffered response and
     * closes the client connection while PHP keeps executing, so slow work (the
     * mail API, a webhook) can't hold the request open or reset the connection.
     * Falls back to a plain shutdown callback when fastcgi_finish_request is
     * unavailable (e.g. CLI / non-fpm), preserving the previous behaviour.
     *
     * Registered per-request from handle_submission, so it only fires for this
     * submission's shutdown.
     */
    private function run_after_response(callable $callback): void
    {
        add_action('shutdown', function () use ($callback) {
            if (\function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }

            try {
                $callback();
            } catch (\Throwable $e) {
                $this->logger->error('Deferred contact notification failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    /**
     * Get custom fields defined via filter
     *
     * @return array
     */
    private function get_custom_fields()
    {
        return apply_filters('dpemail_contact_form_fields', []);
    }

    /**
     * Sanitize form data
     */
    private function sanitize_form_data(array $post_data, ?array $block_fields = null): array
    {
        // Build full phone number with country dial code
        $phone_raw = sanitize_text_field($post_data['phone'] ?? '');
        $phone_country = sanitize_text_field($post_data['phone_country'] ?? '');
        $phone_full = '';
        if (!empty($phone_raw)) {
            $phone_digits = preg_replace('/\D/', '', $phone_raw);
            $country_codes = $this->get_country_codes();
            $dial_code = $country_codes[$phone_country]['dial'] ?? '';
            if (isset($country_codes[$phone_country]['pattern'])) {
                $phone_digits = self::national_phone_digits($phone_digits, $country_codes[$phone_country]['pattern']);
            }
            $phone_full = $dial_code ? ($dial_code . ' ' . $phone_digits) : $phone_raw;
        }

        $data = [
            'first_name' => sanitize_text_field($post_data['first_name'] ?? ''),
            'last_name' => sanitize_text_field($post_data['last_name'] ?? ''),
            'email' => sanitize_email($post_data['email'] ?? ''),
            'phone' => $phone_full,
            'phone_raw' => $phone_raw,
            'phone_country' => $phone_country,
            'company' => sanitize_text_field($post_data['company'] ?? ''),
            'subject' => sanitize_text_field($post_data['subject'] ?? ''),
            'message' => wp_kses_post($post_data['message'] ?? ''),
            'subscribe_to_newsletter' => !empty($post_data['subscribe_to_newsletter']),
        ];

        // Sanitize custom fields — block path provides fields directly, shortcode uses filter
        $custom_fields = $block_fields !== null
            ? array_filter($block_fields, fn($f) => ($f['kind'] ?? '') === 'custom')
            : $this->get_custom_fields();
        if (!empty($custom_fields)) {
            $data['custom_fields'] = [];
            foreach ($custom_fields as $field) {
                $name = $field['name'] ?? '';
                if (empty($name)) {
                    continue;
                }

                $raw = $post_data['custom_' . $name] ?? '';
                $type = $field['type'] ?? 'text';

                if ($type === 'note') {
                    continue; // display-only content, nothing is submitted
                }

                if (\is_array($raw) && $type !== 'checkbox_group') {
                    $raw = '';
                }

                $value = match ($type) {
                    'email' => sanitize_email($raw),
                    'textarea' => wp_kses_post($raw),
                    'number' => is_numeric($raw) ? \floatval($raw) : '',
                    'checkbox' => empty($raw) ? 0 : 1,
                    'checkbox_group' => implode(', ', array_filter(array_map('sanitize_text_field', \is_array($raw) ? $raw : [$raw]))),
                    default => sanitize_text_field($raw),
                };

                $data['custom_fields'][$name] = [
                    'label' => $field['label'] ?? $name,
                    'type'  => $type,
                    'value' => $value,
                ];
            }
        }

        return $data;
    }

    /**
     * Validate form data
     */
    private function validate_form_data($data, ?array $fields_config = null): array
    {
        $errors = [];

        // With a field config (block forms), a built-in is only required when
        // the form actually includes it with required=true — forms without a
        // message field (or with it optional) must not fail on it. Without a
        // config (legacy shortcode forms) keep the historical defaults.
        $is_required = static function (string $name, bool $default) use ($fields_config): bool {
            if ($fields_config === null) {
                return $default;
            }
            foreach ($fields_config as $f) {
                if (($f['name'] ?? '') === $name) {
                    return !empty($f['required']) && (!isset($f['enabled']) || !empty($f['enabled']));
                }
            }
            return false;
        };

        // Required fields
        if ($is_required('first_name', true) && empty($data['first_name'])) {
            $errors['first_name'] = __('First name is required', 'dp-email-newsletter');
        }

        if ($is_required('last_name', true) && empty($data['last_name'])) {
            $errors['last_name'] = __('Last name is required', 'dp-email-newsletter');
        }

        if (empty($data['email'])) {
            $errors['email'] = __('Email address is required', 'dp-email-newsletter');
        } elseif (!is_email($data['email'])) {
            $errors['email'] = __('Please enter a valid email address', 'dp-email-newsletter');
        }

        if ($is_required('message', true) && empty($data['message'])) {
            $errors['message'] = __('Message is required', 'dp-email-newsletter');
        }

        // Phone format validation
        if (!empty($data['phone_raw'])) {
            $phone_digits = preg_replace('/\D/', '', (string) $data['phone_raw']);
            $country = $data['phone_country'] ?? '';
            $country_codes = $this->get_country_codes();

            if (!empty($country) && isset($country_codes[$country]['pattern'])) {
                $national_digits = self::national_phone_digits($phone_digits, $country_codes[$country]['pattern']);
                if (!preg_match($country_codes[$country]['pattern'], $national_digits)) {
                    $errors['phone'] = \sprintf(
                        __('Please enter a valid phone number for %s', 'dp-email-newsletter'),
                        $country,
                    );
                }
            } elseif (\strlen($phone_digits) < 7 || \strlen($phone_digits) > 15) {
                $errors['phone'] = __('Please enter a valid phone number', 'dp-email-newsletter');
            }
        }

        if ($is_required('company', false) && empty($data['company'])) {
            $errors['company'] = __('Business name is required', 'dp-email-newsletter');
        }

        // Validate saved block requirements, including a missing custom-field payload.
        {
            $custom_fields = $fields_config !== null
                ? array_filter($fields_config, fn($f) => ($f['kind'] ?? '') === 'custom' && (!isset($f['enabled']) || !empty($f['enabled'])))
                : $this->get_custom_fields();
            foreach ($custom_fields as $field) {
                $name = $field['name'] ?? '';
                if (empty($name) || empty($field['required'])) {
                    continue;
                }

                $value = $data['custom_fields'][$name]['value'] ?? '';
                if ($value === '' || $value === null) {
                    $label = $field['label'] ?? $name;
                    $errors['custom_' . $name] = \sprintf(__('%s is required', 'dp-email-newsletter'), $label);
                }
            }
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
        ];
    }

    /**
     * Build the shared email header HTML for transactional emails (notification, auto-responder).
     * Reads from global plugin settings for type, logo, colours — same source as the newsletter header block.
     */
    private function build_transactional_header(): string
    {
        return \DpemailWP\Utils\EmailTemplate::transactional_header();
    }

    private function build_transactional_footer(): string
    {
        return \DpemailWP\Utils\EmailTemplate::transactional_footer();
    }

    /**
     * The tag a button put on its link to the form page, e.g. "sydney-banner" from
     * /contact/?enquiry=sydney-banner. Lower case letters, digits and hyphens only, at most 60 characters.
     * Empty when the address carries no tag.
     */
    private function resolve_enquiry_source(string $source_url): string
    {
        $query = (string) parse_url($source_url, PHP_URL_QUERY);
        if ($query === '') {
            return '';
        }
        parse_str($query, $params);
        $tag = isset($params['enquiry']) && \is_string($params['enquiry']) ? $params['enquiry'] : '';

        return substr((string) preg_replace('/[^a-z0-9-]/', '', strtolower($tag)), 0, 60);
    }

    /**
     * The page the visitor was on before the form page.
     *
     * The form posts it (page_referrer, read from the browser by contact-form.js). The request's own
     * Referer header is only the form page itself, so it is the fallback. The query string and fragment
     * are dropped from the posted address, so nothing a visitor typed into a search or a prefilled link
     * is stored.
     */
    private function resolve_referrer(string $posted, string $header): string
    {
        $posted = trim($posted);
        if (preg_match('#^https?://#i', $posted) === 1) {
            $parts = parse_url($posted);
            if (\is_array($parts) && !empty($parts['host'])) {
                $clean = strtolower((string) $parts['scheme']) . '://' . $parts['host']
                    . (isset($parts['port']) ? ':' . $parts['port'] : '')
                    . ($parts['path'] ?? '/');

                return esc_url_raw(substr($clean, 0, 500));
            }
        }

        return $header === '' ? '' : esc_url_raw($header);
    }

    /**
     * Rows for the notification email saying where the enquiry came from: the tag on the button's link,
     * and the page before the form. The page row is left out when it is just the form page again.
     */
    private function build_source_email_rows(array $data): string
    {
        $row  = '<tr><td style="padding:10px;border-bottom:1px solid #e9ecef;font-weight:600;">%s</td><td style="padding:10px;border-bottom:1px solid #e9ecef;">%s</td></tr>';
        $rows = '';

        $tag = (string) ($data['enquiry_source'] ?? '');
        if ($tag !== '') {
            $rows .= \sprintf($row, 'Enquiry source:', esc_html($tag));
        }

        $path     = static fn (string $url): string => rtrim((string) strtok($url, '?#'), '/');
        $referrer = (string) ($data['referrer'] ?? '');
        if ($referrer !== '' && $path($referrer) !== $path((string) ($data['source_url'] ?? ''))) {
            $rows .= \sprintf($row, 'Came from page:', \sprintf('<a href="%s" style="color:#0073aa;">%s</a>', esc_url($referrer), esc_html($referrer)));
        }

        return $rows;
    }

    /**
     * Load an email template, with theme-override support.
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
            \get_stylesheet_directory() . '/dp-email-newsletter/emails/' . $filename,
            \get_template_directory()   . '/dp-email-newsletter/emails/' . $filename,
            DPEMAIL_WP_PATH . 'templates/emails/' . $filename,
        ];

        $html = '';
        foreach ($paths as $path) {
            if (\file_exists($path)) {
                $html = (string) \file_get_contents($path);
                break;
            }
        }

        if ($html === '') {
            return '';
        }

        $search  = \array_map(fn($k) => '{{' . $k . '}}', \array_keys($vars));
        $replace = \array_values($vars);

        return \str_replace($search, $replace, $html);
    }

    /**
     * WP-cron callback: send admin notification + auto-responder outside the HTTP request.
     */
    public function process_scheduled_notifications(int $submission_id, array $data): void
    {
        $this->send_admin_notification($submission_id, $data);
        $this->send_auto_responder($data);
    }

    /**
     * Choose the admin-notification recipient(s): non-empty per-block recipients
     * replace the default; otherwise the configured admin_notification_email,
     * then the admin_email fallback. Uses !empty() so a present-but-blank
     * setting does not suppress the fallback.
     *
     * @param array<int,string>  $recipients per-block, already validated
     * @param array<string,mixed> $settings   dpemail_contact_form_settings
     * @return string|array<int,string>
     */
    private function resolve_notification_recipient(array $recipients, array $settings, string $admin_email_fallback): string|array
    {
        if (!empty($recipients)) {
            return $recipients;
        }

        return !empty($settings['admin_notification_email'])
            ? $settings['admin_notification_email']
            : $admin_email_fallback;
    }

    /**
     * Parse a comma-separated recipient string into a validated, de-duplicated
     * list of email addresses. Validates the trimmed raw value before sanitizing
     * so malformed input cannot be reshaped into a different valid address.
     *
     * @return array<int,string>
     */
    private function parse_recipient_emails(string $raw): array
    {
        $emails = [];
        foreach (explode(',', $raw) as $part) {
            $email = trim($part);
            if ($email !== '' && is_email($email)) {
                $emails[] = sanitize_email($email);
            }
        }

        return array_values(array_unique($emails));
    }

    /**
     * Send admin notification
     */
    private function send_admin_notification($submission_id, $data): void
    {
        $settings    = get_option('dpemail_contact_form_settings', []);
        $admin_email = $this->resolve_notification_recipient(
            $data['notification_recipients'] ?? [],
            $settings,
            (string) get_option('admin_email')
        );
        $from_name   = !empty($settings['from_name']) ? $settings['from_name'] : get_bloginfo('name');

        $global_settings = get_option('dpemail_wp_settings', []);
        $from_email = !empty($global_settings['default_from_email']) ? $global_settings['default_from_email'] : get_option('admin_email');

        $site_name = get_bloginfo('name');
        $site_url = home_url();

        $subject = \sprintf('[%s] New Contact Form Submission: %s', $site_name, $data['subject'] ?: 'General Inquiry');

        $phone_row   = empty($data['phone'])   ? '' : \sprintf(
            '<tr><td style="padding:10px;border-bottom:1px solid #e9ecef;font-weight:600;width:30%%;">Phone:</td><td style="padding:10px;border-bottom:1px solid #e9ecef;">%s</td></tr>',
            esc_html($data['phone'])
        );
        $company_row = empty($data['company']) ? '' : \sprintf(
            '<tr><td style="padding:10px;border-bottom:1px solid #e9ecef;font-weight:600;">Company:</td><td style="padding:10px;border-bottom:1px solid #e9ecef;">%s</td></tr>',
            esc_html($data['company'])
        );

        $message = $this->load_email_template('contact-notification', [
            'header'             => $this->build_transactional_header(),
            'footer'             => $this->build_transactional_footer(),
            'site_name'          => esc_html($site_name),
            'first_name'         => esc_html($data['first_name']),
            'last_name'          => esc_html($data['last_name']),
            'email'              => esc_html($data['email']),
            'email_attr'         => esc_attr($data['email']),
            'phone_row'          => $phone_row,
            'company_row'        => $company_row,
            'custom_fields_rows' => $this->build_custom_fields_email_rows($data),
            'source_rows'        => $this->build_source_email_rows($data),
            'subject'            => esc_html($data['subject'] ?: 'General Inquiry'),
            'subscribed'         => $data['subscribe_to_newsletter'] ? '<strong style="color:#28a745;">Yes</strong>' : 'No',
            'message'            => wpautop($data['message']),
            'site_url'           => esc_url($site_url),
            'submission_id'      => (string) (int) $submission_id,
        ]);

        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            \sprintf('From: %s <%s>', $from_name, $from_email),
            \sprintf('Reply-To: %s <%s>', $data['first_name'] . ' ' . $data['last_name'], $data['email']),
        ];

        wp_mail($admin_email, $subject, $message, $headers);

        $this->logger->info('Admin notification sent', [
            'admin_email' => \is_array($admin_email) ? implode(', ', $admin_email) : $admin_email,
            'submission_id' => $submission_id,
        ]);
    }

    /**
     * Send the auto-responder: a fixed acknowledgement to the address the visitor entered.
     *
     * The email carries only text the site owner controls (the configured
     * acknowledgement message, the site name and the shared header and footer).
     * Nothing the visitor typed (name, subject, message) is included, so the form
     * cannot be used to send chosen content to a third party's address.
     */
    private function send_auto_responder(array $data): void
    {
        $settings = get_option('dpemail_contact_form_settings', []);

        if (empty($settings['auto_responder_enabled'])) {
            return;
        }

        $site_name = get_bloginfo('name');
        $from_name = !empty($settings['from_name']) ? $settings['from_name'] : $site_name;

        $global_settings = get_option('dpemail_wp_settings', []);
        $from_email = !empty($global_settings['default_from_email']) ? $global_settings['default_from_email'] : get_option('admin_email');
        $auto_responder_message = $settings['auto_responder_message'] ?? 'Thanks for contacting us, we will be in contact with you shortly.';

        $subject = \sprintf('Thank you for contacting %s', $site_name);

        $message = $this->load_email_template('contact-autoresponder', [
            'header'                 => $this->build_transactional_header(),
            'footer'                 => $this->build_transactional_footer(),
            'auto_responder_message' => wpautop($auto_responder_message),
            'site_name'              => esc_html($site_name),
            // Visitor-supplied values are deliberately blank. The tokens stay defined so a
            // theme's older copy of this template prints nothing in their place.
            'first_name'             => '',
            'subject'                => '',
            'message'                => '',
            'site_url'               => esc_url(home_url()),
        ]);

        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            \sprintf('From: %s <%s>', $from_name, $from_email),
        ];

        wp_mail($data['email'], $subject, $message, $headers);

        $this->logger->info('Auto-responder sent', [
            'email' => $data['email'],
        ]);
    }

    /**
     * Build custom fields rows for admin notification email
     */
    private function build_custom_fields_email_rows($data): string
    {
        if (empty($data['custom_fields'])) {
            return '';
        }

        $rows = '';
        foreach ($data['custom_fields'] as $field) {
            $label = esc_html($field['label'] ?? '');
            $type  = $field['type']  ?? '';
            $value = $field['value'] ?? '';
            if (($value === '' || $value === null) && $type !== 'hidden') {
                continue;
            }

            if ($value === 1 || $value === '1') {
                $display = 'Yes';
            } elseif ($value === 0 || $value === '0') {
                $display = 'No';
            } elseif ($value === '' || $value === null) {
                $display = '—';
            } else {
                $display = esc_html($value);
            }

            $rows .= \sprintf(
                '<tr><td style="padding: 10px; border-bottom: 1px solid #e9ecef; font-weight: 600;">%s:</td><td style="padding: 10px; border-bottom: 1px solid #e9ecef;">%s</td></tr>',
                $label,
                $display,
            );
        }
        return $rows;
    }

    /**
     * Track submission event with WP-Tao
     */
    private function track_submission_event(array $data, $submission_id): void
    {
        if (!\function_exists('do_action') || !has_action('wptao_track_event')) {
            return;
        }

        do_action('wptao_track_event', 'contact', [
            'title' => 'Contact Form Submitted',
            'value' => $data['email'],
            'category' => 'contact',
            'tags' => ['form_submission', 'contact', $data['subject'] ?: 'general'],
            'meta' => [
                'form_id' => 'contact_form',
                'subject' => $data['subject'],
                'subscribed' => $data['subscribe_to_newsletter'],
                'submission_id' => $submission_id,
            ],
            'user_data' => [
                'email' => $data['email'],
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'phone' => $data['phone'],
                'company' => $data['company'],
            ],
        ]);
    }

    /**
     * Render form via shortcode
     */
    public function render_shortcode($atts): string|false
    {
        $atts = shortcode_atts([
            'title' => __('Contact Us', 'dp-email-newsletter'),
            'show_phone' => 'yes',
            'show_company' => 'yes',
            'show_newsletter_optin' => 'yes',
        ], $atts);

        ob_start();
        $this->render_form($atts);
        return ob_get_clean();
    }

    /**
     * The phone number's format, shown under its label before anyone types, so the rule is known up front.
     */
    private function phone_hint(): string
    {
        return __('7 to 15 digits, for example 0412 345 678.', 'dp-email-newsletter');
    }

    /**
     * Render contact form HTML
     */
    private function render_form(array $atts = [], ?array $fields = null): void
    {
        // Load the submit script + nonce here, at render time, so the form works
        // regardless of where it is placed (page content, widget area, FSE part).
        $this->enqueue_frontend_assets();

        $settings = get_option('dpemail_contact_form_settings', []);
        $subjects = $settings['subject_options'] ?? ['General Inquiry', 'Support', 'Sales', 'Partnership', 'Other'];

        // Track form view with WP-Tao
        $this->track_form_view($atts);

        $button_text = $atts['button_text'] ?? $atts['buttonText'] ?? __('Send Message', 'dp-email-newsletter');

        wp_nonce_field('dpemail_contact_form', 'dpemail_contact_nonce', false);
        $url_prefill_attr = !empty($atts['enableUrlPrefill']) ? ' data-url-prefill="1"' : '';
        ?>
        <div class="dpemail-contact-form-wrapper"<?php echo $url_prefill_attr; ?>>
            <?php /* novalidate: the script checks every field and shows its own errors, each linked to its field and
                     listed at the top. Without it the browser's pop-up stopped the form first and the script never ran. */ ?>
            <form class="dpemail-contact-form" id="dpemail-contact-form" method="post" novalidate>
                <?php if (!empty($atts['title']) && ($atts['showTitle'] ?? true)): ?>
                    <h2 class="dpemail-contact-form-title"><?php echo esc_html($atts['title']); ?></h2>
                <?php endif; ?>

                <div class="dpemail-form-messages" role="status" aria-live="polite" aria-atomic="true"></div>

                <?php if ($fields !== null): ?>
                    <?php $this->render_form_from_fields($fields, $subjects); ?>
                <?php else: ?>
                    <div class="dpemail-form-row dpemail-name-row">
                        <div class="dpemail-form-group dpemail-field-group">
                            <label for="dpemail-first-name" class="dpemail-field-label"><?php _e('First Name', 'dp-email-newsletter'); ?> <span class="required">*</span></label>
                            <input type="text" id="dpemail-first-name" name="first_name" class="dpemail-field-input" autocomplete="given-name" required>
                        </div>

                        <div class="dpemail-form-group dpemail-field-group">
                            <label for="dpemail-last-name" class="dpemail-field-label"><?php _e('Last Name', 'dp-email-newsletter'); ?> <span class="required">*</span></label>
                            <input type="text" id="dpemail-last-name" name="last_name" class="dpemail-field-input" autocomplete="family-name" required>
                        </div>
                    </div>

                    <div class="dpemail-form-group dpemail-field-group">
                        <label for="dpemail-email" class="dpemail-field-label"><?php _e('Email Address', 'dp-email-newsletter'); ?> <span class="required">*</span></label>
                        <input type="email" id="dpemail-email" name="email" class="dpemail-field-input" autocomplete="email" required>
                    </div>

                    <?php if ($atts['show_phone'] === 'yes'): ?>
                        <div class="dpemail-form-group dpemail-field-group">
                            <label for="dpemail-phone" class="dpemail-field-label"><?php _e('Phone Number', 'dp-email-newsletter'); ?></label>
                            <p id="dpemail-phone-hint" class="dpemail-field-hint"><?php echo esc_html($this->phone_hint()); ?></p>
                            <div class="dpemail-phone-row">
                                <select id="dpemail-phone-country" name="phone_country" class="dpemail-field-select dpemail-phone-country" autocomplete="tel-country-code" aria-label="<?php esc_attr_e('Country code', 'dp-email-newsletter'); ?>">
                                    <?php foreach ($this->get_country_codes() as $code => $info): ?>
                                        <option value="<?php echo esc_attr($code); ?>"<?php echo $code === 'AU' ? ' selected' : ''; ?>>
                                            <?php echo esc_html($info['flag'] . ' ' . $code . ' ' . $info['dial']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <input type="tel" id="dpemail-phone" name="phone" class="dpemail-field-input dpemail-phone-input" autocomplete="tel-national" placeholder="<?php esc_attr_e('Phone number', 'dp-email-newsletter'); ?>" aria-describedby="dpemail-phone-hint">
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if ($atts['show_company'] === 'yes'): ?>
                        <div class="dpemail-form-group dpemail-field-group">
                            <label for="dpemail-company" class="dpemail-field-label"><?php _e('Company/Organization', 'dp-email-newsletter'); ?></label>
                            <input type="text" id="dpemail-company" name="company" class="dpemail-field-input" autocomplete="organization">
                        </div>
                    <?php endif; ?>

                    <?php $this->render_custom_fields(); ?>

                    <div class="dpemail-form-group dpemail-field-group">
                        <label for="dpemail-subject" class="dpemail-field-label"><?php _e('Subject', 'dp-email-newsletter'); ?></label>
                        <select id="dpemail-subject" name="subject" class="dpemail-field-select" autocomplete="off">
                            <option value=""><?php _e('Select a subject...', 'dp-email-newsletter'); ?></option>
                            <?php foreach ($subjects as $subject): ?>
                                <option value="<?php echo esc_attr($subject); ?>"><?php echo esc_html($subject); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="dpemail-form-group dpemail-field-group">
                        <label for="dpemail-message" class="dpemail-field-label"><?php _e('Message', 'dp-email-newsletter'); ?> <span class="required">*</span></label>
                        <textarea id="dpemail-message" name="message" rows="6" class="dpemail-field-textarea" autocomplete="off" required></textarea>
                    </div>

                    <?php if ($atts['show_newsletter_optin'] === 'yes'): ?>
                        <div class="dpemail-form-group dpemail-checkbox-group">
                            <input type="checkbox" id="dpemail-subscribe" name="subscribe_to_newsletter" value="1" class="dpemail-checkbox-input" autocomplete="off">
                            <label for="dpemail-subscribe" class="dpemail-checkbox-label">
                                <?php _e('Subscribe to our newsletter', 'dp-email-newsletter'); ?>
                            </label>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if ($this->turnstile->is_configured() && !empty($atts['enableTurnstile'])): ?>
                    <div class="dpemail-form-group dpemail-turnstile-container">
                        <?php echo $this->turnstile->render_widget(['theme' => 'light']); ?>
                    </div>
                <?php endif; ?>

                <div class="dpemail-form-group wp-block-buttons">
                    <button type="submit" class="<?php echo esc_attr($this->get_button_classes()); ?>">
                        <span class="btn-text dpemail-btn-text"><?php echo esc_html($button_text); ?></span>
                        <span class="btn-loading dpemail-btn-loading"><?php _e('Sending...', 'dp-email-newsletter'); ?></span>
                    </button>
                </div>

                <input type="hidden" name="action" value="dpemail_contact_form">
                <input type="hidden" name="nonce" value="<?php echo wp_create_nonce('dpemail_contact_form'); ?>">
                <input type="hidden" name="source_url" value="<?php echo esc_url(get_permalink()); ?>">
                <?php // Filled in by contact-form.js with the page the visitor was on before this one. ?>
                <input type="hidden" name="page_referrer" value="">
                <?php if (!empty($atts['block_post_id'])): ?>
                    <input type="hidden" name="dpemail_block_post_id" value="<?php echo esc_attr((string) $atts['block_post_id']); ?>">
                <?php endif; ?>
                <?php if (!empty($atts['block_id'])): ?>
                    <input type="hidden" name="dpemail_block_id" value="<?php echo esc_attr((string) $atts['block_id']); ?>">
                <?php endif; ?>
                <?php
                if ($fields !== null) {
                    $cf_schema = array_values(array_filter($fields, fn($f) => ($f['kind'] ?? '') === 'custom'));
                    if (!empty($cf_schema)) {
                        $schema_data = array_map(fn($f) => [
                            'name'  => $f['name']  ?? '',
                            'label' => $f['label'] ?? '',
                            'type'  => $f['type']  ?? 'text',
                        ], $cf_schema);
                        $schema_json = (string) wp_json_encode($schema_data);
                        echo '<input type="hidden" name="dpemail_cf_schema" value="' . esc_attr($schema_json) . '">';
                        // Signature so the handler can tell the field list is the one this site printed.
                        echo '<input type="hidden" name="dpemail_cf_schema_sig" value="' . esc_attr(SignedConfig::sign('contact_schema', $schema_json)) . '">';
                    }
                }
                ?>
            </form>
        </div>
        <?php
    }

    /**
     * Render custom fields in the contact form
     */
    private function render_custom_fields(): void
    {
        $fields = $this->get_custom_fields();
        if (empty($fields)) {
            return;
        }

        foreach ($fields as $field) {
            if (($field['type'] ?? '') === 'note') {
                echo '<div class="dpemail-field-note">' . wp_kses_post($field['value'] ?? $field['label'] ?? '') . '</div>';
                continue;
            }

            $name = $field['name'] ?? '';
            if (empty($name)) {
                continue;
            }

            $label = $field['label'] ?? $name;
            $type = $field['type'] ?? 'text';
            $required = !empty($field['required']);
            $placeholder = $field['placeholder'] ?? '';
            $default_value = $field['value'] ?? '';
            $options = $field['options'] ?? [];
            $field_name = 'custom_' . esc_attr($name);
            $field_id = 'dpemail-custom-' . esc_attr($name);
            $req_attr = $required ? ' required' : '';
            $req_star = $required ? ' <span class="required">*</span>' : '';

            // Hidden fields render without wrapper or label
            if ($type === 'hidden') {
                echo '<input type="hidden" name="' . $field_name . '" value="' . esc_attr($default_value) . '">';
                continue;
            }

            $width_class = (($field['width'] ?? '') === 'half') ? ' dpemail-field-half' : '';
            echo '<div class="dpemail-form-group dpemail-field-group' . $width_class . '">';

            if ($type === 'checkbox') {
                echo '<div class="dpemail-checkbox-group">';
                echo '<input type="checkbox" id="' . $field_id . '" name="' . $field_name . '" value="1" class="dpemail-checkbox-input"' . $req_attr . '>';
                echo '<label for="' . $field_id . '" class="dpemail-checkbox-label">' . esc_html($label) . $req_star . '</label>';
                echo '</div>';
            } elseif ($type === 'checkbox_group') {
                echo '<span class="dpemail-field-label">' . esc_html($label) . $req_star . '</span>';
                echo '<div class="dpemail-checkbox-group-list">';
                foreach ($options as $opt_index => $opt) {
                    $opt_id = $field_id . '-' . $opt_index;
                    echo '<div class="dpemail-checkbox-group">';
                    echo '<input type="checkbox" id="' . $opt_id . '" name="' . $field_name . '[]" value="' . esc_attr($opt) . '" class="dpemail-checkbox-input">';
                    echo '<label for="' . $opt_id . '" class="dpemail-checkbox-label">' . esc_html($opt) . '</label>';
                    echo '</div>';
                }
                echo '</div>';
            } else {
                echo '<label for="' . $field_id . '" class="dpemail-field-label">' . esc_html($label) . $req_star . '</label>';

                switch ($type) {
                    case 'textarea':
                        echo '<textarea id="' . $field_id . '" name="' . $field_name . '" class="dpemail-field-textarea" rows="4" placeholder="' . esc_attr($placeholder) . '"' . $req_attr . '>' . esc_textarea($default_value) . '</textarea>';
                        break;
                    case 'select':
                        echo '<select id="' . $field_id . '" name="' . $field_name . '" class="dpemail-field-select"' . $req_attr . '>';
                        echo '<option value="">' . esc_html($placeholder ?: __('Select...', 'dp-email-newsletter')) . '</option>';
                        foreach ($options as $opt) {
                            $selected = ($default_value === $opt) ? ' selected' : '';
                            echo '<option value="' . esc_attr($opt) . '"' . $selected . '>' . esc_html($opt) . '</option>';
                        }
                        echo '</select>';
                        break;
                    default:
                        echo '<input type="' . esc_attr($type) . '" id="' . $field_id . '" name="' . $field_name . '" class="dpemail-field-input" value="' . esc_attr($default_value) . '" placeholder="' . esc_attr($placeholder) . '"' . $req_attr . '>';
                        break;
                }
            }

            echo '</div>';
        }
    }

    /**
     * Public entry point for the block render callback.
     */
    public function render_from_block(array $attributes): void
    {
        $fields = $attributes['fields'] ?? null;
        // Fall back to default fields if block was saved with empty array
        if (empty($fields)) {
            $block_class = new \DpemailWP\Blocks\ContactForm();
            $fields = $block_class->get_default_fields();
        }

        $atts = [
            'title'             => $attributes['title']             ?? __('Contact Us', 'dp-email-newsletter'),
            'showTitle'         => $attributes['showTitle']         ?? true,
            'button_text'       => $attributes['buttonText']        ?? __('Send Message', 'dp-email-newsletter'),
            'block_post_id'     => get_the_ID() ?: 0,
            'block_id'          => $attributes['blockId']           ?? '',
            'enableUrlPrefill'  => $attributes['enableUrlPrefill']  ?? false,
            'enableTurnstile'   => $attributes['enableTurnstile']   ?? true,
        ];

        $this->render_form($atts, $fields);
    }

    /**
     * Render form fields from the block's unified field array.
     */
    private function render_form_from_fields(array $fields, array $subjects): void
    {
        $i     = 0;
        $count = \count($fields);

        while ($i < $count) {
            $field = $fields[$i];

            // Skip disabled built-in fields
            if ($field['kind'] === 'built_in' && empty($field['enabled'])) {
                $i++;
                continue;
            }

            // Special case: adjacent first_name + last_name share the two-column name row
            if ($field['kind'] === 'built_in' && $field['name'] === 'first_name' &&
                isset($fields[$i + 1]) &&
                $fields[$i + 1]['kind'] === 'built_in' &&
                $fields[$i + 1]['name'] === 'last_name' &&
                !empty($fields[$i + 1]['enabled'])) {

                echo '<div class="dpemail-form-row dpemail-name-row">';
                $this->render_built_in_field($fields[$i], $subjects);
                $this->render_built_in_field($fields[$i + 1], $subjects);
                echo '</div>';
                $i += 2;
                continue;
            }

            if ($field['kind'] === 'built_in') {
                $this->render_built_in_field($field, $subjects);
            } else {
                $this->render_single_custom_field($field);
            }

            $i++;
        }
    }

    /**
     * Render a single built-in field by name.
     */
    private function render_built_in_field(array $field, array $subjects): void
    {
        if (($field['type'] ?? '') === 'note') {
            echo '<div class="dpemail-field-note">' . wp_kses_post($field['value'] ?? $field['label'] ?? '') . '</div>';
            return;
        }

        $name     = $field['name'];
        $label    = $field['label']    ?? '';
        $required = !empty($field['required']);
        $req_star = $required ? ' <span class="required">*</span>' : '';
        $req_attr = $required ? ' required' : '';

        switch ($name) {
            case 'first_name':
                $width_class = (($field['width'] ?? '') === 'half') ? ' dpemail-field-half' : '';
            echo '<div class="dpemail-form-group dpemail-field-group' . $width_class . '">';
                echo '<label for="dpemail-first-name" class="dpemail-field-label">' . esc_html($label) . $req_star . '</label>';
                echo '<input type="text" id="dpemail-first-name" name="first_name" class="dpemail-field-input" autocomplete="given-name"' . $req_attr . '>';
                echo '</div>';
                break;

            case 'last_name':
                $width_class = (($field['width'] ?? '') === 'half') ? ' dpemail-field-half' : '';
            echo '<div class="dpemail-form-group dpemail-field-group' . $width_class . '">';
                echo '<label for="dpemail-last-name" class="dpemail-field-label">' . esc_html($label) . $req_star . '</label>';
                echo '<input type="text" id="dpemail-last-name" name="last_name" class="dpemail-field-input" autocomplete="family-name"' . $req_attr . '>';
                echo '</div>';
                break;

            case 'email':
                $width_class = (($field['width'] ?? '') === 'half') ? ' dpemail-field-half' : '';
            echo '<div class="dpemail-form-group dpemail-field-group' . $width_class . '">';
                echo '<label for="dpemail-email" class="dpemail-field-label">' . esc_html($label) . $req_star . '</label>';
                echo '<input type="email" id="dpemail-email" name="email" class="dpemail-field-input" autocomplete="email"' . $req_attr . '>';
                echo '</div>';
                break;

            case 'phone':
                $width_class = (($field['width'] ?? '') === 'half') ? ' dpemail-field-half' : '';
            echo '<div class="dpemail-form-group dpemail-field-group' . $width_class . '">';
                echo '<label for="dpemail-phone" class="dpemail-field-label">' . esc_html($label) . '</label>';
                echo '<p id="dpemail-phone-hint" class="dpemail-field-hint">' . esc_html($this->phone_hint()) . '</p>';
                echo '<div class="dpemail-phone-row">';
                echo '<select id="dpemail-phone-country" name="phone_country" class="dpemail-field-select dpemail-phone-country" autocomplete="tel-country-code" aria-label="' . esc_attr__('Country code', 'dp-email-newsletter') . '">';
                foreach ($this->get_country_codes() as $code => $info) {
                    $selected = $code === 'AU' ? ' selected' : '';
                    echo '<option value="' . esc_attr($code) . '"' . $selected . '>' . esc_html($info['flag'] . ' ' . $code . ' ' . $info['dial']) . '</option>';
                }
                echo '</select>';
                echo '<input type="tel" id="dpemail-phone" name="phone" class="dpemail-field-input dpemail-phone-input" autocomplete="tel-national" placeholder="' . esc_attr__('Phone number', 'dp-email-newsletter') . '" aria-describedby="dpemail-phone-hint">';
                echo '</div>';
                echo '</div>';
                break;

            case 'company':
                $width_class = (($field['width'] ?? '') === 'half') ? ' dpemail-field-half' : '';
            echo '<div class="dpemail-form-group dpemail-field-group' . $width_class . '">';
                echo '<label for="dpemail-company" class="dpemail-field-label">' . esc_html($label) . $req_star . '</label>';
                echo '<input type="text" id="dpemail-company" name="company" class="dpemail-field-input" autocomplete="organization"' . $req_attr . '>';
                echo '</div>';
                break;

            case 'subject':
                $subject_options = !empty($field['options']) ? $field['options'] : $subjects;
                $width_class = (($field['width'] ?? '') === 'half') ? ' dpemail-field-half' : '';
            echo '<div class="dpemail-form-group dpemail-field-group' . $width_class . '">';
                echo '<label for="dpemail-subject" class="dpemail-field-label">' . esc_html($label) . '</label>';
                echo '<select id="dpemail-subject" name="subject" class="dpemail-field-select" autocomplete="off">';
                echo '<option value="">' . esc_html__('Select a subject...', 'dp-email-newsletter') . '</option>';
                foreach ($subject_options as $subject) {
                    echo '<option value="' . esc_attr($subject) . '">' . esc_html($subject) . '</option>';
                }
                echo '</select>';
                echo '</div>';
                break;

            case 'message':
                $width_class = (($field['width'] ?? '') === 'half') ? ' dpemail-field-half' : '';
            echo '<div class="dpemail-form-group dpemail-field-group' . $width_class . '">';
                echo '<label for="dpemail-message" class="dpemail-field-label">' . esc_html($label) . $req_star . '</label>';
                echo '<textarea id="dpemail-message" name="message" rows="6" class="dpemail-field-textarea" autocomplete="off"' . $req_attr . '></textarea>';
                echo '</div>';
                break;

            case 'newsletter_optin':
                echo '<div class="dpemail-form-group dpemail-checkbox-group">';
                echo '<input type="checkbox" id="dpemail-subscribe" name="subscribe_to_newsletter" value="1" class="dpemail-checkbox-input" autocomplete="off">';
                echo '<label for="dpemail-subscribe" class="dpemail-checkbox-label">' . esc_html($label) . '</label>';
                echo '</div>';
                break;
        }
    }

    /**
     * Render a single custom field from the block's fields array.
     */
    private function render_single_custom_field(array $field): void
    {
        if (($field['type'] ?? '') === 'note') {
            echo '<div class="dpemail-field-note">' . wp_kses_post($field['value'] ?? $field['label'] ?? '') . '</div>';
            return;
        }

        $name          = $field['name']        ?? '';
        $label         = $field['label']       ?? $name;
        $type          = $field['type']        ?? 'text';
        $required      = !empty($field['required']);
        $placeholder   = $field['placeholder'] ?? '';
        $default_value = $field['value']       ?? '';
        $options       = $field['options']     ?? [];
        $field_name    = 'custom_' . esc_attr($name);
        $field_id      = 'dpemail-custom-' . esc_attr($name);
        $req_attr      = $required ? ' required' : '';
        $req_star      = $required ? ' <span class="required">*</span>' : '';

        if (empty($name)) {
            return;
        }

        if ($type === 'hidden') {
            echo '<input type="hidden" name="' . $field_name . '" value="' . esc_attr($default_value) . '">';
            return;
        }

        $width_class = (($field['width'] ?? '') === 'half') ? ' dpemail-field-half' : '';
            echo '<div class="dpemail-form-group dpemail-field-group' . $width_class . '">';

        if ($type === 'checkbox') {
            echo '<div class="dpemail-checkbox-group">';
            echo '<input type="checkbox" id="' . $field_id . '" name="' . $field_name . '" value="1" class="dpemail-checkbox-input"' . $req_attr . '>';
            echo '<label for="' . $field_id . '" class="dpemail-checkbox-label">' . esc_html($label) . $req_star . '</label>';
            echo '</div>';
        } elseif ($type === 'checkbox_group') {
            echo '<span class="dpemail-field-label">' . esc_html($label) . $req_star . '</span>';
            echo '<div class="dpemail-checkbox-group-list">';
            foreach ($options as $opt_index => $opt) {
                $opt_id = $field_id . '-' . $opt_index;
                echo '<div class="dpemail-checkbox-group">';
                echo '<input type="checkbox" id="' . $opt_id . '" name="' . $field_name . '[]" value="' . esc_attr($opt) . '" class="dpemail-checkbox-input">';
                echo '<label for="' . $opt_id . '" class="dpemail-checkbox-label">' . esc_html($opt) . '</label>';
                echo '</div>';
            }
            echo '</div>';
        } else {
            echo '<label for="' . $field_id . '" class="dpemail-field-label">' . esc_html($label) . $req_star . '</label>';

            switch ($type) {
                case 'textarea':
                    echo '<textarea id="' . $field_id . '" name="' . $field_name . '" class="dpemail-field-textarea" rows="4" placeholder="' . esc_attr($placeholder) . '" autocomplete="off"' . $req_attr . '>' . esc_textarea($default_value) . '</textarea>';
                    break;
                case 'select':
                    echo '<select id="' . $field_id . '" name="' . $field_name . '" class="dpemail-field-select" autocomplete="off"' . $req_attr . '>';
                    echo '<option value="">' . esc_html($placeholder ?: __('Select...', 'dp-email-newsletter')) . '</option>';
                    foreach ($options as $opt) {
                        $selected = ($default_value === $opt) ? ' selected' : '';
                        echo '<option value="' . esc_attr($opt) . '"' . $selected . '>' . esc_html($opt) . '</option>';
                    }
                    echo '</select>';
                    break;
                default:
                    echo '<input type="' . esc_attr($type) . '" id="' . $field_id . '" name="' . $field_name . '" class="dpemail-field-input" value="' . esc_attr($default_value) . '" placeholder="' . esc_attr($placeholder) . '" autocomplete="off"' . $req_attr . '>';
                    break;
            }
        }

        echo '</div>';
    }

    /**
     * Load the matching contact-form block's attributes from a post's content.
     *
     * Searches the full block tree (including innerBlocks, so forms nested in
     * Group/Columns are found). When $block_id is given, returns that specific
     * block's attrs; otherwise (or when unmatched — e.g. legacy content without
     * a blockId) returns the first contact-form block found. Returns null when
     * the post has no contact-form block.
     */
    private function get_block_attributes_from_post(int $post_id, string $block_id = ''): ?array
    {
        $post = get_post($post_id);
        if (!$post || $post->post_status !== 'publish' || !\function_exists('parse_blocks')) {
            return null;
        }

        $matches = $this->find_contact_form_blocks(parse_blocks($post->post_content));

        if ($block_id !== '') {
            foreach ($matches as $attrs) {
                if (($attrs['blockId'] ?? '') === $block_id) {
                    return $attrs;
                }
            }
        }

        return $matches[0] ?? null;
    }

    /**
     * Recursively collect the attrs of every dpemail/contact-form block in a
     * parsed block tree, in document order. parse_blocks() only returns
     * top-level blocks, so nested forms must be found by descending innerBlocks.
     *
     * @param array<int,array<string,mixed>> $blocks
     * @return array<int,array<string,mixed>>
     */
    private function find_contact_form_blocks(array $blocks): array
    {
        $found = [];
        foreach ($blocks as $block) {
            if (($block['blockName'] ?? '') === 'dpemail/contact-form') {
                $found[] = $block['attrs'] ?? [];
            }
            if (!empty($block['innerBlocks'])) {
                foreach ($this->find_contact_form_blocks($block['innerBlocks']) as $nested) {
                    $found[] = $nested;
                }
            }
        }

        return $found;
    }

    /**
     * Fire-and-forget webhook POST.
     */
    private function dispatch_webhook(string $url, array $payload): void
    {
        if (empty($url)) {
            return;
        }

        wp_remote_post($url, [
            'method'   => 'POST',
            'blocking' => false,
            'headers'  => ['Content-Type' => 'application/json; charset=UTF-8'],
            'body'     => wp_json_encode($payload),
            'timeout'  => 5,
        ]);
    }

    /**
     * Enqueue + localize the front-end form assets.
     *
     * Called at render time (from render_form), NOT gated on $post->post_content,
     * so the submit script + nonce load wherever the form actually renders —
     * including widget areas, FSE template parts, and reusable blocks. Enqueueing
     * here (during the_content / dynamic_sidebar) prints the footer script before
     * wp_footer, so the AJAX submit path works in every placement context.
     *
     * wp_enqueue_script/style are idempotent by handle; localizing per render is
     * harmless if multiple forms appear on one page (the data is identical).
     */
    private function enqueue_frontend_assets(): void
    {
        // Enqueue Turnstile if configured
        if ($this->turnstile->is_configured()) {
            $this->turnstile->enqueue_script();
        }

        // Enqueue contact form CSS
        wp_enqueue_style(
            'dpemail-contact-form',
            plugin_dir_url(\dirname(__DIR__)) . 'assets/css/contact-form.css',
            [],
            self::asset_version('assets/css/contact-form.css'),
        );

        // Enqueue contact form JS
        wp_enqueue_script(
            'dpemail-contact-form',
            plugin_dir_url(\dirname(__DIR__)) . 'assets/js/contact-form.js',
            ['jquery'],
            self::asset_version('assets/js/contact-form.js'),
            true,
        );

        // Build JS-friendly phone validation patterns
        $phone_patterns = [];
        foreach ($this->get_country_codes() as $code => $info) {
            // Convert PHP regex to JS-compatible pattern (strip delimiters)
            $phone_patterns[$code] = trim((string) $info['pattern'], '/');
        }

        wp_localize_script('dpemail-contact-form', 'dpemailContactForm', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('dpemail_contact_form'),
            'phone_patterns' => $phone_patterns,
            'strings' => [
                'error_message' => __('An error occurred. Please try again.', 'dp-email-newsletter'),
                'success_message' => __('Thank you for contacting us! We will be in touch shortly.', 'dp-email-newsletter'),
                /* translators: %s: the field's label, such as "Email address". */
                'field_required' => __('Fill in "%s" to send the form.', 'dp-email-newsletter'),
                'field_required_plain' => __('This field is required.', 'dp-email-newsletter'),
                'invalid_email' => __('Enter an email address in the form name@example.com.', 'dp-email-newsletter'),
                'invalid_phone' => __('Enter a phone number with 7 to 15 digits, for example 0412 345 678.', 'dp-email-newsletter'),
                /* translators: %s: the checkbox's label. */
                'checkbox_required' => __('Tick "%s" to continue.', 'dp-email-newsletter'),
                'summary_one' => __('There is 1 problem with the form:', 'dp-email-newsletter'),
                /* translators: %d: how many fields have a problem. */
                'summary_many' => __('There are %d problems with the form:', 'dp-email-newsletter'),
                'error_prefix' => __('Error:', 'dp-email-newsletter'),
                'submitted' => __('Submitted', 'dp-email-newsletter'),
            ],
        ]);
    }

    /**
     * Track form view with WP-Tao
     */
    private function track_form_view($atts = []): void
    {
        if (!\function_exists('do_action') || !has_action('wptao_track_event')) {
            return;
        }

        do_action('wptao_track_event', 'pageview', [
            'title' => 'Contact Form Viewed',
            'category' => 'contact',
            'tags' => ['form_view', 'contact_form'],
            'meta' => [
                'form_type' => 'contact_form',
                'show_phone' => $atts['show_phone'] ?? 'yes',
                'show_company' => $atts['show_company'] ?? 'yes',
                'show_newsletter_optin' => $atts['show_newsletter_optin'] ?? 'yes',
            ],
        ]);
    }

    /**
     * Track email verification with WP-Tao
     */
    private function track_email_verification($email, $verification_result): void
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
                'contact_form',
            ],
            'meta' => [
                'email' => $email,
                'verification_status' => $verification_result['status'] ?? 'unknown',
                'is_valid' => $verification_result['is_valid'] ?? false,
                'is_disposable' => $verification_result['is_disposable'] ?? false,
                'is_role_account' => $verification_result['is_role_account'] ?? false,
                'smtp_valid' => $verification_result['smtp_valid'] ?? false,
                'risk_score' => $verification_result['risk_score'] ?? 0,
                'source' => 'contact_form',
            ],
        ]);
    }

    /**
     * Version string for a contact form asset: the plugin version plus the file's
     * modified time. The files are cached for a year by browsers and the CDN, keyed
     * on this string, so it has to change whenever the file does.
     */
    private static function asset_version(string $relative_path): string
    {
        $mtime = @filemtime(\dirname(__DIR__, 2) . '/' . $relative_path);

        return $mtime ? DPEMAIL_WP_VERSION . '.' . $mtime : DPEMAIL_WP_VERSION;
    }

    /**
     * The national number to check and store for a country.
     *
     * People type their number the way they dial it at home, with the leading 0
     * (0412 345 678 in Australia). The country patterns describe the number without
     * that 0, because it is dropped after the dial code (+61 412 345 678). So when the
     * digits as typed do not fit the pattern but fit once one leading 0 is removed,
     * the shorter form is the national number. Anything else is returned unchanged.
     */
    public static function national_phone_digits(string $digits, string $pattern): string
    {
        if (preg_match($pattern, $digits)) {
            return $digits;
        }
        if (str_starts_with($digits, '0') && preg_match($pattern, substr($digits, 1))) {
            return substr($digits, 1);
        }

        return $digits;
    }

    /**
     * Get country dial codes
     *
     * @return array
     */
    private function get_country_codes()
    {
        $codes = [
            'AU' => ['dial' => '+61',  'flag' => "\xF0\x9F\x87\xA6\xF0\x9F\x87\xBA", 'pattern' => '/^[2-9]\d{8}$/'],
            'US' => ['dial' => '+1',   'flag' => "\xF0\x9F\x87\xBA\xF0\x9F\x87\xB8", 'pattern' => '/^[2-9]\d{9}$/'],
            'GB' => ['dial' => '+44',  'flag' => "\xF0\x9F\x87\xAC\xF0\x9F\x87\xA7", 'pattern' => '/^[1-9]\d{9,10}$/'],
            'NZ' => ['dial' => '+64',  'flag' => "\xF0\x9F\x87\xB3\xF0\x9F\x87\xBF", 'pattern' => '/^[2-9]\d{7,9}$/'],
            'CA' => ['dial' => '+1',   'flag' => "\xF0\x9F\x87\xA8\xF0\x9F\x87\xA6", 'pattern' => '/^[2-9]\d{9}$/'],
            'IE' => ['dial' => '+353', 'flag' => "\xF0\x9F\x87\xAE\xF0\x9F\x87\xAA", 'pattern' => '/^[1-9]\d{6,9}$/'],
            'DE' => ['dial' => '+49',  'flag' => "\xF0\x9F\x87\xA9\xF0\x9F\x87\xAA", 'pattern' => '/^[1-9]\d{6,11}$/'],
            'FR' => ['dial' => '+33',  'flag' => "\xF0\x9F\x87\xAB\xF0\x9F\x87\xB7", 'pattern' => '/^[1-9]\d{8}$/'],
            'IN' => ['dial' => '+91',  'flag' => "\xF0\x9F\x87\xAE\xF0\x9F\x87\xB3", 'pattern' => '/^[6-9]\d{9}$/'],
            'SG' => ['dial' => '+65',  'flag' => "\xF0\x9F\x87\xB8\xF0\x9F\x87\xAC", 'pattern' => '/^[3689]\d{7}$/'],
            'JP' => ['dial' => '+81',  'flag' => "\xF0\x9F\x87\xAF\xF0\x9F\x87\xB5", 'pattern' => '/^[1-9]\d{8,9}$/'],
            'HK' => ['dial' => '+852', 'flag' => "\xF0\x9F\x87\xAD\xF0\x9F\x87\xB0", 'pattern' => '/^[2-9]\d{7}$/'],
            'PH' => ['dial' => '+63',  'flag' => "\xF0\x9F\x87\xB5\xF0\x9F\x87\xAD", 'pattern' => '/^[2-9]\d{8,9}$/'],
            'ZA' => ['dial' => '+27',  'flag' => "\xF0\x9F\x87\xBF\xF0\x9F\x87\xA6", 'pattern' => '/^[1-9]\d{8}$/'],
            'AE' => ['dial' => '+971', 'flag' => "\xF0\x9F\x87\xA6\xF0\x9F\x87\xAA", 'pattern' => '/^[2-9]\d{7,8}$/'],
            'IT' => ['dial' => '+39',  'flag' => "\xF0\x9F\x87\xAE\xF0\x9F\x87\xB9", 'pattern' => '/^\d\d{8,10}$/'],
            'ES' => ['dial' => '+34',  'flag' => "\xF0\x9F\x87\xAA\xF0\x9F\x87\xB8", 'pattern' => '/^[6-9]\d{8}$/'],
            'NL' => ['dial' => '+31',  'flag' => "\xF0\x9F\x87\xB3\xF0\x9F\x87\xB1", 'pattern' => '/^[1-9]\d{8}$/'],
            'BR' => ['dial' => '+55',  'flag' => "\xF0\x9F\x87\xA7\xF0\x9F\x87\xB7", 'pattern' => '/^[1-9]\d{9,10}$/'],
        ];

        return apply_filters('dpemail_contact_form_country_codes', $codes);
    }

    /**
     * Get button CSS classes that match the active theme
     *
     * @return string Space-separated CSS classes
     */
    private function get_button_classes(): string
    {
        $classes = ['dpemail-submit-btn', 'wp-block-button__link'];

        // Check if theme supports block-based button styles (WordPress 5.8+)
        if (wp_theme_has_theme_json()) {
            // Block themes use wp-element-button
            $classes[] = 'wp-element-button';
        }

        // Check for common theme button classes
        $theme = wp_get_theme();
        $theme_slug = $theme->get_stylesheet();

        // Popular theme button classes
        $theme_button_classes = [
            'twentytwentyfour' => 'wp-element-button',
            'twentytwentythree' => 'wp-element-button',
            'twentytwentytwo' => 'wp-element-button',
            'twentytwentyone' => 'wp-block-button__link',
            'twentytwenty' => 'button',
            'generatepress' => 'button',
            'astra' => 'ast-button',
            'kadence' => 'kb-button',
            'neve' => 'button',
            'oceanwp' => 'button',
            'hello-elementor' => 'elementor-button',
        ];

        // Add theme-specific button class if detected
        if (isset($theme_button_classes[$theme_slug])) {
            $classes[] = $theme_button_classes[$theme_slug];
        }

        // Allow themes to filter button classes
        $classes = apply_filters('dpemail_contact_form_button_classes', $classes);

        return implode(' ', array_unique($classes));
    }
}
