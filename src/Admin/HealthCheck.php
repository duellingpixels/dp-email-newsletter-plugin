<?php

declare(strict_types=1);

namespace DpemailWP\Admin;

use DpemailWP\Services\EmailServiceFactory;
use DpemailWP\Utils\Logger;
use Exception;

/**
 * Email Health Check System
 *
 * Performs daily automated health checks to ensure email API is working correctly.
 * Sends alert emails to admin if tests fail.
 */
class HealthCheck
{
    private Logger $logger;
    private $api_client;

    public const CRON_HOOK = 'dpemail_daily_health_check';
    public const LOG_OPTION = 'dpemail_health_check_log';
    public const SETTINGS_OPTION = 'dpemail_health_check_settings';

    public function __construct()
    {
        $this->logger = new Logger();
        $this->api_client = EmailServiceFactory::create();

        // Register cron hooks
        add_action(self::CRON_HOOK, $this->run_health_check(...));

        // Schedule cron on init if not already scheduled
        add_action('init', $this->maybe_schedule_health_check(...));

        // Add settings page hooks
        add_action('admin_init', $this->register_settings(...));
    }

    /**
     * Maybe schedule the health check if not already scheduled
     */
    public function maybe_schedule_health_check(): void
    {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            // Get configured time or default to 6 AM
            $settings = get_option(self::SETTINGS_OPTION, []);
            $check_time = $settings['check_time'] ?? '06:00';

            // Parse time and schedule for today or tomorrow.
            // strtotime() returns int|false; coerce to int so strict-typed callees
            // downstream (wp_date, wp_schedule_event) don't fatal if both parses fail.
            [$hour, $minute] = explode(':', (string) $check_time);
            $timestamp = (int) strtotime("today {$hour}:{$minute}");

            // If time has passed today, schedule for tomorrow
            if ($timestamp < time()) {
                $timestamp = (int) strtotime("tomorrow {$hour}:{$minute}");
            }

            wp_schedule_event($timestamp, 'daily', self::CRON_HOOK);

            $this->logger->info('Health check scheduled for ' . wp_date('Y-m-d H:i:s', $timestamp));
        }
    }

    /**
     * Run the health check
     */
    public function run_health_check()
    {
        $this->logger->info('Running daily health check...');

        $settings = get_option(self::SETTINGS_OPTION, []);
        $enabled = $settings['enabled'] ?? true;

        if (!$enabled) {
            $this->logger->info('Health check is disabled');
            return null;
        }

        $result = $this->perform_health_check();

        // Log the result
        $this->log_health_check_result($result);

        // Send alert if failed
        if (!$result['success']) {
            $this->send_failure_alert($result);
        }

        return $result;
    }

    /**
     * Perform the actual health check
     */
    private function perform_health_check(): array
    {
        $start_time = microtime(true);
        $result = [
            'timestamp' => current_time('mysql'),
            'success' => false,
            'message' => '',
            'details' => [],
            'duration' => 0,
        ];

        try {
            // Step 1: Test API connection
            $this->logger->info('Testing API connection...');
            $api_test = $this->api_client->test_connection();

            if (is_wp_error($api_test)) {
                throw new Exception('API connection failed: ' . $api_test->get_error_message());
            }

            $result['details']['api_connection'] = 'success';

            // Step 2: Send test email
            $this->logger->info('Sending test email...');
            $test_email = $this->send_test_email();

            if (is_wp_error($test_email)) {
                throw new Exception('Test email failed: ' . $test_email->get_error_message());
            }

            $result['details']['test_email'] = [
                'status' => 'sent',
                'email_id' => $test_email['email_id'] ?? 'unknown',
            ];

            // Step 3: Verify webhook endpoint is accessible
            $this->logger->info('Checking webhook endpoint...');
            $webhook_check = $this->check_webhook_endpoint();
            $result['details']['webhook'] = $webhook_check;

            // All checks passed
            $result['success'] = true;
            $result['message'] = 'All health checks passed successfully';

            $this->logger->info('Health check completed successfully');

        } catch (Exception $e) {
            $result['success'] = false;
            $result['message'] = $e->getMessage();
            $result['details']['error'] = $e->getMessage();

            $this->logger->error('Health check failed: ' . $e->getMessage());
        }

        $result['duration'] = round(microtime(true) - $start_time, 2);

        return $result;
    }

    /**
     * Send a test email
     */
    private function send_test_email()
    {
        $settings = get_option(self::SETTINGS_OPTION, []);
        $test_email = $settings['test_email'] ?? get_option('admin_email');

        $site_name = get_bloginfo('name');

        // Send from the configured default sender, not the admin email — the
        // admin address can live on a domain the sending key isn't verified
        // for (e.g. an ISP mailbox), which makes the health check fail even
        // though real sends configured with a proper From work fine.
        $global_settings = get_option('dpemail_wp_settings', []);
        $from_email = !empty($global_settings['default_from_email']) && is_email($global_settings['default_from_email'])
            ? $global_settings['default_from_email']
            : get_option('admin_email');
        $from_name = !empty($global_settings['default_from_name'])
            ? $global_settings['default_from_name']
            : $site_name;

        $email_data = [
            'to' => $test_email,
            'subject' => '[Health Check] ' . $site_name . ' - ' . current_time('Y-m-d H:i:s'),
            'message' => $this->get_health_check_email_content(),
            'from_email' => $from_email,
            'from_name' => $from_name,
        ];

        return $this->api_client->send_email($email_data);
    }

    /**
     * Get health check email content
     */
    private function get_health_check_email_content(): string
    {
        $site_name = get_bloginfo('name');
        $site_url = home_url();

        return \sprintf(
            '
<!DOCTYPE html>
<html>
<head>
    <title>Email Health Check</title>
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333;">
    <div style="max-width: 600px; margin: 0 auto; padding: 20px;">
        <h1 style="color: #0073aa;">✓ Email Health Check</h1>

        <p>This is an automated health check email from <strong>%s</strong>.</p>

        <div style="background: #e7f5e7; padding: 15px; border-left: 4px solid #4caf50; margin: 20px 0;">
            <p style="margin: 0;"><strong>Status:</strong> Email API is working correctly</p>
            <p style="margin: 10px 0 0 0;"><strong>Time:</strong> %s</p>
        </div>

        <p style="font-size: 14px; color: #666;">
            This email confirms that your WordPress site can successfully send emails through the configured email service.
            You will only receive alert emails if health checks fail.
        </p>

        <hr style="border: none; border-top: 1px solid #ddd; margin: 30px 0;">

        <p style="font-size: 12px; color: #999;">
            Sent from <a href="%s">%s</a><br>
            Daily Email Health Check System
        </p>
    </div>
</body>
</html>',
            $site_name,
            current_time('Y-m-d H:i:s'),
            $site_url,
            $site_name,
        );
    }

    /**
     * Check webhook endpoint accessibility
     */
    private function check_webhook_endpoint(): array
    {
        $webhook_url = rest_url('dpemail/v1/webhook');

        $response = wp_remote_head($webhook_url, [
            'timeout' => 5,
            'sslverify' => false, // For local testing
        ]);

        if (is_wp_error($response)) {
            return [
                'status' => 'error',
                'message' => $response->get_error_message(),
            ];
        }

        $status_code = wp_remote_retrieve_response_code($response);

        // 405 Method Not Allowed is expected for HEAD request on POST endpoint
        // 200 or 405 are both acceptable
        if (\in_array($status_code, [200, 405], true)) {
            return [
                'status' => 'accessible',
                'http_code' => $status_code,
            ];
        }

        return [
            'status' => 'warning',
            'http_code' => $status_code,
            'message' => 'Unexpected HTTP status code',
        ];
    }

    /**
     * Log health check result
     */
    private function log_health_check_result($result): void
    {
        // Get existing log (keep last 30 days)
        $log = get_option(self::LOG_OPTION, []);

        // Add new result
        $log[] = $result;

        // Keep only last 30 entries
        if (\count($log) > 30) {
            $log = \array_slice($log, -30);
        }

        update_option(self::LOG_OPTION, $log);
    }

    /**
     * Send failure alert email
     */
    private function send_failure_alert(array $result): void
    {
        $settings = get_option(self::SETTINGS_OPTION, []);
        $alert_email = $settings['alert_email'] ?? get_option('admin_email');

        $site_name = get_bloginfo('name');
        $site_url = home_url();

        $subject = '[ALERT] Email Health Check Failed - ' . $site_name;

        $message = \sprintf(
            '
<!DOCTYPE html>
<html>
<head>
    <title>Email Health Check Alert</title>
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333;">
    <div style="max-width: 600px; margin: 0 auto; padding: 20px;">
        <h1 style="color: #d32f2f;">⚠ Email Health Check Failed</h1>

        <p>The automated health check for <strong>%s</strong> has failed.</p>

        <div style="background: #ffebee; padding: 15px; border-left: 4px solid #d32f2f; margin: 20px 0;">
            <h3 style="margin-top: 0; color: #d32f2f;">Error Details:</h3>
            <p><strong>Time:</strong> %s</p>
            <p><strong>Error:</strong> %s</p>
            <p><strong>Duration:</strong> %s seconds</p>
        </div>

        <div style="background: #f9f9f9; padding: 15px; margin: 20px 0;">
            <h3 style="margin-top: 0;">Technical Details:</h3>
            <pre style="background: #fff; padding: 10px; overflow-x: auto;">%s</pre>
        </div>

        <p><strong>Recommended Actions:</strong></p>
        <ul>
            <li>Check your email service API credentials in <a href="%s/wp-admin/admin.php?page=dpemail-wp-settings">Newsletter Settings</a></li>
            <li>Verify your email service account status</li>
            <li>Review error logs for more details</li>
            <li>Test the connection manually from the settings page</li>
        </ul>

        <hr style="border: none; border-top: 1px solid #ddd; margin: 30px 0;">

        <p style="font-size: 12px; color: #999;">
            Sent from <a href="%s">%s</a><br>
            Daily Email Health Check System
        </p>
    </div>
</body>
</html>',
            $site_name,
            $result['timestamp'],
            esc_html($result['message']),
            $result['duration'],
            esc_html(print_r($result['details'], true)),
            $site_url,
            $site_url,
            $site_name,
        );

        // Send alert using wp_mail (fallback email system)
        wp_mail(
            $alert_email,
            $subject,
            $message,
            ['Content-Type: text/html; charset=UTF-8'],
        );

        $this->logger->info('Failure alert sent to ' . $alert_email);
    }

    /**
     * Register settings
     */
    public function register_settings(): void
    {
        register_setting('dpemail_wp_advanced', self::SETTINGS_OPTION, [
            'sanitize_callback' => $this->sanitize_health_check_settings(...),
        ]);
    }

    /**
     * Sanitize health check settings
     */
    public function sanitize_health_check_settings($input): array
    {
        $sanitized = [];

        $sanitized['enabled'] = !empty($input['enabled']);
        $sanitized['check_time'] = sanitize_text_field($input['check_time'] ?? '06:00');
        $sanitized['test_email'] = sanitize_email($input['test_email'] ?? get_option('admin_email'));
        $sanitized['alert_email'] = sanitize_email($input['alert_email'] ?? get_option('admin_email'));

        // Reschedule cron if time changed
        $old_settings = get_option(self::SETTINGS_OPTION, []);
        if (($old_settings['check_time'] ?? '06:00') !== $sanitized['check_time']) {
            wp_clear_scheduled_hook(self::CRON_HOOK);
        }

        return $sanitized;
    }

    /**
     * Get health check log
     */
    public static function get_log()
    {
        return get_option(self::LOG_OPTION, []);
    }

    /**
     * Get last check result
     */
    public static function get_last_check()
    {
        $log = self::get_log();
        return empty($log) ? null : end($log);
    }

    /**
     * Get health check settings
     */
    public static function get_settings()
    {
        return get_option(self::SETTINGS_OPTION, [
            'enabled' => true,
            'check_time' => '06:00',
            'test_email' => get_option('admin_email'),
            'alert_email' => get_option('admin_email'),
        ]);
    }

    /**
     * Trigger manual health check
     */
    public function trigger_manual_check()
    {
        return $this->run_health_check();
    }

    /**
     * Unschedule health check (for plugin deactivation)
     */
    public static function unschedule(): void
    {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        if ($timestamp) {
            wp_unschedule_event($timestamp, self::CRON_HOOK);
        }
    }
}
