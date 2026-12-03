<?php

declare(strict_types=1);

namespace DpemailWP\Api;

use DpemailWP\Contracts\EmailServiceInterface;
use DpemailWP\Utils\Encryption;
use DpemailWP\Utils\Logger;
use SensitiveParameter;
use WP_Error;

/**
 * Maileroo API Client
 *
 * Handles all interactions with the Maileroo API for email delivery,
 * subscriber management, campaign creation, analytics, and webhooks.
 *
 * @since 2.0.0
 */
class MailerooClient implements EmailServiceInterface
{
    private const API_BASE_URL = 'https://smtp.maileroo.com/api/v2';
    private const TIMEOUT = 10;
    private const MAX_RETRIES = 3;

    /**
     * API key for authentication
     *
     * @var string
     */
    private $api_key;

    /**
     * Logger instance
     */
    private Logger $logger;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->api_key = $this->get_encrypted_api_key();
        $this->logger = new Logger();
    }

    /**
     * Send email via Maileroo API
     *
     * @param array $email_data Email data
     * @return array|WP_Error API response or error
     */
    public function send_email($email_data)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('emails');

        // Validate required fields - support comma-separated multiple recipients
        if (empty($email_data['to'])) {
            return new WP_Error('invalid_to_email', 'Invalid or missing recipient email address');
        }
        $to_list = \is_array($email_data['to'])
            ? array_map('trim', $email_data['to'])
            : array_map('trim', explode(',', (string) $email_data['to']));
        $to_list = array_values(array_filter($to_list, 'is_email'));
        if (empty($to_list)) {
            return new WP_Error('invalid_to_email', 'Invalid or missing recipient email address');
        }

        if (empty($email_data['from_email']) || !is_email($email_data['from_email'])) {
            return new WP_Error('invalid_from_email', 'Invalid or missing sender email address');
        }

        if (empty($email_data['subject'])) {
            return new WP_Error('missing_subject', 'Email subject is required');
        }

        if (empty($email_data['message'])) {
            return new WP_Error('missing_message', 'Email message content is required');
        }

        // Build payload according to Maileroo API v2 format
        $to_payload = array_map(fn($addr) => ['address' => $addr], $to_list);
        $payload = [
            'from' => [
                'address' => $email_data['from_email'],
            ],
            'to' => $to_payload,
            'subject' => $email_data['subject'],
            'html' => $email_data['message'],
        ];

        // Add from display name if provided
        if (!empty($email_data['from_name'])) {
            $payload['from']['display_name'] = sanitize_text_field($email_data['from_name']);
        }

        // Add plain text version if available
        if (!empty($email_data['text_message'])) {
            $payload['plain'] = $email_data['text_message'];
        }

        // Add reply-to if provided
        if (!empty($email_data['reply_to'])) {
            $payload['reply_to'] = [
                'address' => $email_data['reply_to'],
            ];
        }

        // Add custom headers if provided (filtering out system-reserved headers)
        if (!empty($email_data['headers']) && \is_array($email_data['headers'])) {
            $custom_headers = [];

            // System-reserved headers that Maileroo handles via dedicated payload fields
            $system_headers = ['From', 'To', 'Subject', 'Reply-To', 'CC', 'BCC', 'Content-Type'];

            foreach ($email_data['headers'] as $header) {
                if (empty($header)) {
                    continue;
                }

                // Handle string format headers: "Header-Name: value"
                if (\is_string($header)) {
                    // Check if it's a system-reserved header
                    $is_system_header = false;
                    foreach ($system_headers as $system_header) {
                        if (stripos($header, $system_header . ':') === 0) {
                            $is_system_header = true;

                            // Extract Reply-To if not already set in payload
                            if (stripos($header, 'Reply-To:') === 0 && empty($payload['reply_to'])) {
                                $replyto = $this->extract_reply_to_email($header);
                                if (is_email($replyto)) {
                                    $payload['reply_to'] = ['address' => $replyto];
                                }
                            }
                            break;
                        }
                    }

                    // Only add non-system headers
                    if (!$is_system_header) {
                        $header_pair = explode(':', $header, 2);
                        if (\count($header_pair) === 2) {
                            $header_name = trim($header_pair[0]);
                            $header_value = trim($header_pair[1]);
                            $custom_headers[$header_name] = $header_value;
                        }
                    }
                } elseif (\is_array($header) && isset($header['name'])) {
                    // Handle array format: ['name' => 'X-Custom', 'value' => 'value']
                    $header_name = $header['name'];
                    if (!\in_array($header_name, $system_headers, true)) {
                        $custom_headers[$header_name] = $header['value'] ?? '';
                    }
                }
            }

            // Only add headers array to payload if we have custom headers
            if ($custom_headers !== []) {
                $payload['headers'] = $custom_headers;
            }
        }

        // Handle attachments
        $this->logger->info('Attachment check', [
            'has_attachments' => !empty($email_data['attachments']),
            'raw_type'        => \gettype($email_data['attachments']),
            'raw_value'       => \is_string($email_data['attachments']) ? $email_data['attachments'] : wp_json_encode($email_data['attachments']),
        ]);
        if (!empty($email_data['attachments'])) {
            $prepared = $this->prepare_attachments($email_data['attachments']);
            $this->logger->info('Attachment preparation result', [
                'prepared_count' => \count($prepared),
            ]);
            $payload['attachments'] = $prepared;
        }

        // Open and click tracking is done by Maileroo and is switched by this
        // one flag. It follows the "Email Tracking" setting (on unless turned off).
        $payload['tracking'] = self::resolve_tracking($email_data, get_option('dpemail_wp_settings', []));

        // Reference_id for tracking (24-character hex string). Prefer a
        // caller-supplied deterministic value (enables idempotent retries and
        // dedupe-able events); fall back to a random id when none is provided.
        $payload['reference_id'] = !empty($email_data['reference_id'])
            ? (string) $email_data['reference_id']
            : $this->generate_reference_id();

        $response = $this->make_request_with_retries('POST', $endpoint, $payload);

        if (is_wp_error($response)) {
            $this->logger->error('Maileroo API request failed', [
                'endpoint' => $endpoint,
                'error' => $response->get_error_message(),
                'to' => $email_data['to'],
                'subject' => $email_data['subject'],
            ]);
            return $response;
        }

        $this->logger->info('Email sent successfully via Maileroo', [
            'reference_id' => $response['data']['reference_id'] ?? $payload['reference_id'],
            'to' => $email_data['to'],
            'subject' => $email_data['subject'],
        ]);

        // Return standardized response with email_id for compatibility
        return [
            'success' => $response['success'] ?? true,
            'email_id' => $response['data']['reference_id'] ?? $payload['reference_id'],
            'message' => $response['message'] ?? 'Email sent successfully',
        ];
    }

    /**
     * Pull a clean email address out of a raw "Reply-To: ..." header.
     *
     * Handles both "Reply-To: Name <email@example.org>" and "Reply-To: email@example.org".
     * Stripping only the angle brackets (the old approach) left the display
     * name glued to the address — e.g. "Name email@example.org" — which then
     * failed is_email() and silently dropped the header.
     */
    private function extract_reply_to_email(string $header): string
    {
        if (preg_match('/<([^>]+)>/', $header, $matches)) {
            return trim($matches[1]);
        }

        if (preg_match('/^Reply-To:\s*(.+)$/i', $header, $matches)) {
            return trim($matches[1]);
        }

        return '';
    }

    /**
     * Test API connection and authentication
     *
     * @return array Connection test results
     */
    public function test_connection(): array
    {
        if (empty($this->api_key)) {
            return [
                'success' => false,
                'message' => 'No API key configured. Please enter your Maileroo API key in the settings.',
            ];
        }

        // Test connection by making an invalid email request to validate API key
        // This will fail validation but confirm the API key is valid
        $endpoint = self::build_url('emails');
        $test_payload = [
            'from' => ['address' => 'invalid'],  // Invalid email to trigger validation error
            'to' => [['address' => 'invalid']],   // Invalid email to trigger validation error
            'subject' => 'API Connection Test',
            'html' => 'Test connection',
            'reference_id' => $this->generate_reference_id(),
        ];

        $result = $this->make_request('POST', $endpoint, $test_payload);

        if (!is_wp_error($result)) {
            // Unexpected success - API key is valid
            return [
                'success' => true,
                'message' => 'API connection successful! Your Maileroo integration is working.',
                'api_version' => 'v2',
            ];
        }

        $error_message = $result->get_error_message();
        $error_data = $result->get_error_data();

        // Provide specific error messages
        if ($result->get_error_code() === 'unauthorized') {
            $error_message = 'Invalid API key. Please check your Maileroo API key.';
        } elseif ($result->get_error_code() === 'forbidden') {
            $error_message = 'Access denied. Please verify your API key has the correct permissions.';
        } elseif ($result->get_error_code() === 'validation_error') {
            // Validation error means API key is valid but email format is invalid (expected)
            return [
                'success' => true,
                'message' => 'API connection successful! Your Maileroo integration is working.',
                'api_version' => 'v2',
            ];
        } elseif ($result->get_error_code() === 'api_error' && isset($error_data['status_code'])) {
            // Check if it's a 400 validation error (which also means API key is valid)
            if ($error_data['status_code'] === 400 && (
                str_contains((string) $error_message, 'email') ||
                str_contains((string) $error_message, 'address') ||
                str_contains((string) $error_message, 'invalid')
            )) {
                return [
                    'success' => true,
                    'message' => 'API connection successful! Your Maileroo integration is working.',
                    'api_version' => 'v2',
                ];
            }
            // Check if it's a 400 validation error (which also means API key is valid)
            if ($error_data['status_code'] === 404) {
                $error_message = 'API endpoint not found. Please verify the Maileroo API is accessible.';
            } else {
                $error_message = \sprintf('API Error (HTTP %d): %s', $error_data['status_code'], $error_message);
            }
        }

        return [
            'success' => false,
            'message' => $error_message,
            'debug_info' => $error_data ?? null,
        ];
    }

    /**
     * Get account information (delegates to test_connection for v2)
     *
     * @return array|WP_Error Account data or error
     */
    public function get_account_info(): WP_Error|array
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        // For v2 API, we use test_connection approach
        $test_result = $this->test_connection();

        if ($test_result['success']) {
            return [
                'success' => true,
                'message' => $test_result['message'],
                'api_version' => 'v2',
            ];
        }

        return new WP_Error('connection_failed', $test_result['message'], $test_result['debug_info'] ?? null);
    }

    /**
     * Get email events/statistics
     *
     * @param int $per_page Number of events per page
     * @param int $page Page number
     * @param string|null $type_filter Event type filter
     * @return array|WP_Error Events data or error
     */
    public function get_email_events($per_page = 25, $page = 1, $type_filter = null)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('events');
        $params = [
            'limit' => $per_page,
            'page' => $page,
        ];

        if ($type_filter) {
            $params['type'] = $type_filter;
        }

        $endpoint .= '?' . http_build_query($params);

        return $this->make_request('GET', $endpoint);
    }

    /**
     * Get specific email event by ID
     *
     * @param string $event_id Event ID
     * @return array|WP_Error Event data or error
     */
    public function get_email_event($event_id)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('events/') . $event_id;
        return $this->make_request('GET', $endpoint);
    }

    /**
     * Get list of audiences/lists
     *
     * @param int $per_page Number of audiences per page
     * @param int $page Page number
     * @param string|null $name_filter Name filter
     * @return array|WP_Error Audiences data or error
     */
    public function get_audiences($per_page = 25, $page = 1, $name_filter = null)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('lists');
        $params = [
            'limit' => $per_page,
            'page' => $page,
        ];

        if ($name_filter) {
            $params['name'] = $name_filter;
        }

        $endpoint .= '?' . http_build_query($params);

        return $this->make_request('GET', $endpoint);
    }

    /**
     * Get list of sending domains
     *
     * @param int $per_page Number of domains per page
     * @param int $page Page number
     * @param string|null $name_filter Name filter
     * @return array|WP_Error Domains data or error
     */
    public function get_sending_domains($per_page = 25, $page = 1, $name_filter = null)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('domains');
        $params = [
            'limit' => $per_page,
            'page' => $page,
        ];

        if ($name_filter) {
            $params['name'] = $name_filter;
        }

        $endpoint .= '?' . http_build_query($params);

        return $this->make_request('GET', $endpoint);
    }

    /**
     * Create a new sending domain
     *
     * @param string $domain_name Domain name
     * @return array|WP_Error Domain data or error
     */
    public function create_sending_domain($domain_name)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('domains');
        $payload = ['domain' => $domain_name];

        return $this->make_request('POST', $endpoint, $payload);
    }

    /**
     * Get specific sending domain details
     *
     * @param string $domain_id Domain ID
     * @return array|WP_Error Domain data or error
     */
    public function get_sending_domain($domain_id)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('domains/') . $domain_id;
        return $this->make_request('GET', $endpoint);
    }

    /**
     * Check DNS records for a sending domain
     *
     * @param string $domain_id Domain ID
     * @return array|WP_Error DNS check results or error
     */
    public function check_domain_dns($domain_id)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('domains/') . $domain_id . '/verify';
        return $this->make_request('POST', $endpoint);
    }

    /**
     * Delete a sending domain
     *
     * @param string $domain_id Domain ID
     * @return array|WP_Error Result or error
     */
    public function delete_sending_domain($domain_id)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('domains/') . $domain_id;
        return $this->make_request('DELETE', $endpoint);
    }

    /**
     * Create or update a subscriber
     *
     * @param array $subscriber_data Subscriber information
     * @return array|WP_Error Subscriber data or error
     */
    public function create_or_update_subscriber($subscriber_data)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('subscribers');

        $payload = [
            'email' => $subscriber_data['email'],
            'name' => ($subscriber_data['first_name'] ?? '') . ' ' . ($subscriber_data['last_name'] ?? ''),
            'subscribed' => ($subscriber_data['status'] ?? 'active') === 'active',
        ];

        if (isset($subscriber_data['custom_fields'])) {
            $payload['custom_fields'] = $subscriber_data['custom_fields'];
        }

        return $this->make_request('POST', $endpoint, $payload);
    }

    /**
     * Get subscriber by email or ID
     *
     * @param string $identifier Email address or subscriber ID
     * @return array|WP_Error Subscriber data or error
     */
    public function get_subscriber($identifier)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        // If identifier looks like an email, search by email
        if (is_email($identifier)) {
            $endpoint = self::build_url('subscribers?email=') . urlencode($identifier);
        } else {
            $endpoint = self::build_url('subscribers/') . $identifier;
        }

        return $this->make_request('GET', $endpoint);
    }

    /**
     * Unsubscribe a subscriber
     *
     * @param string $identifier Email address or subscriber ID
     * @return array|WP_Error Result or error
     */
    public function unsubscribe_subscriber($identifier)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('subscribers/') . $identifier . '/unsubscribe';
        return $this->make_request('POST', $endpoint);
    }

    /**
     * Create a campaign
     *
     * @param array $campaign_data Campaign information
     * @return array|WP_Error Campaign data or error
     */
    public function create_campaign($campaign_data)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('campaigns');

        $payload = [
            'name' => $campaign_data['name'],
            'subject' => $campaign_data['subject'],
            'html_content' => $campaign_data['html_content'],
            'from_email' => $campaign_data['from_email'],
            'from_name' => $campaign_data['from_name'],
        ];

        if (isset($campaign_data['text_content'])) {
            $payload['text_content'] = $campaign_data['text_content'];
        }

        if (isset($campaign_data['list_ids'])) {
            $payload['list_ids'] = $campaign_data['list_ids'];
        }

        return $this->make_request('POST', $endpoint, $payload);
    }

    /**
     * Send a campaign
     *
     * @param string $campaign_id Campaign ID
     * @param array $send_options Send options
     * @return array|WP_Error Result or error
     */
    public function send_campaign($campaign_id, $send_options = [])
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('campaigns/') . $campaign_id . '/send';

        $payload = [];
        if (isset($send_options['scheduled_at'])) {
            $payload['scheduled_at'] = $send_options['scheduled_at'];
        }

        return $this->make_request('POST', $endpoint, $payload);
    }

    /**
     * Get campaign statistics
     *
     * @param string $campaign_id Campaign ID
     * @return array|WP_Error Campaign stats or error
     */
    public function get_campaign_stats($campaign_id)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('campaigns/') . $campaign_id . '/stats';
        return $this->make_request('GET', $endpoint);
    }

    /**
     * Get templates
     *
     * @param int $per_page Number of templates per page
     * @param int $page Page number
     * @return array|WP_Error Templates data or error
     */
    public function get_templates($per_page = 25, $page = 1)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('templates');
        $params = [
            'limit' => $per_page,
            'page' => $page,
        ];

        $endpoint .= '?' . http_build_query($params);

        return $this->make_request('GET', $endpoint);
    }

    /**
     * Create a template
     *
     * @param array $template_data Template information
     * @return array|WP_Error Template data or error
     */
    public function create_template($template_data)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('templates');

        $payload = [
            'name' => $template_data['name'],
            'html_content' => $template_data['html_content'],
        ];

        if (isset($template_data['subject'])) {
            $payload['subject'] = $template_data['subject'];
        }

        return $this->make_request('POST', $endpoint, $payload);
    }

    /**
     * Get automation workflows
     *
     * @return array|WP_Error Workflows data or error
     */
    public function get_automations()
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('automations');
        return $this->make_request('GET', $endpoint);
    }

    /**
     * Create an automation workflow
     *
     * @param array $automation_data Automation information
     * @return array|WP_Error Automation data or error
     */
    public function create_automation($automation_data)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Maileroo API key not configured');
        }

        $endpoint = self::build_url('automations');
        return $this->make_request('POST', $endpoint, $automation_data);
    }

    /**
     * Verify webhook signature
     *
     * @param string $payload Raw webhook payload
     * @param string $signature Webhook signature
     * @param string $secret Webhook secret
     * @return bool Whether signature is valid
     */
    public function verify_webhook_signature(string $payload, string $signature, #[SensitiveParameter] string $secret): bool
    {
        if ($secret === '') {
            $this->logger->warning('Webhook verification failed: no secret configured');
            return false;
        }

        // Remove signature prefix if present
        $provided = str_replace(['sha256=', 'hmac-sha256='], '', $signature);

        // Compute expected signatures in common formats
        $expected_hex = hash_hmac('sha256', $payload, $secret, false); // hex string
        $expected_raw = hash_hmac('sha256', $payload, $secret, true);  // raw binary
        $expected_b64 = base64_encode($expected_raw);                  // base64

        // Accept if matches hex (case-insensitive) or base64
        $is_valid = hash_equals(strtolower($expected_hex), strtolower($provided))
            || hash_equals($expected_b64, $provided);

        if (!$is_valid) {
            $this->logger->warning('Webhook signature verification failed', [
                'provided_preview' => substr($provided, 0, 16),
                'expected_hex_preview' => substr($expected_hex, 0, 16),
                'expected_b64_preview' => substr($expected_b64, 0, 16),
            ]);
        }

        return $is_valid;
    }

    /**
     * Get service provider name
     *
     * @return string Service provider name
     */
    public function get_provider_name(): string
    {
        return 'maileroo';
    }

    /**
     * Get service provider display name
     *
     * @return string Service provider display name
     */
    public function get_provider_display_name(): string
    {
        return 'Maileroo';
    }

    /**
     * Join the API base address and a path with exactly one slash between them.
     */
    /**
     * Decide whether Maileroo should add its open pixel and rewrite links.
     *
     * A 'tracking' value on the email itself wins. Otherwise the "Email
     * Tracking" setting (dpemail_wp_settings['enable_tracking']) decides, and
     * a site that has never saved that setting gets tracking on.
     *
     * @param array<string, mixed> $email_data
     * @param mixed                $settings   The dpemail_wp_settings option.
     */
    public static function resolve_tracking(array $email_data, $settings): bool
    {
        if (\array_key_exists('tracking', $email_data) && $email_data['tracking'] !== null) {
            return (bool) $email_data['tracking'];
        }

        if (!\is_array($settings) || !\array_key_exists('enable_tracking', $settings)) {
            return true;
        }

        return !empty($settings['enable_tracking']);
    }

    public static function build_url(string $path): string
    {
        return rtrim(self::API_BASE_URL, '/') . '/' . ltrim($path, '/');
    }

    /**
     * Get API base URL
     *
     * @return string API base URL
     */
    public function get_api_base_url(): string
    {
        return self::API_BASE_URL;
    }

    /**
     * Check if the service supports a specific feature
     *
     * @param string $feature Feature name
     * @return bool Whether feature is supported
     */
    public function supports_feature($feature): bool
    {
        $supported_features = [
            'send_email',
            'campaigns',
            'templates',
            'subscribers',
            'lists',
            'automations',
            'analytics',
            'webhooks',
            'domains',
            'tracking',
        ];

        return \in_array($feature, $supported_features, true);
    }

    /**
     * Make HTTP request with retries
     *
     * @param string $method HTTP method
     * @param string $url Request URL
     * @param array|null $data Request data
     * @return array|WP_Error Response or error
     */
    private function make_request_with_retries(string $method, string $url, $data = null)
    {
        $last_error = null;

        for ($attempt = 1; $attempt <= self::MAX_RETRIES; $attempt++) {
            $response = $this->make_request($method, $url, $data);

            if (!is_wp_error($response)) {
                return $response;
            }

            $last_error = $response;

            // Don't retry on authentication errors
            $error_code = $response->get_error_code();
            if (\in_array($error_code, ['unauthorized', 'forbidden'], true)) {
                break;
            }

            // Wait before retry (exponential backoff)
            if ($attempt < self::MAX_RETRIES) {
                sleep(2 ** ($attempt - 1));
            }
        }

        return $last_error;
    }

    /**
     * Make HTTP request to Maileroo API
     *
     * @param string $method HTTP method
     * @param string $url Request URL
     * @param array|null $data Request data
     * @return array|WP_Error Response or error
     */
    private function make_request($method, $url, $data = null)
    {
        $args = [
            'method' => $method,
            'timeout' => self::TIMEOUT,
            'headers' => [
                'X-Api-Key' => $this->api_key,
                'Content-Type' => 'application/json',
                'User-Agent' => 'DpemailWP/' . DPEMAIL_WP_VERSION,
                'Accept' => 'application/json',
            ],
        ];

        if ($data && \in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            $args['body'] = wp_json_encode($data);
        }

        // Debug logging for email sending
        if (str_contains($url, '/emails') && $method === 'POST') {
            $this->logger->debug('Maileroo Send Request', [
                'url'      => $url,
                'method'   => $method,
                'from'     => $data['from']['address'] ?? '',
                'has_data' => !empty($data),
            ]);
        }

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            $this->logger->error('Maileroo API WP Error', [
                'error' => $response->get_error_message(),
                'url' => $url,
                'method' => $method,
            ]);
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        // Debug logging for responses
        if (str_contains($url, '/emails')) {
            $this->logger->debug('Maileroo Response', [
                'status_code' => $status_code,
                'has_body' => !empty($body),
            ]);
        }

        // Handle different HTTP status codes
        if ($status_code >= 400) {
            $error_data = [
                'status_code' => $status_code,
                'response_body' => $body,
            ];

            $decoded_body = json_decode($body, true);
            $error_message = $decoded_body['message'] ?? "API Error: {$status_code}";

            return match ($status_code) {
                401 => new WP_Error('unauthorized', 'Invalid API key: ' . $error_message, $error_data),
                403 => new WP_Error('forbidden', 'Access denied: ' . $error_message, $error_data),
                422 => new WP_Error('validation_error', 'Validation error: ' . $error_message, $error_data),
                429 => new WP_Error('rate_limit', 'Rate limit exceeded: ' . $error_message, $error_data),
                500, 502, 503, 504 => new WP_Error('server_error', 'Server error: ' . $error_message, $error_data),
                default => new WP_Error('api_error', $error_message, $error_data),
            };
        }

        $decoded_body = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return new WP_Error('invalid_response', 'Invalid JSON response from API');
        }

        return $decoded_body;
    }

    /**
     * Prepare attachments for Maileroo API
     *
     * @param array $attachments Attachments array
     * @return array Prepared attachments
     */
    private function prepare_attachments($attachments): array
    {
        // wp_mail() accepts a string (single path or newline-separated paths) or an array.
        // GFCommon::send_email() passes a raw string, which arrives here before WordPress
        // normalises it. Match WordPress's own normalization to avoid silent foreach failure.
        if (!\is_array($attachments)) {
            $attachments = explode("\n", str_replace("\r\n", "\n", (string) $attachments));
        }

        $prepared = [];
        $settings = get_option('dpemail_advanced_options', []);
        $max_size = $settings['max_attachment_size'] ?? 5242880; // 5MB default

        foreach ($attachments as $attachment) {
            if (\is_string($attachment)) {
                $file_path = $attachment;
            } elseif (\is_array($attachment) && isset($attachment[0])) {
                $file_path = $attachment[0];
            } else {
                continue;
            }

            $file_path = trim($file_path);

            if (!file_exists($file_path)) {
                $this->logger->warning('Attachment file not found', ['file' => $file_path]);
                continue;
            }

            $file_size = filesize($file_path);
            if ($file_size > $max_size) {
                $this->logger->warning('Attachment too large, skipping', [
                    'file'     => $file_path,
                    'size'     => $file_size,
                    'max_size' => $max_size,
                ]);
                continue;
            }

            $file_content = file_get_contents($file_path);
            if ($file_content === false) {
                $this->logger->warning('Failed to read attachment', ['file' => $file_path]);
                continue;
            }

            $prepared[] = [
                'file_name' => basename((string) $file_path),
                'content_type' => mime_content_type($file_path) ?: 'application/octet-stream',
                'content' => base64_encode($file_content),
                'inline' => false,
            ];

            // Limit to 3 attachments
            if (\count($prepared) >= 3) {
                break;
            }
        }

        return $prepared;
    }

    /**
     * Get encrypted API key from settings
     *
     * @return string Decrypted API key
     */
    private function get_encrypted_api_key()
    {
        // Secrets live in dedicated non-autoloaded encrypted options (see
        // Migration::migrate_to_2_1_0_extract_secrets). Read and decrypt.
        $encrypted_key = get_option('dpemail_secret_maileroo_api_key', '');

        if (empty($encrypted_key) || !\is_string($encrypted_key)) {
            return '';
        }

        // If value is somehow not encrypted yet (edge case), encrypt and save.
        if (!Encryption::is_encrypted($encrypted_key)) {
            update_option('dpemail_secret_maileroo_api_key', Encryption::encrypt($encrypted_key), false);
            return $encrypted_key;
        }

        return Encryption::decrypt($encrypted_key);
    }

    /**
     * Generate a 24-character hex string for reference_id
     * Similar to MongoDB ObjectId format
     *
     * @return string 24-character hex string
     */
    private function generate_reference_id(): string
    {
        // Generate 12 random bytes and convert to hex (24 characters)
        return bin2hex(random_bytes(12));
    }
}
