<?php

declare(strict_types=1);

namespace DpemailWP\Services;

use DpemailWP\Api\MailerooClient;
use DpemailWP\Contracts\EmailServiceInterface;
use DpemailWP\Utils\Logger;
use Exception;

/**
 * Email Service Factory
 *
 * Factory class for creating email service instances based on configuration.
 * This allows easy switching between different email service providers.
 *
 * @since 2.0.0
 */
class EmailServiceFactory
{
    /**
     * Logger instance
     */
    private static ?Logger $logger = null;

    /**
     * Cached service instance
     */
    private static ?EmailServiceInterface $service_instance = null;

    /**
     * Available service providers
     */
    private static array $providers = [
        'maileroo' => MailerooClient::class,
    ];

    /**
     * Create email service instance based on settings
     *
     * @param string|null $provider_name Force specific provider (optional)
     * @return EmailServiceInterface
     * @throws Exception If provider is not supported
     */
    public static function create($provider_name = null)
    {
        if (self::$service_instance !== null && $provider_name === null) {
            return self::$service_instance;
        }

        if (!self::$logger) {
            self::$logger = new Logger();
        }

        // Determine which provider to use
        if ($provider_name === null) {
            $provider_name = self::get_configured_provider();
        }

        // Validate provider
        if (!isset(self::$providers[$provider_name])) {
            $error_msg = \sprintf('Unsupported email service provider: %s', $provider_name);
            self::$logger->error($error_msg, ['available_providers' => array_keys(self::$providers)]);
            throw new Exception($error_msg);
        }

        $provider_class = self::$providers[$provider_name];

        // Check if class exists
        if (!class_exists($provider_class)) {
            $error_msg = \sprintf('Email service provider class does not exist: %s', $provider_class);
            self::$logger->error($error_msg);
            throw new Exception($error_msg);
        }

        // Create instance
        try {
            $instance = new $provider_class();

            if (!$instance instanceof EmailServiceInterface) {
                $error_msg = \sprintf('Provider class %s does not implement EmailServiceInterface', $provider_class);
                self::$logger->error($error_msg);
                throw new Exception($error_msg);
            }

            // Cache the instance for reuse within this request
            self::$service_instance = $instance;

            return $instance;

        } catch (Exception $e) {
            self::$logger->error('Failed to create email service provider', [
                'provider' => $provider_name,
                'class' => $provider_class,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Get the configured email service provider from settings
     *
     * @return string Provider name
     */
    private static function get_configured_provider()
    {
        // Prefer new settings store
        $settings = get_option('dpemail_wp_settings', []);
        // Migrate legacy settings once if present. Secrets are routed to
        // their dedicated encrypted options, not the settings blob.
        if (empty($settings)) {
            $legacy = get_option('emailit_wp_settings', []);
            if (!empty($legacy)) {
                $settings = [
                    'email_provider' => $legacy['email_provider'] ?? null,
                ];
                update_option('dpemail_wp_settings', $settings, false);

                $legacy_secret_map = [
                    'maileroo_api_key' => 'dpemail_secret_maileroo_api_key',
                    'maileroo_webhook_secret' => 'dpemail_secret_maileroo_webhook_secret',
                    'emailit_api_key' => 'dpemail_secret_emailit_api_key',
                ];
                foreach ($legacy_secret_map as $legacy_key => $option_name) {
                    $value = $legacy[$legacy_key] ?? '';
                    if (!\is_string($value) || $value === '') {
                        continue;
                    }
                    $plain = \DpemailWP\Utils\Encryption::is_encrypted($value)
                        ? \DpemailWP\Utils\Encryption::decrypt($value)
                        : $value;
                    update_option($option_name, \DpemailWP\Utils\Encryption::encrypt($plain), false);
                }
            }
        }

        // Use explicit provider selection if set (PERFORMANCE IMPROVEMENT)
        if (!empty($settings['email_provider']) && self::is_provider_available($settings['email_provider'])) {
            return $settings['email_provider'];
        }

        // Fallback to automatic detection for backward compatibility
        // Check for Maileroo API key first (new provider)
        if (!empty(get_option('dpemail_secret_maileroo_api_key', ''))) {
            return 'maileroo';
        }

        // Check for legacy API key (still allowed if present in dedicated option)
        if (!empty(get_option('dpemail_secret_emailit_api_key', ''))) {
            return 'emailit';
        }

        // Default to Maileroo for new installations
        return 'maileroo';
    }

    /**
     * Register a new email service provider
     *
     * @param string $name Provider name
     * @param string $class_name Provider class name
     * @return bool Success
     */
    public static function register_provider($name, $class_name): bool
    {
        if (!class_exists($class_name)) {
            self::$logger && self::$logger->error('Cannot register provider with non-existent class', [
                'provider' => $name,
                'class' => $class_name,
            ]);
            return false;
        }

        self::$providers[$name] = $class_name;

        self::$logger && self::$logger->info('Email service provider registered', [
            'provider' => $name,
            'class' => $class_name,
        ]);

        return true;
    }

    /**
     * Get available providers
     *
     * @return array Provider names
     */
    public static function get_available_providers(): array
    {
        return array_keys(self::$providers);
    }

    /**
     * Check if a provider is available
     *
     * @param string $provider_name Provider name
     * @return bool Whether provider is available
     */
    public static function is_provider_available($provider_name): bool
    {
        return isset(self::$providers[$provider_name]) && class_exists(self::$providers[$provider_name]);
    }

    /**
     * Reset cached service instance (useful for testing)
     */
    public static function reset_instance(): void
    {
        self::$service_instance = null;
    }

    /**
     * Get service instance without creating new one
     *
     * @return EmailServiceInterface|null
     */
    public static function get_instance()
    {
        return self::$service_instance;
    }

    /**
     * Get provider display information for settings UI
     *
     * @return array Provider information
     */
    public static function get_provider_options(): array
    {
        return [
            'maileroo' => [
                'name' => 'maileroo',
                'display_name' => 'Maileroo',
                'description' => __('Modern email delivery service with advanced analytics and automation', 'dp-email-newsletter'),
                'recommended' => true,
                'features' => [
                    __('Advanced analytics', 'dp-email-newsletter'),
                    __('Automation workflows', 'dp-email-newsletter'),
                    __('High deliverability', 'dp-email-newsletter'),
                    __('Real-time tracking', 'dp-email-newsletter'),
                ],
            ],
        ];
    }

    /**
     * Get the currently selected provider name
     *
     * @return string Currently selected provider
     */
    public static function get_selected_provider(): string
    {
        $settings = get_option('dpemail_wp_settings', []);
        $selected = $settings['email_provider'] ?? self::get_configured_provider();
        // Force to maileroo if any legacy value remains
        if ($selected !== 'maileroo') {
            return 'maileroo';
        }
        return $selected;
    }

    /**
     * Validate provider selection and API key availability
     *
     * @param string $provider_name Provider to validate
     * @return array Validation result
     */
    public static function validate_provider_selection($provider_name): array
    {
        if (!self::is_provider_available($provider_name)) {
            return [
                'valid' => false,
                'message' => \sprintf(__('Provider "%s" is not available', 'dp-email-newsletter'), $provider_name),
            ];
        }

        $settings = get_option('dpemail_wp_settings', []);

        // Check if API key is configured for the selected provider
        $has_api_key = false;
        if ($provider_name === 'maileroo') {
            $has_api_key = !empty(get_option('dpemail_secret_maileroo_api_key', ''));
        } else {
            return [
                'valid' => false,
                'message' => __('Only Maileroo is supported in this version.', 'dp-email-newsletter'),
            ];
        }

        if (!$has_api_key) {
            return [
                'valid' => false,
                'message' => \sprintf(__('No API key configured for %s', 'dp-email-newsletter'), $provider_name),
            ];
        }

        return [
            'valid' => true,
            'message' => \sprintf(__('%s is ready to use', 'dp-email-newsletter'), ucfirst($provider_name)),
        ];
    }
}
