<?php

declare(strict_types=1);

namespace DpemailWP\Api;

use DpemailWP\Database\TableResolver;
use DpemailWP\Services\EmailServiceFactory;
use DpemailWP\Utils\Logger;
use WP_Error;
use WP_REST_Response;

class WebhookHandler
{
    private Logger $logger;
    private $email_service;

    public function __construct()
    {
        $this->logger = new Logger();
        $this->email_service = EmailServiceFactory::create();
        add_action('rest_api_init', $this->register_webhook_endpoint(...));
        add_action('dpemail_process_webhook_async', $this->process_webhook_async(...), 10, 1);
    }

    public function register_webhook_endpoint(): void
    {
        register_rest_route('dpemail/v1', '/webhook', [
            'methods' => 'POST',
            'callback' => $this->handle_webhook(...),
            'permission_callback' => $this->verify_webhook_signature(...),
            'args' => [], // No args validation - we handle it in handle_webhook
        ]);
    }

    public function verify_webhook_signature($request)
    {
        $provider_name = $this->email_service->get_provider_name();

        // Get signature header based on provider
        if ($provider_name === 'maileroo') {
            $signature = $request->get_header('X-Maileroo-Signature');
        } else {
            $signature = $request->get_header('X-Emailit-Signature');
        }

        // Get raw body from php://input before WordPress processes it
        $payload = file_get_contents('php://input');

        // Get webhook secret and test-mode flag
        $advanced = get_option('dpemail_advanced_options', []);

        // Per-request "attempt" log is gated behind a verbose flag — successful
        // webhooks are already recorded as events in wp_dpemail_events with the
        // full payload, so this duplicate breadcrumb mostly just costs a DB write.
        // Failure paths below still log unconditionally (warning/error level).
        if (!empty($advanced['verbose_webhook_logs'])) {
            $this->logger->info('Webhook signature verification attempt', [
                'provider' => $provider_name,
                'signature_preview' => substr((string) $signature, 0, 20),
                'payload_length' => \strlen($payload),
                'payload_preview' => substr($payload, 0, 100),
                'x_maileroo_domain_id' => $request->get_header('X-Maileroo-Domain-Id'),
                'x_maileroo_user_id' => $request->get_header('X-Maileroo-User-Id'),
            ]);
        }
        if ($provider_name === 'maileroo') {
            $stored = get_option('dpemail_secret_maileroo_webhook_secret', '');
            $webhook_secret = \is_string($stored) && $stored !== ''
                ? \DpemailWP\Utils\Encryption::decrypt($stored)
                : '';
        } else {
            $webhook_secret = get_option('dpemail_wp_webhook_secret', '');
        }
        $test_mode = !empty($advanced['webhook_test_mode']);

        if (empty($signature) || empty($webhook_secret)) {
            $this->logger->warning('Webhook signature verification failed', [
                'provider' => $provider_name,
                'has_signature' => !empty($signature),
                'has_secret' => !empty($webhook_secret),
                'remote_ip' => $this->get_server_value('REMOTE_ADDR', 'unknown'),
            ]);
            return false;
        }

        // Test mode requires BOTH the settings flag AND an explicit wp-config.php constant.
        // This prevents accidentally leaving the admin toggle on in production, which would
        // make the webhook endpoint accept any forged payload.
        if ($test_mode) {
            if (!\defined('DPEMAIL_WEBHOOK_TEST_MODE') || DPEMAIL_WEBHOOK_TEST_MODE !== true) {
                $this->logger->error('Webhook test mode is enabled in settings but DPEMAIL_WEBHOOK_TEST_MODE is not defined in wp-config.php; rejecting request');
                return false;
            }
            $this->logger->warning('Webhook signature verification bypassed (test mode enabled via wp-config constant)', [
                'remote_ip' => $this->get_server_value('REMOTE_ADDR', 'unknown'),
            ]);
            return true;
        }

        // Verify signature (accept hex or base64)
        $provided = str_replace(['sha256=', 'hmac-sha256='], '', (string) $signature);
        $expected_hex = hash_hmac('sha256', $payload, (string) $webhook_secret, false);
        $expected_raw = hash_hmac('sha256', $payload, (string) $webhook_secret, true);
        $expected_b64 = base64_encode($expected_raw);
        $valid = hash_equals(strtolower($expected_hex), strtolower($provided)) || hash_equals($expected_b64, $provided);
        if (!$valid) {
            $this->logger->warning('Webhook signature mismatch', [
                'provided_preview' => substr($provided, 0, 16),
                'expected_hex_preview' => substr($expected_hex, 0, 16),
                'expected_b64_preview' => substr($expected_b64, 0, 16),
            ]);
        }
        return $valid;
    }

    /**
     * Webhook entry point. Acknowledges immediately and defers heavy processing
     * to Action Scheduler so the FastCGI worker is freed in <100ms regardless
     * of payload volume or downstream DB load.
     *
     * Pre-queue work kept minimal:
     *   - parse JSON body
     *   - foreign-domain rejection (defends against cross-site Maileroo fanout)
     *   - enqueue async action
     *
     * If Action Scheduler is unavailable, falls back to synchronous processing
     * so the plugin still works on installs without WooCommerce.
     */
    public function handle_webhook($request)
    {
        $raw_data = $request->get_json_params();

        if (empty($raw_data) || !\is_array($raw_data)) {
            return new WP_REST_Response(['error' => 'invalid payload'], 400);
        }

        // Cross-contamination defense: if Maileroo fans out to multiple sites on
        // the same account, reject events that don't belong here. Prefers the
        // X-Maileroo-Domain-Id header when available (requires domain_id configured
        // in Advanced Settings), falls back to payload-based hostname heuristic.
        // Returns 200 (not 4xx) so Maileroo doesn't retry.
        if (!$this->domain_check_passes($request, $raw_data)) {
            $this->logger->info('Webhook ignored — domain check failed', [
                'expected_host' => $this->site_host(),
                'event_type' => $raw_data['event_type'] ?? $raw_data['event'] ?? 'unknown',
            ]);
            return new WP_REST_Response(['ignored' => 'foreign domain'], 200);
        }

        if (\function_exists('as_enqueue_async_action')) {
            \as_enqueue_async_action('dpemail_process_webhook_async', [$raw_data], 'dpemail');
            return new WP_REST_Response(['status' => 'queued'], 200);
        }

        // Action Scheduler unavailable — process synchronously.
        $this->logger->warning('Action Scheduler not loaded; processing webhook synchronously');
        return $this->process_webhook_sync($raw_data);
    }

    /**
     * Action Scheduler callback — runs out-of-band from the HTTP request.
     */
    public function process_webhook_async($raw_data): void
    {
        if (!\is_array($raw_data)) {
            $this->logger->error('Async webhook handler received non-array payload');
            return;
        }
        $this->process_webhook_sync($raw_data);
    }

    /**
     * The original synchronous processing pipeline. Called from handle_webhook
     * (fallback path) and from process_webhook_async (normal path).
     *
     * Returns WP_REST_Response/WP_Error so the fallback path can still bubble
     * up an HTTP response to the caller.
     */
    private function process_webhook_sync($raw_data)
    {
        $provider_name = $this->email_service->get_provider_name();

        $this->logger->info('Webhook received', [
            'provider'   => $provider_name,
            'event_type' => $raw_data['event'] ?? $raw_data['event_type'] ?? 'unknown',
        ]);

        $data = $this->normalize_webhook_data($raw_data);

        if (empty($data['email_id']) || empty($data['event_type'])) {
            $this->logger->error('Webhook missing required fields', ['data' => $data]);
            return new WP_Error('invalid_data', 'Missing required fields', ['status' => 400]);
        }

        $recipient_value = $data['recipient'] ?? '';
        if (\is_array($recipient_value)) {
            $recipient_value = $recipient_value === [] ? '' : (\is_array($recipient_value[0]) ? $recipient_value[0] : $recipient_value[0]);
        }

        $sanitized_data = [
            'email_id' => sanitize_text_field($data['email_id']),
            'event_type' => sanitize_text_field($data['event_type']),
            'recipient' => empty($recipient_value) ? '' : sanitize_email((string) $recipient_value),
            'timestamp' => isset($data['timestamp']) ? \intval($data['timestamp']) : time(),
            'url' => isset($data['url']) ? esc_url_raw($data['url']) : '',
            'reason' => isset($data['reason']) ? sanitize_text_field($data['reason']) : '',
        ];

        $result = $this->store_webhook_event($sanitized_data, $raw_data);

        if (is_wp_error($result)) {
            $this->logger->error('Failed to store webhook event', [
                'error' => $result->get_error_message(),
                'data' => $sanitized_data,
            ]);
            return $result;
        }

        $this->process_event_actions($sanitized_data);

        do_action('dpemail_webhook_received', $sanitized_data, $raw_data);

        $this->logger->info('Webhook processed successfully', [
            'email_id' => $sanitized_data['email_id'],
            'event_type' => $sanitized_data['event_type'],
            'recipient' => $sanitized_data['recipient'],
        ]);

        return new WP_REST_Response(['status' => 'success'], 200);
    }

    /**
     * The hostname this WordPress install serves under, lowercased.
     */
    private function site_host(): string
    {
        $host = parse_url(home_url(), PHP_URL_HOST);
        return $host ? strtolower($host) : '';
    }

    /**
     * Unified domain check. Priority order:
     *   1. skip_domain_match setting/filter → always accept
     *   2. Payload domain_id field vs configured expected ID (works today — Maileroo
     *      has always included domain_id in the JSON body)
     *   3. X-Maileroo-Domain-Id request header vs configured expected ID (future
     *      Maileroo feature; verified at pre-parse stage if ever sent)
     *   4. Payload hostname heuristic fallback (event_data.from + message_id)
     */
    private function domain_check_passes($request, array $raw_data): bool
    {
        $advanced = get_option('dpemail_advanced_options', []);
        $skip_default = !empty($advanced['skip_domain_match']);
        if (apply_filters('dpemail_skip_domain_match', $skip_default, $raw_data)) {
            return true;
        }

        $expected_id = !empty($advanced['maileroo_domain_id']) ? (int) $advanced['maileroo_domain_id'] : 0;
        if ($expected_id > 0) {
            // Primary: domain_id is already in the Maileroo JSON payload body.
            if (isset($raw_data['domain_id'])) {
                return (int) $raw_data['domain_id'] === $expected_id;
            }

            // Secondary: X-Maileroo-Domain-Id header (planned Maileroo feature).
            $header_id = $request->get_header('X-Maileroo-Domain-Id');
            if ($header_id !== null && $header_id !== '') {
                return (int) $header_id === $expected_id;
            }
        }

        return $this->payload_belongs_to_this_site($raw_data);
    }

    /**
     * Heuristic: does this webhook payload reference our hostname?
     *
     * Maileroo events typically include the sender domain in event_data.from
     * and message_id (e.g., "<...@mail.example.com>").
     * We accept the payload if the host appears in any of those candidate
     * fields (also matches subdomains like "mail.{host}").
     *
     * Conservative: when no candidate fields exist (e.g., simple pings or
     * unknown providers), we accept rather than risk dropping legit events.
     */
    private function payload_belongs_to_this_site(array $raw_data): bool
    {
        // Admin opt-out: dashboard toggle in Advanced Settings → "Accept Cross-Domain Webhooks".
        // Code-level opt-out: dpemail_skip_domain_match filter (also receives the option default,
        // so a `__return_true` filter still wins over the dashboard).
        $advanced = get_option('dpemail_advanced_options', []);
        $skip_default = !empty($advanced['skip_domain_match']);
        if (apply_filters('dpemail_skip_domain_match', $skip_default, $raw_data)) {
            return true;
        }

        $expected = $this->site_host();
        if ($expected === '') {
            return true;
        }

        $candidates = [];

        $from = $raw_data['event_data']['from'] ?? null;
        if (\is_array($from)) {
            foreach ($from as $f) {
                if (\is_string($f)) {
                    $candidates[] = $f;
                }
            }
        } elseif (\is_string($from)) {
            $candidates[] = $from;
        }

        if (!empty($raw_data['message_id']) && \is_string($raw_data['message_id'])) {
            $candidates[] = $raw_data['message_id'];
        }

        if (empty($candidates)) {
            return true;
        }

        $expected_lc = strtolower($expected);
        foreach ($candidates as $c) {
            if (stripos((string) $c, $expected_lc) !== false) {
                return true;
            }
        }

        return false;
    }

    private function store_webhook_event(array $sanitized_data, $raw_data): WP_Error|true
    {
        global $wpdb;

        $table_name = TableResolver::get('events');

        // Check if table exists
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") !== $table_name) {
            return new WP_Error('table_not_found', 'Events table not found');
        }

        // Get original email data if exists
        $original_email = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT recipient, subject FROM $table_name
                WHERE email_id = %s AND event_type = 'sent'
                LIMIT 1",
                $sanitized_data['email_id'],
            ),
        );

        $recipient = $sanitized_data['recipient'] ?: ($original_email->recipient ?? '');
        $subject = $original_email->subject ?? '';

        $result = $wpdb->insert(
            $table_name,
            [
                'email_id' => $sanitized_data['email_id'],
                'event_type' => $sanitized_data['event_type'],
                'event_data' => wp_json_encode($raw_data),
                'recipient' => $recipient,
                'subject' => $subject,
                'created_at' => date('Y-m-d H:i:s', $sanitized_data['timestamp']),
                'processed_at' => current_time('mysql'),
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s'],
        );

        if ($result === false) {
            return new WP_Error('database_error', 'Failed to store webhook event: ' . $wpdb->last_error);
        }

        return true;
    }

    private function process_event_actions(array $data): void
    {
        switch ($data['event_type']) {
            case 'bounced':
                $this->handle_bounce($data);
                break;

            case 'complained':
                $this->handle_complaint($data);
                break;

            case 'unsubscribed':
                $this->handle_unsubscribe($data);
                break;

            case 'opened':
                $this->handle_open($data);
                break;

            case 'clicked':
                $this->handle_click($data);
                break;

            case 'deferred':
                // Temporary delivery failure — mail server busy or rate-limiting.
                // Stored in the events table for reporting but no subscriber action taken,
                // since the sending server will retry and the email may still be delivered.
                $this->logger->info('Email deferred', [
                    'email_id'  => $data['email_id'],
                    'recipient' => $data['recipient'],
                    'reason'    => $data['reason'] ?? '',
                ]);
                do_action('dpemail_webhook_deferred', $data);
                break;
        }

        // Attempt to reconcile newsletter status on any engagement/delivery-related event
        $this->reconcile_newsletter_status_for_email($data['email_id']);
    }

    private function handle_bounce(array $data): void
    {
        // Mark email as bounced and potentially suppress future emails
        $this->logger->info('Email bounced', [
            'email_id' => $data['email_id'],
            'recipient' => $data['recipient'],
            'reason' => $data['reason'],
        ]);

        // Allow other plugins to handle bounces (new + legacy hooks)
        do_action('dpemail_webhook_bounced', $data);
        do_action('dpemail_email_bounced', $data['recipient'], $data);
    }

    private function handle_complaint(array $data): void
    {
        // Handle spam complaints
        $this->logger->warning('Spam complaint received', [
            'email_id' => $data['email_id'],
            'recipient' => $data['recipient'],
        ]);

        // Allow other plugins to handle complaints
        do_action('dpemail_webhook_complained', $data);
        do_action('dpemail_spam_complaint', $data);
    }

    private function handle_unsubscribe(array $data): void
    {
        // Handle unsubscribe requests
        $this->logger->info('Unsubscribe request', [
            'email_id' => $data['email_id'],
            'recipient' => $data['recipient'],
        ]);

        // Allow other plugins to handle unsubscribes (new + legacy hooks)
        do_action('dpemail_webhook_unsubscribed', $data);
        do_action('dpemail_unsubscribe', $data);
    }

    private function handle_open(array $data): void
    {
        // Track email opens
        $this->logger->debug('Email opened', [
            'email_id' => $data['email_id'],
            'recipient' => $data['recipient'],
        ]);

        do_action('dpemail_webhook_opened', $data);
        do_action('dpemail_email_opened', $data['recipient'], $data);
    }

    private function handle_click(array $data): void
    {
        // Track link clicks
        $this->logger->debug('Link clicked', [
            'email_id' => $data['email_id'],
            'recipient' => $data['recipient'],
            'url' => $data['url'],
        ]);

        do_action('dpemail_webhook_clicked', $data);
        do_action('dpemail_link_clicked', $data);
    }

    /**
     * Get webhook endpoint URL
     */
    public function get_webhook_url()
    {
        return rest_url('dpemail/v1/webhook');
    }

    /**
     * After receiving events for a specific email_id, try to flip the parent
     * newsletter post status out of 'sending' when no pending queue items remain.
     */
    private function reconcile_newsletter_status_for_email($email_id): void
    {
        global $wpdb;
        if (empty($email_id)) {
            return;
        }
        $queue_table = TableResolver::get('queue');
        $events_table = TableResolver::get('events');

        // Find the related newsletter_id
        $newsletter_id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT newsletter_id FROM $queue_table WHERE email_id = %s LIMIT 1",
            $email_id,
        ));
        if ($newsletter_id === 0) {
            return;
        }

        // Only reconcile if the post is currently 'sending'
        $post = get_post($newsletter_id);
        if (!$post || $post->post_type !== 'dpemail_newsletter' || $post->post_status !== 'sending') {
            return;
        }

        // If there are still pending items, do nothing
        $pending = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $queue_table WHERE newsletter_id = %d AND status = 'pending'",
            $newsletter_id,
        ));
        if ($pending > 0) {
            return;
        }

        // Evaluate completion using queue rows first
        $sent = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $queue_table WHERE newsletter_id = %d AND status = 'sent'",
            $newsletter_id,
        ));
        $failed = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $queue_table WHERE newsletter_id = %d AND status = 'failed'",
            $newsletter_id,
        ));

        // If queue doesn’t reflect final state, infer from events
        if ($sent === 0 && $failed === 0) {
            $delivered = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $events_table e
                 JOIN $queue_table q ON q.email_id = e.email_id
                 WHERE q.newsletter_id = %d AND e.event_type IN ('delivered','opened','clicked')",
                $newsletter_id,
            ));
            $bounced = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $events_table e
                 JOIN $queue_table q ON q.email_id = e.email_id
                 WHERE q.newsletter_id = %d AND e.event_type IN ('bounced','failed','rejected')",
                $newsletter_id,
            ));

            if ($delivered > 0) {
                // Mark any lingering queue rows as sent
                $wpdb->query($wpdb->prepare(
                    "UPDATE $queue_table q
                     JOIN $events_table e ON e.email_id = q.email_id
                     SET q.status = 'sent'
                     WHERE q.newsletter_id = %d AND q.status = 'pending' AND e.event_type IN ('delivered','opened','clicked')",
                    $newsletter_id,
                ));
                $sent = $delivered; // treat deliveries as sent
            }
            if ($bounced > 0) {
                $failed = $bounced;
            }
        }

        // Decide final post status
        if ($sent > 0 || $failed > 0) {
            $final = ($failed > $sent) ? 'failed' : 'publish';
            wp_update_post([
                'ID' => $newsletter_id,
                'post_status' => $final,
            ]);
            $this->logger->info('Reconciled newsletter from webhook events', [
                'newsletter_id' => $newsletter_id,
                'final_status' => $final,
                'sent' => $sent,
                'failed' => $failed,
            ]);
        }
    }

    /**
     * Test webhook endpoint
     */
    public function test_webhook(): array
    {
        $test_data = [
            'email_id' => 'test-' . uniqid(),
            'event_type' => 'delivered',
            'recipient' => get_option('admin_email'),
            'timestamp' => time(),
        ];

        $provider_name = $this->email_service->get_provider_name();
        if ($provider_name === 'maileroo') {
            $stored = get_option('dpemail_secret_maileroo_webhook_secret', '');
            $webhook_secret = \is_string($stored) && $stored !== ''
                ? \DpemailWP\Utils\Encryption::decrypt($stored)
                : '';
        } else {
            $webhook_secret = get_option('dpemail_wp_webhook_secret');
        }
        $payload = wp_json_encode($test_data);
        $signature = 'sha256=' . hash_hmac('sha256', $payload, (string) $webhook_secret);

        $response = wp_remote_post($this->get_webhook_url(), [
            'body' => $payload,
            'headers' => [
                'Content-Type' => 'application/json',
                ($provider_name === 'maileroo' ? 'X-Maileroo-Signature' : 'X-Emailit-Signature') => $signature,
            ],
        ]);

        if (is_wp_error($response)) {
            return [
                'success' => false,
                'message' => 'Webhook test failed: ' . $response->get_error_message(),
            ];
        }

        $status_code = wp_remote_retrieve_response_code($response);

        return [
            'success' => $status_code === 200,
            'message' => $status_code === 200 ? 'Webhook test successful' : 'Webhook test failed with status: ' . $status_code,
            'status_code' => $status_code,
            'response_body' => wp_remote_retrieve_body($response),
        ];
    }

    /**
     * Normalize incoming webhook payloads from different providers to a common schema
     */
    private function normalize_webhook_data($payload): array
    {
        // Helper to fetch nested values using array paths
        $get = function ($keys, $default = '') use ($payload) {
            foreach ($keys as $key) {
                $value = $payload;
                foreach ((array) $key as $part) {
                    if (\is_array($value) && \array_key_exists($part, $value)) {
                        $value = $value[$part];
                    } elseif (\is_object($value) && isset($value->$part)) {
                        $value = $value->$part;
                    } else {
                        $value = null;
                        break;
                    }
                }
                if ($value !== null && $value !== '') {
                    return $value;
                }
            }
            return $default;
        };

        // Event type mapping and normalization
        $raw_event = $get([
            'event_type',
            'event',
            'type',
            ['data', 'event'],
            ['data', 'type'],
        ], '');
        $event_type = strtolower(trim((string) $raw_event));
        $aliases = [
            'open'        => 'opened',
            'click'       => 'clicked',
            'bounce'      => 'bounced',
            'rejected'    => 'bounced',
            'complaint'   => 'complained',
            'spam'        => 'complained',
            'unsubscribe' => 'unsubscribed',
        ];
        if (isset($aliases[$event_type])) {
            $event_type = $aliases[$event_type];
        }

        // Email/message identifier normalization
        $email_id = $get([
            'message_reference_id',  // Prioritize this for Maileroo
            'email_id',
            'message_id',
            'reference_id',
            ['message', 'id'],
            ['message', 'reference_id'],
            ['event_data', 'reference_id'],
        ], '');

        // Debug logging
        if (empty($email_id)) {
            $this->logger->warning('Email ID not found in webhook payload', [
                'payload_keys' => array_keys($payload),
            ]);
        }

        // Recipient/email normalization
        $recipient = $get([
            'recipient',
            'email',
            'to',
            ['event_data', 'to'],
            ['to', 'address'],
            ['message', 'to', 0, 'address'],
            ['data', 'email'],
        ], '');

        // Timestamp normalization (accept unix or date string)
        $timestamp_val = $get(['event_time', 'timestamp', 'ts', 'created_at', 'inserted_at', ['data', 'timestamp']], '');
        if (is_numeric($timestamp_val)) {
            $timestamp = (int) $timestamp_val;
        } elseif (!empty($timestamp_val)) {
            $parsed = strtotime((string) $timestamp_val);
            $timestamp = $parsed ?: time();
        } else {
            $timestamp = time();
        }

        // URL normalization for click events
        $url = $get(['original_url', 'url', 'link', 'link_url', ['event_data', 'original_url'], ['event_data', 'url'], ['event_data', 'link'], ['data', 'url'], ['data', 'link']], '');

        // Reason normalization for bounce/complaint
        $reason = $get(['reason', 'bounce_reason', 'error', 'description', ['data', 'reason']], '');

        return [
            'email_id' => $email_id,
            'event_type' => $event_type,
            'recipient' => $recipient,
            'timestamp' => $timestamp,
            'url' => $url,
            'reason' => $reason,
        ];
    }

    private function get_server_value(string $key, string $default = ''): string
    {
        if (!isset($_SERVER[$key])) {
            return $default;
        }

        return sanitize_text_field(wp_unslash((string) $_SERVER[$key]));
    }

    /**
     * Get recent webhook events for debugging
     */
    public function get_recent_events($limit = 50)
    {
        global $wpdb;

        $table_name = TableResolver::get('events');

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM $table_name
                WHERE event_type != 'system_error'
                ORDER BY created_at DESC
                LIMIT %d",
                $limit,
            ),
        );
    }
}
