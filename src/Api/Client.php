<?php

declare(strict_types=1);

namespace DpemailWP\Api;

use DpemailWP\Contracts\EmailServiceInterface;
use DpemailWP\Utils\Encryption;
use DpemailWP\Utils\Logger;
use SensitiveParameter;
use WP_Error;

class Client implements EmailServiceInterface
{
    private const API_BASE_URL = 'https://api.emailit.com/v1/';
    private const TIMEOUT = 10;
    private const MAX_RETRIES = 3;

    private $api_key;
    private Logger $logger;

    public function __construct()
    {
        $this->api_key = $this->get_encrypted_api_key();
        $this->logger = new Logger();
    }

    /**
     * Send email via API
     *
     * @param array $email_data {
     *     @type string $to Recipient email
     *     @type string $subject Email subject
     *     @type string $message Email body (HTML or plain text)
     *     @type string $from_email Sender email
     *     @type string $from_name Sender name
     *     @type array $headers Additional headers
     *     @type array $attachments File attachments (max 3, 5MB each)
     * }
     * @return array|WP_Error API response or error
     */
    public function send_email($email_data)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'emails';

        // Validate required fields first
        if (empty($email_data['to']) || !is_email($email_data['to'])) {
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

        // Format 'from' field according to Emailit API requirements
        $from_email = trim((string) $email_data['from_email']);
        $from_name = trim($email_data['from_name'] ?? '');

        // Emailit requires a name in the from field, so provide fallback
        if ($from_name === '' || $from_name === '0') {
            $from_name = 'WordPress'; // Default fallback name
        }

        // Sanitize the from name for Emailit - remove problematic characters
        $from_name = preg_replace('/[<>"\']/', '', $from_name); // Remove angle brackets and quotes
        $from_name = trim((string) $from_name);

        // Ensure from_name is not empty after sanitization
        if ($from_name === '' || $from_name === '0') {
            $from_name = 'WordPress';
        }

        // Always format as "Name <email@example.com>" for Emailit
        $from = $from_name . ' <' . $from_email . '>';

        $payload = [
            'from' => $from,  // Emailit API expects 'from', not separate fields
            'to' => $email_data['to'],
            'subject' => $email_data['subject'],
            'html' => $email_data['message'],
        ];

        // Add optional fields only if they exist and are not empty
        if (!empty($email_data['reply_to'])) {
            $payload['reply_to'] = $email_data['reply_to'];
        }

        // Only add headers if they're not empty - Emailit might reject empty headers
        if (!empty($email_data['headers']) && \is_array($email_data['headers']) && $email_data['headers'] !== []) {
            $payload['headers'] = $email_data['headers'];
        }

        // Add plain text version if available
        if (!empty($email_data['text_message'])) {
            $payload['text'] = $email_data['text_message'];
        }

        // Handle attachments
        if (!empty($email_data['attachments'])) {
            $payload['attachments'] = $this->prepare_attachments($email_data['attachments']);
        }

        $response = $this->make_request_with_retries('POST', $endpoint, $payload);

        if (is_wp_error($response)) {
            $this->logger->error('API request failed', [
                'endpoint' => $endpoint,
                'error' => $response->get_error_message(),
                'to' => $email_data['to'],
                'subject' => $email_data['subject'],
            ]);
        } else {
            $this->logger->info('Email sent successfully', [
                'email_id' => $response['email_id'] ?? 'unknown',
                'to' => $email_data['to'],
                'subject' => $email_data['subject'],
            ]);
        }

        return $response;
    }

    /**
     * Get account information and verify API key
     */
    public function get_account_info()
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'API key not configured');
        }

        // The correct endpoint according to Emailit docs is /v1/credentials
        // This will list all credentials and verify our API key works
        $endpoint = self::API_BASE_URL . 'credentials';
        // error_log('Testing Emailit API with endpoint: ' . $endpoint);

        $result = $this->make_request('GET', $endpoint);

        if (!is_wp_error($result)) {
            // error_log('Emailit API connection successful');
            return $result;
        }

        // error_log('Emailit API error: ' . $result->get_error_message());

        // If the main URL fails, try a simple test without any base path
        if ($result->get_error_code() === 'http_request_failed' ||
            $result->get_error_code() === 'http_request_timeout') {

            // Try the alternative approach - test basic connectivity first
            $basic_endpoint = 'https://api.emailit.com/v1/credentials';
            // error_log('Trying basic endpoint: ' . $basic_endpoint);

            $basic_result = $this->make_request('GET', $basic_endpoint);

            if (!is_wp_error($basic_result)) {
                return $basic_result;
            }

            return $basic_result;
        }

        return $result;
    }

    /**
     * Get email events (replaces stats functionality)
     */
    public function get_email_events($per_page = 25, $page = 1, $type_filter = null)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'events';
        $params = [
            'per_page' => $per_page,
            'page' => $page,
        ];

        if ($type_filter) {
            $params['filter[type]'] = $type_filter;
        }

        $endpoint .= '?' . http_build_query($params);

        return $this->make_request('GET', $endpoint);
    }

    /**
     * Get specific email event by ID
     */
    public function get_email_event($event_id)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'events/' . $event_id;
        return $this->make_request('GET', $endpoint);
    }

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

    private function make_request($method, $url, $data = null)
    {
        $args = [
            'method' => $method,
            'timeout' => self::TIMEOUT,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->api_key,
                'Content-Type' => 'application/json',
                'User-Agent' => 'EmailitWP/' . DPEMAIL_WP_VERSION,
                'Accept' => 'application/json',
            ],
        ];

        if ($data && \in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            $args['body'] = wp_json_encode($data);
        }

        // Debug logging for email sending (non-PII only)
        if (\defined('WP_DEBUG') && WP_DEBUG && str_contains((string) $url, '/emails') && $method === 'POST') {
            error_log('DpemailWP: Email send request to endpoint');
        }

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('Emailit API WP Error: ' . $response->get_error_message());
            }
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        // Handle different HTTP status codes
        if ($status_code >= 400) {
            $error_data = [
                'status_code' => $status_code,
                'response_body' => $body,
            ];

            return match ($status_code) {
                401 => new WP_Error('unauthorized', 'Invalid API key', $error_data),
                403 => new WP_Error('forbidden', 'Access denied', $error_data),
                429 => new WP_Error('rate_limit', 'Rate limit exceeded', $error_data),
                500, 502, 503, 504 => new WP_Error('server_error', 'Server error', $error_data),
                default => new WP_Error('api_error', "API Error: {$status_code}", $error_data),
            };
        }

        $decoded_body = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return new WP_Error('invalid_response', 'Invalid JSON response from API');
        }

        return $decoded_body;
    }

    /**
     * @return array<mixed, array<'content'|'content_type'|'filename', string>>
     */
    private function prepare_attachments($attachments): array
    {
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

            if (!file_exists($file_path)) {
                $this->logger->warning('Attachment file not found', ['file' => $file_path]);
                continue;
            }

            $file_size = filesize($file_path);
            if ($file_size > $max_size) {
                $this->logger->warning('Attachment too large', [
                    'file' => $file_path,
                    'size' => $file_size,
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
                'filename' => basename((string) $file_path),  // Emailit API expects 'filename'
                'content' => base64_encode($file_content),
                'content_type' => mime_content_type($file_path) ?: 'application/octet-stream',  // Emailit API expects 'content_type'
            ];

            // Limit to 3 attachments
            if (\count($prepared) >= 3) {
                break;
            }
        }

        return $prepared;
    }

    private function get_encrypted_api_key()
    {
        $encrypted_key = get_option('emailit_wp_api_key', '');

        if (empty($encrypted_key)) {
            return '';
        }

        // If key is not encrypted, encrypt it and save
        if (!Encryption::is_encrypted($encrypted_key)) {
            $encrypted = Encryption::encrypt($encrypted_key);
            update_option('emailit_wp_api_key', $encrypted, false);
            return $encrypted_key;
        }

        return Encryption::decrypt($encrypted_key);
    }

    /**
     * Test API connection
     */
    public function test_connection(): array
    {
        if (empty($this->api_key)) {
            return [
                'success' => false,
                'message' => 'No API key configured. Please enter your Emailit API key in the settings.',
            ];
        }

        $result = $this->get_account_info();

        if (is_wp_error($result)) {
            $error_message = $result->get_error_message();
            $error_data = $result->get_error_data();

            // Provide more specific error messages
            if ($result->get_error_code() === 'unauthorized') {
                $error_message = 'Invalid API key. Please check your Emailit API key.';
            } elseif ($result->get_error_code() === 'forbidden') {
                $error_message = 'Access denied. Please verify your API key has the correct permissions.';
            } elseif ($result->get_error_code() === 'api_error' && isset($error_data['status_code'])) {
                if ($error_data['status_code'] === 404) {
                    $error_message = 'API endpoint not found. Please verify the Emailit API is accessible.';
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

        return [
            'success' => true,
            'message' => 'API connection successful! Your Emailit integration is working.',
            'account_info' => $result,
        ];
    }

    /**
     * Get list of audiences
     */
    public function get_audiences($per_page = 25, $page = 1, $name_filter = null)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'audiences';
        $params = [
            'per_page' => $per_page,
            'page' => $page,
        ];

        if ($name_filter) {
            $params['filter[name]'] = $name_filter;
        }

        $endpoint .= '?' . http_build_query($params);

        return $this->make_request('GET', $endpoint);
    }

    /**
     * Get list of sending domains
     */
    public function get_sending_domains($per_page = 25, $page = 1, $name_filter = null)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'sending-domains';
        $params = [
            'per_page' => $per_page,
            'page' => $page,
        ];

        if ($name_filter) {
            $params['filter[name]'] = $name_filter;
        }

        $endpoint .= '?' . http_build_query($params);

        return $this->make_request('GET', $endpoint);
    }

    /**
     * Create a new sending domain
     */
    public function create_sending_domain($domain_name)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'sending-domains';
        $payload = ['name' => $domain_name];

        return $this->make_request('POST', $endpoint, $payload);
    }

    /**
     * Get specific sending domain details
     */
    public function get_sending_domain($domain_id)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'sending-domains/' . $domain_id;
        return $this->make_request('GET', $endpoint);
    }

    /**
     * Check DNS records for a sending domain
     */
    public function check_domain_dns($domain_id)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'sending-domains/' . $domain_id . '/check';
        return $this->make_request('POST', $endpoint);
    }

    /**
     * Delete a sending domain
     */
    public function delete_sending_domain($domain_id)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'sending-domains/' . $domain_id;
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
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'subscribers';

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
            return new WP_Error('no_api_key', 'API key not configured');
        }

        // If identifier looks like an email, search by email
        if (is_email($identifier)) {
            $endpoint = self::API_BASE_URL . 'subscribers?email=' . urlencode($identifier);
        } else {
            $endpoint = self::API_BASE_URL . 'subscribers/' . $identifier;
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
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'subscribers/' . $identifier . '/unsubscribe';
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
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'campaigns';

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
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'campaigns/' . $campaign_id . '/send';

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
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'campaigns/' . $campaign_id . '/stats';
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
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'templates';
        $params = [
            'per_page' => $per_page,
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
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'templates';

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
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'automations';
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
            return new WP_Error('no_api_key', 'API key not configured');
        }

        $endpoint = self::API_BASE_URL . 'automations';
        return $this->make_request('POST', $endpoint, $automation_data);
    }

    /**
     * Verify webhook signature (Emailit implementation)
     *
     * @param string $payload Raw webhook payload
     * @param string $signature Webhook signature
     * @param string $secret Webhook secret
     * @return bool Whether signature is valid
     */
    public function verify_webhook_signature(string $payload, string $signature, #[SensitiveParameter] string $secret): bool
    {
        if ($secret === '') {
            return false;
        }

        // Remove signature prefix if present
        $signature = str_replace(['sha256=', 'hmac-sha256='], '', $signature);

        $expected_signature = hash_hmac('sha256', $payload, $secret);

        return hash_equals($expected_signature, $signature);
    }

    /**
     * Get service provider name
     *
     * @return string Service provider name
     */
    public function get_provider_name(): string
    {
        return 'emailit';
    }

    /**
     * Get service provider display name
     *
     * @return string Service provider display name
     */
    public function get_provider_display_name(): string
    {
        return 'Emailit';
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
}
