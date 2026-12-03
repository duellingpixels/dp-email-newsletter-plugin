<?php

declare(strict_types=1);

namespace DpemailWP\Mail;

use DpemailWP\Utils\Logger;

class FallbackHandler
{
    private Logger $logger;
    private array $failure_counts;
    private ?Transport $transport;
    private const FAILURE_COUNTS_OPTION = 'dpemail_wp_failure_counts';
    private const LEGACY_FAILURE_COUNTS_OPTION = 'emailit_wp_failure_counts';

    public function __construct(?Transport $transport = null)
    {
        $this->logger = new Logger();
        $this->transport = $transport;

        $failure_counts = get_option(self::FAILURE_COUNTS_OPTION, null);
        if (!\is_array($failure_counts)) {
            $failure_counts = get_option(self::LEGACY_FAILURE_COUNTS_OPTION, []);
        }
        $this->failure_counts = \is_array($failure_counts) ? $failure_counts : [];
    }

    /**
     * Send email using WordPress default mail system
     */
    public function send($email_args)
    {
        $this->logger->info('Using fallback mail system', [
            'to' => $email_args['to'],
            'subject' => $email_args['subject'],
        ]);

        // Temporarily disable our transport instance to prevent recursion.
        $transport_filter_removed = false;
        if ($this->transport instanceof Transport) {
            $transport_filter_removed = remove_filter('pre_wp_mail', [$this->transport, 'short_circuit_wp_mail'], 10);
        }

        // Send via WordPress default
        $result = wp_mail(
            $email_args['to'],
            $email_args['subject'],
            $email_args['message'],
            $email_args['headers'] ?? [],
            $email_args['attachments'] ?? [],
        );

        // Re-enable our transport callback only if we actually removed it.
        if ($transport_filter_removed && $this->transport instanceof Transport) {
            add_filter('pre_wp_mail', [$this->transport, 'short_circuit_wp_mail'], 10, 2);
        }

        if ($result) {
            $this->logger->info('Fallback email sent successfully', [
                'to' => $email_args['to'],
                'subject' => $email_args['subject'],
            ]);
        } else {
            $this->logger->error('Fallback email failed', [
                'to' => $email_args['to'],
                'subject' => $email_args['subject'],
            ]);
        }

        return $result;
    }

    /**
     * Record API failure and determine if fallback should be used
     */
    public function record_failure($error_code = 'unknown'): void
    {
        $current_time = time();
        $window = 300; // 5 minute window

        // Clean old failure records
        $this->failure_counts = array_filter($this->failure_counts, fn($timestamp): bool => ($current_time - $timestamp) <= $window);

        // Add current failure
        $this->failure_counts[] = $current_time;

        // Save updated counts
        update_option(self::FAILURE_COUNTS_OPTION, $this->failure_counts, false);

        $this->logger->warning('API failure recorded', [
            'error_code' => $error_code,
            'recent_failures' => \count($this->failure_counts),
            'timestamp' => $current_time,
        ]);
    }

    /**
     * Check if fallback should be used based on recent failures
     */
    public function should_use_fallback($error = null): bool
    {
        $settings = get_option('dpemail_advanced_options', []);
        $fallback_enabled = $settings['fallback_enabled'] ?? true;
        $threshold = $settings['fallback_threshold'] ?? 3;

        if (!$fallback_enabled) {
            return false;
        }

        // Always use fallback for certain error types
        if ($error && is_wp_error($error)) {
            $error_code = $error->get_error_code();
            $always_fallback_codes = ['no_api_key', 'unauthorized', 'forbidden'];

            if (\in_array($error_code, $always_fallback_codes, true)) {
                $this->logger->info('Using fallback due to error type', ['error_code' => $error_code]);
                return true;
            }
        }

        // Check failure count threshold
        $recent_failures = \count($this->failure_counts);

        if ($recent_failures >= $threshold) {
            $this->logger->info('Using fallback due to failure threshold', [
                'recent_failures' => $recent_failures,
                'threshold' => $threshold,
            ]);
            return true;
        }

        return false;
    }

    /**
     * Reset failure counts (useful after successful API response)
     */
    public function reset_failures(): void
    {
        $this->failure_counts = [];
        update_option(self::FAILURE_COUNTS_OPTION, [], false);
    }

    /**
     * Get current failure statistics
     */
    public function get_failure_stats(): array
    {
        $current_time = time();
        $window = 300; // 5 minute window

        // Clean old failure records
        $recent_failures = array_filter($this->failure_counts, fn($timestamp): bool => ($current_time - $timestamp) <= $window);

        return [
            'recent_failures' => \count($recent_failures),
            'last_failure' => $recent_failures === [] ? null : max($recent_failures),
            'fallback_threshold' => get_option('dpemail_advanced_options', [])['fallback_threshold'] ?? 3,
            'fallback_enabled' => get_option('dpemail_advanced_options', [])['fallback_enabled'] ?? true,
        ];
    }

    /**
     * Test fallback functionality
     */
    public function test_fallback(): array
    {
        $test_email = [
            'to' => get_option('admin_email'),
            'subject' => 'Emailit WP Fallback Test',
            'message' => 'This is a test email sent through the fallback system.',
            'headers' => ['Content-Type: text/plain; charset=UTF-8'],
        ];

        $result = $this->send($test_email);

        return [
            'success' => $result,
            'message' => $result ? 'Fallback test successful' : 'Fallback test failed',
        ];
    }
}
