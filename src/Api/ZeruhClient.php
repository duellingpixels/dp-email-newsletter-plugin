<?php

declare(strict_types=1);

namespace DpemailWP\Api;

use DpemailWP\Utils\Encryption;
use DpemailWP\Utils\Logger;
use Exception;
use WP_Error;

/**
 * Zeruh Email Verification API Client
 *
 * Handles all interactions with the Zeruh API for email verification.
 *
 * @since 3.0.0
 */
class ZeruhClient
{
    private const TIMEOUT = 20; // Match Zeruh default timeout
    private const MAX_RETRIES = 2;

    /**
     * API key for authentication
     *
     * @var string
     */
    private $api_key;

    /**
     * API base URL
     *
     * @var string
     */
    private $api_base_url;

    /**
     * Logger instance
     */
    private Logger $logger;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->logger = new Logger();
        $this->api_key = $this->get_encrypted_api_key();
        $this->api_base_url = $this->normalize_endpoint(
            (string) get_option('dpemail_zeruh_api_endpoint', 'https://api.zeruh.com/v1')
        );
    }

    /**
     * Verify an email address
     *
     * @param string $email Email address to verify
     * @param string|null $ip_address Optional user IP address for VPN/proxy detection
     * @param int $timeout Optional timeout in seconds (5-120)
     * @return array|WP_Error Verification result or error
     */
    public function verify_email($email, $ip_address = null, $timeout = null)
    {
        $this->logger->info('verify_email called - API key check', [
            'api_key_empty' => empty($this->api_key),
            'api_key_isset' => $this->api_key !== null,
            'api_key_length' => \strlen($this->api_key ?? ''),
            'api_key_preview' => empty($this->api_key) ? 'EMPTY' : substr($this->api_key, 0, 10) . '...',
        ]);

        if (empty($this->api_key)) {
            $this->logger->error('API key is empty in verify_email!', [
                'api_key_var' => var_export($this->api_key, true),
            ]);
            return new WP_Error('no_api_key', 'Zeruh API key not configured');
        }

        // Validate email format
        if (empty($email) || !is_email($email)) {
            return new WP_Error('invalid_email', 'Invalid email address format');
        }

        // Build request parameters
        $params = [
            'api_key' => $this->api_key,
            'email_address' => $email,
        ];

        if ($ip_address) {
            $params['ip_address'] = $ip_address;
        }

        if ($timeout && $timeout >= 5 && $timeout <= 120) {
            $params['timeout'] = $timeout;
        }

        // Build URL with query parameters (API key included in URL)
        $url = $this->api_base_url . '/verify?' . http_build_query($params);

        // Make API request
        $result = $this->make_request_with_retries('GET', $url);

        if (is_wp_error($result)) {
            $this->logger->error('Email verification failed', [
                'email' => $email,
                'error' => $result->get_error_message(),
            ]);
            return $result;
        }

        $this->logger->info('Email verified', [
            'email' => $email,
            'status' => $result['status'] ?? 'unknown',
            'valid' => $result['format_valid'] ?? false,
        ]);

        return $result;
    }

    /**
     * Verify multiple emails (sequential verification since Zeruh doesn't support batch)
     *
     * @param array $emails Array of email addresses to verify
     * @return array Array of verification results indexed by email
     */
    public function batch_verify($emails): WP_Error|array
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Zeruh API key not configured');
        }

        $results = [];

        foreach ($emails as $email) {
            $result = $this->verify_email($email);
            $results[$email] = $result;

            // Small delay to respect rate limits (30 req/sec = ~33ms between requests)
            usleep(35000); // 35ms delay to be safe
        }

        return $results;
    }

    /**
     * Get account information
     *
     * @return array|WP_Error Account data or error
     */
    public function get_account_info()
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'Zeruh API key not configured');
        }

        // Include API key in query parameters
        $url = $this->api_base_url . '/account?' . http_build_query(['api_key' => $this->api_key]);
        $result = $this->make_request('GET', $url);

        if (is_wp_error($result)) {
            $this->logger->error('Failed to get Zeruh account info', [
                'error' => $result->get_error_message(),
            ]);
            return $result;
        }

        return $result;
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
                'message' => 'No API key configured. Please enter your Zeruh API key in the settings.',
            ];
        }

        // Test connection by getting account info
        $result = $this->get_account_info();

        if (is_wp_error($result)) {
            $error_code = $result->get_error_code();
            $error_message = $result->get_error_message();

            if ($error_code === 'unauthorized') {
                $error_message = 'Invalid API key. Please check your Zeruh API key.';
            } elseif ($error_code === 'forbidden') {
                $error_message = 'Access denied. Please verify your API key has the correct permissions.';
            }

            return [
                'success' => false,
                'message' => $error_message,
            ];
        }

        $credits = ($result['data']['permanent_credits'] ?? 0) + ($result['data']['recurring_credits'] ?? 0);

        return [
            'success' => true,
            'message' => \sprintf(
                'API connection successful! Account: %s (%d credits available)',
                $result['data']['full_name'] ?? 'Unknown',
                $credits,
            ),
            'account_data' => $result['data'] ?? [],
        ];
    }

    /**
     * Make HTTP request with retries
     *
     * @param string $method HTTP method
     * @param string $url Request URL
     * @return array|WP_Error Response or error
     */
    private function make_request_with_retries(string $method, string $url)
    {
        $last_error = null;

        for ($attempt = 1; $attempt <= self::MAX_RETRIES; $attempt++) {
            $response = $this->make_request($method, $url);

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
     * Make HTTP request to Zeruh API
     *
     * @param string $method HTTP method
     * @param string $url Request URL
     * @return array|WP_Error Response or error
     */
    private function make_request($method, $url)
    {
        $this->logger->info('Zeruh API Request - API Key Status', [
            'api_key_set' => !empty($this->api_key),
            'api_key_length' => \strlen($this->api_key ?? ''),
            'api_key_preview' => empty($this->api_key) ? 'EMPTY' : substr($this->api_key, 0, 10) . '...',
        ]);

        $args = [
            'method' => $method,
            'timeout' => self::TIMEOUT,
            'headers' => [
                'X-Api-Key' => $this->api_key,
                'Accept' => 'application/json',
                'User-Agent' => 'DpemailWP/' . DPEMAIL_WP_VERSION,
            ],
        ];

        $this->logger->info('Zeruh API Request Headers', [
            'url' => $url,
            'method' => $method,
            'X-Api-Key' => empty($this->api_key) ? 'EMPTY' : substr($this->api_key, 0, 15) . '...',
            'X-Api-Key-Length' => \strlen($this->api_key ?? ''),
        ]);

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            $this->logger->error('Zeruh API WP Error', [
                'error' => $response->get_error_message(),
                'url' => $url,
                'method' => $method,
            ]);
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $response_headers = wp_remote_retrieve_headers($response);

        $this->logger->info('Zeruh API Response', [
            'status_code' => $status_code,
            'body_length' => \strlen($body),
            'body_preview' => substr($body, 0, 200),
            'content_type' => $response_headers['content-type'] ?? 'unknown',
        ]);

        // Handle different HTTP status codes
        if ($status_code >= 400) {
            $error_data = [
                'status_code' => $status_code,
                'body' => $body,
            ];

            $decoded_body = json_decode($body, true);
            $error_message = $decoded_body['message'] ?? 'Unknown API error';

            if ($status_code === 401 || $status_code === 403) {
                return new WP_Error('unauthorized', $error_message, $error_data);
            }

            if ($status_code === 429) {
                return new WP_Error('rate_limit', 'Rate limit exceeded. Please try again later.', $error_data);
            }

            if ($status_code >= 500) {
                return new WP_Error('server_error', 'Zeruh server error: ' . $error_message, $error_data);
            }

            return new WP_Error('api_error', $error_message, $error_data);
        }

        // Parse JSON response
        $decoded_response = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return new WP_Error('json_error', 'Failed to decode API response: ' . json_last_error_msg());
        }

        // Check for API-level errors
        if (isset($decoded_response['success']) && $decoded_response['success'] === false) {
            $error_message = $decoded_response['message'] ?? 'API request failed';
            return new WP_Error('api_error', $error_message, $decoded_response);
        }

        return $decoded_response;
    }

    /**
     * Normalize a stored endpoint URL to a clean base URL with no trailing path components.
     * Handles the doubled-base-URL bug where the DB stores e.g. https://host/v1https://host/v1.
     */
    private function normalize_endpoint(string $raw): string
    {
        $parsed = parse_url($raw);

        if (empty($parsed['host'])) {
            return 'https://api.zeruh.com/v1';
        }

        $scheme = $parsed['scheme'] ?? 'https';
        $host   = $parsed['host'];
        $path   = $parsed['path'] ?? '';

        // Strip any embedded URL from the path (catches doubled base URL)
        $path = preg_replace('#https?://.*$#i', '', $path);
        // Strip endpoint-specific suffixes
        $path = preg_replace('#/(verify|account)(\?.*)?$#', '', (string) $path);
        $path = rtrim((string) $path, '/');

        return $scheme . '://' . $host . $path;
    }

    /**
     * Get encrypted API key from WordPress options
     *
     * @return string Decrypted API key or empty string
     */
    private function get_encrypted_api_key(): string
    {
        $encrypted_key = get_option('dpemail_zeruh_api_key');

        if (empty($encrypted_key)) {
            // No key configured — this is expected when Zeruh is not in use.
            return '';
        }

        try {
            $decrypted = Encryption::decrypt($encrypted_key);
            // Trim any whitespace
            $decrypted = trim((string) $decrypted);

            // Check if decryption actually worked (decrypted value should be different from encrypted)
            if ($decrypted === $encrypted_key) {
                $this->logger->error('Zeruh API key decryption failed - returned encrypted value');
                return '';
            }

            // Validate the decrypted key looks like a real API key (alphanumeric, reasonable length)
            if (!preg_match('/^[a-zA-Z0-9]+$/', $decrypted)) {
                $this->logger->error('Decrypted Zeruh API key has invalid format');
                return '';
            }

            $this->logger->debug('Zeruh API key decrypted successfully');
            return $decrypted;
        } catch (Exception $e) {
            $this->logger->error('Failed to decrypt Zeruh API key', [
                'error' => $e->getMessage(),
            ]);
            return '';
        }
    }

    /**
     * Parse verification result into standardized format
     *
     * @param array $result Raw API response
     * @return array Standardized verification data
     */
    public function parse_verification_result($result): array
    {
        if (is_wp_error($result)) {
            return [
                'is_valid' => false,
                'status' => 'error',
                'verification_status' => 'error',
                'is_disposable' => false,
                'is_role_account' => false,
                'smtp_valid' => false,
                'risk_score' => 100,
                'provider_response' => json_encode([
                    'error' => $result->get_error_message(),
                ]),
            ];
        }

        // The API returns data nested under 'result' key
        $data = $result['result'] ?? $result;
        $validation = $data['validation_details'] ?? [];

        return [
            'is_valid' => ($data['status'] ?? 'unknown') === 'deliverable',
            'status' => $data['status'] ?? 'unknown',
            'verification_status' => $data['status'] ?? 'unknown',
            'is_disposable' => !empty($validation['disposable']),
            'is_role_account' => !empty($validation['role']),
            'smtp_valid' => !empty($validation['smtp_check']),
            'risk_score' => 100 - ($data['score'] ?? 0), // Zeruh uses 0-100 where 100=good, we want 0-100 where 0=good
            'provider_response' => json_encode($result),
        ];
    }
}
