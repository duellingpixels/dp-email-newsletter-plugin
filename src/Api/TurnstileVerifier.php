<?php

declare(strict_types=1);

namespace DpemailWP\Api;

use DpemailWP\Utils\Encryption;
use DpemailWP\Utils\Logger;
use Exception;

/**
 * Cloudflare Turnstile Verifier
 *
 * Handles server-side verification of Cloudflare Turnstile tokens
 * for spam protection on public forms.
 *
 * @since 3.0.0
 */
class TurnstileVerifier
{
    private const API_ENDPOINT = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    private const TIMEOUT = 10;

    /**
     * Secret key for verification
     *
     * @var string
     */
    private $secret_key;

    /**
     * Logger instance
     */
    private Logger $logger;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->secret_key = $this->get_secret_key();
        $this->logger = new Logger();
    }

    /**
     * Verify a Turnstile token
     *
     * @param string $token The response token from the Turnstile widget
     * @param string|null $remote_ip Optional user's IP address
     * @return array Verification result with 'success' and optional 'error_codes'
     */
    public function verify_token($token, $remote_ip = null): array
    {
        if (empty($this->secret_key)) {
            $this->logger->warning('Turnstile secret key not configured');
            return [
                'success' => false,
                'error' => 'Turnstile secret key not configured',
                'error_codes' => ['missing-secret-key'],
            ];
        }

        if (empty($token)) {
            $this->logger->warning('Turnstile token is empty');
            return [
                'success' => false,
                'error' => 'Missing Turnstile token',
                'error_codes' => ['missing-input-response'],
            ];
        }

        // Build request body
        $body = [
            'secret' => $this->secret_key,
            'response' => $token,
        ];

        if ($remote_ip) {
            $body['remoteip'] = $remote_ip;
        }

        // Make request to Turnstile verification endpoint
        $response = wp_remote_post(self::API_ENDPOINT, [
            'body' => $body,
            'timeout' => self::TIMEOUT,
            'headers' => [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'User-Agent' => 'DpemailWP/' . DPEMAIL_WP_VERSION,
            ],
        ]);

        if (is_wp_error($response)) {
            $this->logger->error('Turnstile verification request failed', [
                'error' => $response->get_error_message(),
            ]);
            return [
                'success' => false,
                'error' => 'Turnstile verification request failed: ' . $response->get_error_message(),
                'error_codes' => ['http-error'],
            ];
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $response_body = wp_remote_retrieve_body($response);

        if ($status_code !== 200) {
            $this->logger->error('Turnstile API returned non-200 status', [
                'status_code' => $status_code,
                'body' => $response_body,
            ]);
            return [
                'success' => false,
                'error' => 'Turnstile API error (HTTP ' . $status_code . ')',
                'error_codes' => ['api-error'],
            ];
        }

        $result = json_decode($response_body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error('Failed to parse Turnstile response', [
                'json_error' => json_last_error_msg(),
                'body' => $response_body,
            ]);
            return [
                'success' => false,
                'error' => 'Failed to parse Turnstile response',
                'error_codes' => ['json-parse-error'],
            ];
        }

        // Log verification result
        if ($result['success']) {
            $this->logger->info('Turnstile verification successful', [
                'challenge_ts' => $result['challenge_ts'] ?? null,
                'hostname' => $result['hostname'] ?? null,
            ]);
        } else {
            $this->logger->warning('Turnstile verification failed', [
                'error_codes' => $result['error-codes'] ?? [],
            ]);
        }

        // Return standardized result
        return [
            'success' => $result['success'] ?? false,
            'challenge_ts' => $result['challenge_ts'] ?? null,
            'hostname' => $result['hostname'] ?? null,
            'error_codes' => $result['error-codes'] ?? [],
            'action' => $result['action'] ?? null,
            'cdata' => $result['cdata'] ?? null,
        ];
    }

    /**
     * Check if Turnstile is configured and enabled
     *
     * @return bool True if Turnstile is configured
     */
    public function is_configured(): bool
    {
        $site_key = get_option('dpemail_turnstile_site_key');
        return !empty($this->secret_key) && !empty($site_key);
    }

    /**
     * Get site key for frontend widget
     *
     * @return string Site key or empty string
     */
    public function get_site_key()
    {
        return get_option('dpemail_turnstile_site_key', '');
    }

    /**
     * Get secret key from WordPress options
     *
     * @return string Secret key or empty string
     */
    private function get_secret_key()
    {
        $encrypted_key = get_option('dpemail_turnstile_secret_key', '');

        if (empty($encrypted_key)) {
            return '';
        }

        try {
            return Encryption::decrypt($encrypted_key);
        } catch (Exception $e) {
            $this->logger->error('Failed to decrypt Turnstile secret key', [
                'error' => $e->getMessage(),
            ]);
            return '';
        }
    }

    /**
     * Render Turnstile widget HTML
     *
     * @param array $attributes Optional widget attributes
     * @return string HTML for Turnstile widget
     */
    public function render_widget($attributes = []): string
    {
        if (!$this->is_configured()) {
            return '<!-- Turnstile not configured -->';
        }

        // Enqueue the Turnstile script
        $this->enqueue_script();

        $site_key = $this->get_site_key();
        $theme = $attributes['theme'] ?? 'light';
        $size = $attributes['size'] ?? 'normal';
        $tabindex = $attributes['tabindex'] ?? 0;

        $data_attrs = \sprintf(
            'data-sitekey="%s" data-theme="%s" data-size="%s" data-tabindex="%d"',
            esc_attr($site_key),
            esc_attr($theme),
            esc_attr($size),
            (int) $tabindex,
        );

        $html = \sprintf(
            '<div class="cf-turnstile" %s></div>',
            $data_attrs,
        );

        // Log site key for debugging (first 10 chars only)
        $this->logger->info('Turnstile widget rendered', [
            'site_key_preview' => substr($site_key, 0, 10) . '...',
            'current_domain' => isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : 'unknown',
            'theme' => $theme,
        ]);

        return $html;
    }

    /**
     * Enqueue Turnstile script
     *
     * @param bool $render_explicitly Whether to use explicit rendering
     */
    public function enqueue_script($render_explicitly = false): void
    {
        if (!$this->is_configured()) {
            return;
        }

        $script_url = 'https://challenges.cloudflare.com/turnstile/v0/api.js';

        if ($render_explicitly) {
            $script_url .= '?render=explicit';
        }

        wp_enqueue_script(
            'cloudflare-turnstile',
            $script_url,
            [],
            null,
            true,
        );

        // Cloudflare Rocket Loader rewrites script tags, which breaks Turnstile's
        // auto-render (the widget container stays empty and no token is issued).
        // data-cfasync="false" tells Rocket Loader to leave this script alone.
        add_filter('script_loader_tag', static function ($tag, $handle) {
            if ($handle === 'cloudflare-turnstile' && strpos($tag, 'data-cfasync') === false) {
                $tag = str_replace('<script ', '<script data-cfasync="false" ', $tag);
            }
            return $tag;
        }, 10, 2);
    }

    /**
     * Get error message for error code
     *
     * @param string $error_code Error code from Turnstile API
     * @return string Human-readable error message
     */
    public function get_error_message($error_code): string
    {
        $messages = [
            'missing-input-secret' => 'Turnstile secret key is missing',
            'invalid-input-secret' => 'Turnstile secret key is invalid',
            'missing-input-response' => 'Turnstile response token is missing',
            'invalid-input-response' => 'Turnstile response token is invalid or has expired',
            'bad-request' => 'The request was rejected because it was malformed',
            'timeout-or-duplicate' => 'The response token has already been validated or has expired',
            'internal-error' => 'An internal error occurred within Turnstile',
            'http-error' => 'Failed to connect to Turnstile verification service',
            'json-parse-error' => 'Failed to parse Turnstile response',
            'api-error' => 'Turnstile API returned an error',
        ];

        return $messages[$error_code] ?? 'Unknown Turnstile error';
    }
}
