<?php

declare(strict_types=1);

namespace DpemailWP\Admin;

use DpemailWP\Database\Schema;
use DpemailWP\Database\TableResolver;
use DpemailWP\Services\EmailServiceFactory;
use DpemailWP\Subscriber\EngagementSettings;
use DpemailWP\Utils\Encryption;
use DpemailWP\Utils\Logger;
use DpemailWP\Utils\ThemeTokens;
use Exception;

class Settings
{
    private \DpemailWP\Utils\Logger $logger;
    private $api_client;
    private bool $should_init_color_picker = false;

    public function __construct()
    {
        $this->logger = new Logger();
        $this->api_client = EmailServiceFactory::create();

        // Register AJAX handlers
        add_action('wp_ajax_dpemail_test_api', $this->handle_test_api(...));
        add_action('wp_ajax_dpemail_test_email', $this->handle_test_email(...));
        // Domain management removed (not supported via current provider API)
        add_action('wp_ajax_dpemail_test_webhook', $this->handle_test_webhook(...));
        add_action('wp_ajax_dpemail_regenerate_webhook_secret', $this->handle_regenerate_webhook_secret(...));
        add_action('wp_ajax_dpemail_create_tables', $this->handle_create_tables(...));
        add_action('wp_ajax_dpemail_optimize_db', $this->handle_optimize_db(...));
        add_action('wp_ajax_dpemail_cleanup_old', $this->handle_cleanup_old(...));
        add_action('wp_ajax_dpemail_export_subscribers', $this->handle_export_subscribers(...));
        add_action('wp_ajax_dpemail_import_subscribers', $this->handle_import_subscribers(...));
        add_action('wp_ajax_dpemail_import_wp_users', $this->handle_import_wp_users(...));
        add_action('admin_action_dpemail_download_sample_csv', $this->handle_download_sample_csv(...));
        add_action('admin_action_dpemail_delete_legacy_options', $this->handle_delete_legacy_options(...));

        // Provider-specific AJAX handlers
        add_action('wp_ajax_dpemail_test_maileroo_connection', $this->handle_test_maileroo_connection(...));
        add_action('wp_ajax_dpemail_test_dpemail_connection', $this->handle_test_dpemail_connection(...));
        add_action('wp_ajax_dpemail_generate_webhook_secret', $this->handle_generate_webhook_secret(...));

        // Health check AJAX handler
        add_action('wp_ajax_dpemail_run_manual_health_check', $this->handle_manual_health_check(...));
        add_action('wp_ajax_dpemail_recalculate_engagement', $this->handle_recalculate_engagement(...));

        // Enqueue color picker on settings page
        add_action('admin_enqueue_scripts', $this->enqueue_settings_scripts(...));

        // Add footer script hook (will check page in the method itself)
        add_action('admin_footer', $this->init_color_picker_in_footer(...), 99);

        // Register WP-CLI command if available
        if (\defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('dpemail:health-check', $this->cli_health_check(...));
        }
    }

    public function enqueue_settings_scripts($hook): void
    {
        // Load on all Dpemail admin pages for consistent styling
        if (!str_contains((string) $hook, 'dpemail') && !str_contains((string) $hook, 'dp-email-newsletter')) {
            return;
        }

        // Enqueue unified admin CSS framework
        wp_enqueue_style(
            'dpemail-admin-common',
            plugin_dir_url(\dirname(__FILE__, 2)) . 'assets/css/admin-common.css',
            [],
            DPEMAIL_WP_VERSION,
        );

        // Enqueue WordPress color picker on settings page
        // WordPress hook format for submenu: {parent_slug}_page_{menu_slug}
        // Parent: 'dp-email-newsletter', Menu slug: 'dpemail-wp-settings'
        // Expected hook: 'dp-email-newsletter_page_dpemail-wp-settings'
        $current_page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $is_settings_page = (
            str_contains((string) $hook, 'dpemail-wp-settings') ||
            $hook === 'dp-email-newsletter_page_dpemail-wp-settings' ||
            $current_page === 'dpemail-wp-settings'
        );

        if ($is_settings_page) {
            wp_enqueue_media();
            // Use WordPress built-in method to add color picker support
            wp_enqueue_style('wp-color-picker');
            wp_enqueue_script('wp-color-picker');

            // Mark that we should initialize color picker in footer
            $this->should_init_color_picker = true;
        } else {
            $this->should_init_color_picker = false;
        }
    }

    public function add_admin_menu(): void
    {
        // Determine display name based on active provider
        $provider_name = $this->api_client->get_provider_display_name();
        $menu_title = \sprintf(__('Newsletter', 'dp-email-newsletter'), $provider_name);

        // Main menu page
        add_menu_page(
            $menu_title,
            $menu_title,
            'manage_options',
            'dp-email-newsletter',
            $this->render_main_page(...),
            'dashicons-email-alt',
            30,
        );

        // Newsletters submenu (will be automatically added by WordPress for the CPT)
        // But we'll add a direct link to make it more prominent
        add_submenu_page(
            'dp-email-newsletter',
            __('All Newsletters', 'dp-email-newsletter'),
            __('All Newsletters', 'dp-email-newsletter'),
            'manage_dpemail_newsletters',
            'edit.php?post_type=dpemail_newsletter',
            null,
        );

        add_submenu_page(
            'dp-email-newsletter',
            __('Add Newsletter', 'dp-email-newsletter'),
            __('Add Newsletter', 'dp-email-newsletter'),
            'manage_dpemail_newsletters',
            'post-new.php?post_type=dpemail_newsletter',
            null,
        );

        // Settings and Tools submenus are registered in Plugin.php setup_admin_menus()
        // to control the order they appear in the menu
    }

    /**
     * Add Settings submenu - called from Plugin.php to control menu order
     */
    public function add_settings_menu(): void
    {
        add_submenu_page(
            'dp-email-newsletter',
            __('Settings', 'dp-email-newsletter'),
            __('Settings', 'dp-email-newsletter'),
            'manage_options',
            'dpemail-wp-settings',
            $this->render_settings_page(...),
        );
    }

    /**
     * Add Tools submenu - called from Plugin.php to control menu order
     */
    public function add_tools_menu(): void
    {
        add_submenu_page(
            'dp-email-newsletter',
            __('Tools', 'dp-email-newsletter'),
            __('Tools', 'dp-email-newsletter'),
            'manage_options',
            'dpemail-wp-tools',
            $this->render_tools_page(...),
        );
    }

    public function register_settings(): void
    {
        // Register settings
        register_setting('dpemail_wp_settings', 'dpemail_wp_settings', [
            'sanitize_callback' => $this->sanitize_settings(...),
        ]);

        // General Settings Tab
        add_settings_section(
            'dpemail_general_settings',
            __('General Settings', 'dp-email-newsletter'),
            $this->render_general_section(...),
            'dpemail_wp_general',
        );

        // Email Service Provider Selection (High Priority)
        add_settings_field(
            'email_provider',
            __('Email Service Provider', 'dp-email-newsletter'),
            $this->render_provider_selection_field(...),
            'dpemail_wp_general',
            'dpemail_general_settings',
        );

        // Maileroo API Key
        add_settings_field(
            'maileroo_api_key',
            __('Maileroo API Key', 'dp-email-newsletter'),
            $this->render_maileroo_api_key_field(...),
            'dpemail_wp_general',
            'dpemail_general_settings',
        );

        // Maileroo Webhook Secret
        add_settings_field(
            'maileroo_webhook_secret',
            __('Maileroo Webhook Secret', 'dp-email-newsletter'),
            $this->render_maileroo_webhook_secret_field(...),
            'dpemail_wp_general',
            'dpemail_general_settings',
        );

        // Legacy API Key (for backward compatibility)
        add_settings_field(
            'emailit_api_key',
            __('Legacy API Key', 'dp-email-newsletter'),
            $this->render_dpemail_api_key_field(...),
            'dpemail_wp_general',
            'dpemail_general_settings',
        );

        add_settings_field(
            'store_address_line',
            __('Store Address Line', 'dp-email-newsletter'),
            $this->render_store_address_line_field(...),
            'dpemail_wp_general',
            'dpemail_general_settings',
        );

        add_settings_field(
            'store_city',
            __('Store City', 'dp-email-newsletter'),
            $this->render_store_city_field(...),
            'dpemail_wp_general',
            'dpemail_general_settings',
        );

        add_settings_field(
            'store_state',
            __('Store State/Province', 'dp-email-newsletter'),
            $this->render_store_state_field(...),
            'dpemail_wp_general',
            'dpemail_general_settings',
        );

        add_settings_field(
            'store_postcode',
            __('Store Postcode/Zip', 'dp-email-newsletter'),
            $this->render_store_postcode_field(...),
            'dpemail_wp_general',
            'dpemail_general_settings',
        );

        // Email Defaults Tab
        add_settings_section(
            'dpemail_email_defaults',
            __('Email Defaults', 'dp-email-newsletter'),
            $this->render_email_defaults_section(...),
            'dpemail_wp_email_defaults',
        );

        add_settings_field(
            'default_from_name',
            __('Default From Name', 'dp-email-newsletter'),
            $this->render_from_name_field(...),
            'dpemail_wp_email_defaults',
            'dpemail_email_defaults',
        );

        add_settings_field(
            'default_from_email',
            __('Default From Email', 'dp-email-newsletter'),
            $this->render_from_email_field(...),
            'dpemail_wp_email_defaults',
            'dpemail_email_defaults',
        );

        add_settings_field(
            'default_reply_to',
            __('Default Reply-To Email', 'dp-email-newsletter'),
            $this->render_reply_to_field(...),
            'dpemail_wp_email_defaults',
            'dpemail_email_defaults',
        );

        add_settings_field(
            'force_from',
            __('Force From Address', 'dp-email-newsletter'),
            $this->render_force_from_field(...),
            'dpemail_wp_email_defaults',
            'dpemail_email_defaults',
        );

        add_settings_field(
            'enable_tracking',
            __('Email Tracking', 'dp-email-newsletter'),
            $this->render_tracking_field(...),
            'dpemail_wp_email_defaults',
            'dpemail_email_defaults',
        );

        add_settings_field(
            'route_system_emails',
            __('Route System Emails', 'dp-email-newsletter'),
            $this->render_route_system_emails_field(...),
            'dpemail_wp_email_defaults',
            'dpemail_email_defaults',
        );

        add_settings_field(
            'route_woocommerce_emails',
            __('Route WooCommerce Emails', 'dp-email-newsletter'),
            $this->render_route_woocommerce_emails_field(...),
            'dpemail_wp_email_defaults',
            'dpemail_email_defaults',
        );

        // Design Defaults Tab
        add_settings_section(
            'dpemail_design_defaults',
            __('Design Defaults', 'dp-email-newsletter'),
            $this->render_design_defaults_section(...),
            'dpemail_wp_design_defaults',
        );

        add_settings_field(
            'default_text_color',
            __('Default Text Color', 'dp-email-newsletter'),
            $this->render_default_text_color_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_background_color',
            __('Default Background Color', 'dp-email-newsletter'),
            $this->render_default_background_color_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_button_background_color',
            __('Default Button Background Color', 'dp-email-newsletter'),
            $this->render_default_button_bg_color_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_button_text_color',
            __('Default Button Text Color', 'dp-email-newsletter'),
            $this->render_default_button_text_color_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_header_type',
            __('Header Style', 'dp-email-newsletter'),
            $this->render_default_header_type_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_logo_url',
            __('Logo Image', 'dp-email-newsletter'),
            $this->render_default_logo_url_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_logo_max_height',
            __('Logo Max Height', 'dp-email-newsletter'),
            $this->render_default_logo_max_height_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_logo_alignment',
            __('Logo Alignment', 'dp-email-newsletter'),
            $this->render_default_logo_alignment_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_header_background_color',
            __('Default Header Background Color', 'dp-email-newsletter'),
            $this->render_default_header_bg_color_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_header_text_color',
            __('Default Header Text Color', 'dp-email-newsletter'),
            $this->render_default_header_text_color_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_footer_background_color',
            __('Default Footer Background Color', 'dp-email-newsletter'),
            $this->render_default_footer_bg_color_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_footer_text_color',
            __('Default Footer Text Color', 'dp-email-newsletter'),
            $this->render_default_footer_text_color_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_text_size',
            __('Default Text Size', 'dp-email-newsletter'),
            $this->render_default_text_size_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_button_text_size',
            __('Default Button Text Size', 'dp-email-newsletter'),
            $this->render_default_button_text_size_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_button_padding',
            __('Default Button Padding', 'dp-email-newsletter'),
            $this->render_default_button_padding_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_header_text_size',
            __('Default Header Text Size', 'dp-email-newsletter'),
            $this->render_default_header_text_size_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_footer_text_size',
            __('Default Footer Text Size', 'dp-email-newsletter'),
            $this->render_default_footer_text_size_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_footer_legal_text',
            __('Default Footer Legal Text', 'dp-email-newsletter'),
            $this->render_default_footer_legal_text_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_body_background_color',
            __('Body Background Color', 'dp-email-newsletter'),
            $this->render_default_body_background_color_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        add_settings_field(
            'default_container_shadow',
            __('Newsletter Container Shadow', 'dp-email-newsletter'),
            $this->render_default_container_shadow_field(...),
            'dpemail_wp_design_defaults',
            'dpemail_design_defaults',
        );

        // Queue Settings Tab
        add_settings_section(
            'dpemail_queue_settings',
            __('Queue Settings', 'dp-email-newsletter'),
            $this->render_queue_section(...),
            'dpemail_wp_queue',
        );

        add_settings_field(
            'queue_batch_size',
            __('Batch Size', 'dp-email-newsletter'),
            $this->render_queue_batch_size_field(...),
            'dpemail_wp_queue',
            'dpemail_queue_settings',
        );

        add_settings_field(
            'send_rate_limit',
            __('Send Rate Limit', 'dp-email-newsletter'),
            $this->render_send_rate_limit_field(...),
            'dpemail_wp_queue',
            'dpemail_queue_settings',
        );

        add_settings_field(
            'queue_system_cron',
            __('System Cron', 'dp-email-newsletter'),
            $this->render_queue_system_cron_field(...),
            'dpemail_wp_queue',
            'dpemail_queue_settings',
        );

        // Advanced Settings Tab
        add_settings_section(
            'dpemail_advanced_settings',
            __('Advanced Settings', 'dp-email-newsletter'),
            $this->render_advanced_section(...),
            'dpemail_wp_advanced',
        );

        add_settings_field(
            'enable_attachments',
            __('Attachments', 'dp-email-newsletter'),
            $this->render_attachments_field(...),
            'dpemail_wp_advanced',
            'dpemail_advanced_settings',
        );

        add_settings_field(
            'fallback_settings',
            __('Fallback Settings', 'dp-email-newsletter'),
            $this->render_fallback_field(...),
            'dpemail_wp_advanced',
            'dpemail_advanced_settings',
        );

        // Webhook Test Mode (bypass signature verification)
        add_settings_field(
            'webhook_test_mode',
            __('Webhook Test Mode', 'dp-email-newsletter'),
            $this->render_webhook_test_mode_field(...),
            'dpemail_wp_advanced',
            'dpemail_advanced_settings',
        );

        // Skip domain-match check on incoming webhooks
        add_settings_field(
            'skip_domain_match',
            __('Accept Cross-Domain Webhooks', 'dp-email-newsletter'),
            $this->render_skip_domain_match_field(...),
            'dpemail_wp_advanced',
            'dpemail_advanced_settings',
        );

        // Let the theme own all signup-form styling on the frontend
        add_settings_field(
            'disable_signup_form_css',
            __('Signup Form Styles', 'dp-email-newsletter'),
            $this->render_disable_signup_form_css_field(...),
            'dpemail_wp_advanced',
            'dpemail_advanced_settings',
        );

        // Verbose webhook logging (per-request diagnostic logs)
        add_settings_field(
            'verbose_webhook_logs',
            __('Verbose Webhook Logging', 'dp-email-newsletter'),
            $this->render_verbose_webhook_logs_field(...),
            'dpemail_wp_advanced',
            'dpemail_advanced_settings',
        );

        // Maileroo Sending Domain ID for header-based webhook validation
        add_settings_field(
            'maileroo_domain_id',
            __('Maileroo Sending Domain ID', 'dp-email-newsletter'),
            $this->render_maileroo_domain_id_field(...),
            'dpemail_wp_advanced',
            'dpemail_advanced_settings',
        );

        // Health Check Settings Section
        add_settings_section(
            'dpemail_health_check_settings',
            __('Email Health Check', 'dp-email-newsletter'),
            $this->render_health_check_section(...),
            'dpemail_wp_advanced',
        );

        add_settings_field(
            'health_check_enabled',
            __('Daily Health Check', 'dp-email-newsletter'),
            $this->render_health_check_enabled_field(...),
            'dpemail_wp_advanced',
            'dpemail_health_check_settings',
        );

        add_settings_field(
            'health_check_time',
            __('Check Time', 'dp-email-newsletter'),
            $this->render_health_check_time_field(...),
            'dpemail_wp_advanced',
            'dpemail_health_check_settings',
        );

        add_settings_field(
            'health_check_emails',
            __('Email Addresses', 'dp-email-newsletter'),
            $this->render_health_check_emails_field(...),
            'dpemail_wp_advanced',
            'dpemail_health_check_settings',
        );

        add_settings_field(
            'health_check_status',
            __('Status', 'dp-email-newsletter'),
            $this->render_health_check_status_field(...),
            'dpemail_wp_advanced',
            'dpemail_health_check_settings',
        );

        // Email Verification Settings Section
        add_settings_section(
            'dpemail_verification_settings',
            __('Email Verification', 'dp-email-newsletter'),
            $this->render_verification_section(...),
            'dpemail_wp_advanced',
        );

        add_settings_field(
            'zeruh_api_key',
            __('Zeruh API Key', 'dp-email-newsletter'),
            $this->render_zeruh_api_key_field(...),
            'dpemail_wp_advanced',
            'dpemail_verification_settings',
        );

        add_settings_field(
            'zeruh_api_endpoint',
            __('Zeruh API Endpoint', 'dp-email-newsletter'),
            $this->render_zeruh_api_endpoint_field(...),
            'dpemail_wp_advanced',
            'dpemail_verification_settings',
        );

        add_settings_field(
            'verify_wordpress_registration',
            __('Verify WordPress Registrations', 'dp-email-newsletter'),
            $this->render_verify_wordpress_field(...),
            'dpemail_wp_advanced',
            'dpemail_verification_settings',
        );

        add_settings_field(
            'verify_woocommerce_registration',
            __('Verify WooCommerce Registrations', 'dp-email-newsletter'),
            $this->render_verify_woocommerce_field(...),
            'dpemail_wp_advanced',
            'dpemail_verification_settings',
        );

        add_settings_field(
            'enable_batch_reverification',
            __('Enable Batch Re-verification', 'dp-email-newsletter'),
            $this->render_enable_batch_reverification_field(...),
            'dpemail_wp_advanced',
            'dpemail_verification_settings',
        );

        add_settings_field(
            'delete_undeliverable_users',
            __('Delete Undeliverable Users', 'dp-email-newsletter'),
            $this->render_delete_undeliverable_users_field(...),
            'dpemail_wp_advanced',
            'dpemail_verification_settings',
        );

        add_settings_field(
            'verify_contact_form',
            __('Verify Contact Form Emails', 'dp-email-newsletter'),
            $this->render_verify_contact_form_field(...),
            'dpemail_wp_advanced',
            'dpemail_verification_settings',
        );

        // Cloudflare Turnstile Settings Section
        add_settings_section(
            'dpemail_turnstile_settings',
            __('Cloudflare Turnstile (Spam Protection)', 'dp-email-newsletter'),
            $this->render_turnstile_section(...),
            'dpemail_wp_advanced',
        );

        add_settings_field(
            'turnstile_site_key',
            __('Site Key', 'dp-email-newsletter'),
            $this->render_turnstile_site_key_field(...),
            'dpemail_wp_advanced',
            'dpemail_turnstile_settings',
        );

        add_settings_field(
            'turnstile_secret_key',
            __('Secret Key', 'dp-email-newsletter'),
            $this->render_turnstile_secret_key_field(...),
            'dpemail_wp_advanced',
            'dpemail_turnstile_settings',
        );

        // Campaign report email settings
        add_settings_section(
            'dpemail_campaign_report_section',
            __('Campaign Email Reports', 'dp-email-newsletter'),
            $this->render_campaign_report_section(...),
            'dpemail_wp_advanced',
        );

        add_settings_field(
            'campaign_report_enabled',
            __('Send Post-Campaign Reports', 'dp-email-newsletter'),
            $this->render_campaign_report_enabled_field(...),
            'dpemail_wp_advanced',
            'dpemail_campaign_report_section',
        );

        add_settings_field(
            'campaign_report_emails',
            __('Report Recipients', 'dp-email-newsletter'),
            $this->render_campaign_report_emails_field(...),
            'dpemail_wp_advanced',
            'dpemail_campaign_report_section',
        );

        add_settings_field(
            'campaign_report_delay',
            __('Send After', 'dp-email-newsletter'),
            $this->render_campaign_report_delay_field(...),
            'dpemail_wp_advanced',
            'dpemail_campaign_report_section',
        );

        register_setting('dpemail_wp_advanced', 'dpemail_report_settings', [
            'sanitize_callback' => $this->sanitize_report_settings(...),
        ]);

        // Register advanced tab settings
        register_setting('dpemail_wp_advanced', 'dpemail_advanced_options', [
            'sanitize_callback' => $this->sanitize_advanced_options(...),
        ]);

        register_setting('dpemail_wp_advanced', 'dpemail_zeruh_api_key', [
            'sanitize_callback' => $this->sanitize_zeruh_api_key(...),
        ]);

        register_setting('dpemail_wp_advanced', 'dpemail_zeruh_api_endpoint', [
            'sanitize_callback' => $this->sanitize_zeruh_api_endpoint(...),
        ]);

        register_setting('dpemail_wp_advanced', 'dpemail_turnstile_site_key', [
            'sanitize_callback' => 'sanitize_text_field',
        ]);

        register_setting('dpemail_wp_advanced', 'dpemail_turnstile_secret_key', [
            'sanitize_callback' => $this->sanitize_turnstile_secret_key(...),
        ]);

        // Register grouped settings
        register_setting('dpemail_wp_advanced', 'dpemail_verification_settings', [
            'sanitize_callback' => $this->sanitize_verification_settings(...),
        ]);

        register_setting('dpemail_contact_form_settings', 'dpemail_contact_form_settings', [
            'sanitize_callback' => $this->sanitize_contact_form_settings(...),
        ]);

        // Engagement Settings Tab
        register_setting(EngagementSettings::OPTION_KEY, EngagementSettings::OPTION_KEY, [
            'sanitize_callback' => $this->sanitize_engagement_settings(...),
        ]);

        add_settings_section(
            'dpemail_engagement_weights',
            __('Event Weights', 'dp-email-newsletter'),
            fn() => print('<p>' . __('Points added or deducted per event. Negative values reduce the score.', 'dp-email-newsletter') . '</p>'),
            'dpemail_wp_engagement',
        );

        add_settings_field(
            'engagement_weights',
            __('Score per event', 'dp-email-newsletter'),
            $this->render_engagement_weights_field(...),
            'dpemail_wp_engagement',
            'dpemail_engagement_weights',
        );

        add_settings_section(
            'dpemail_engagement_thresholds',
            __('Tier Thresholds', 'dp-email-newsletter'),
            fn() => print('<p>' . __('Minimum score required to reach each tier. Poor is anything below Low.', 'dp-email-newsletter') . '</p>'),
            'dpemail_wp_engagement',
        );

        add_settings_field(
            'engagement_thresholds',
            __('Tier boundaries', 'dp-email-newsletter'),
            $this->render_engagement_thresholds_field(...),
            'dpemail_wp_engagement',
            'dpemail_engagement_thresholds',
        );

        add_settings_section(
            'dpemail_engagement_bounds',
            __('Score Bounds', 'dp-email-newsletter'),
            fn() => print('<p>' . __('Hard floor and cap applied to all score updates.', 'dp-email-newsletter') . '</p>'),
            'dpemail_wp_engagement',
        );

        add_settings_field(
            'engagement_bounds',
            __('Floor / Cap', 'dp-email-newsletter'),
            $this->render_engagement_bounds_field(...),
            'dpemail_wp_engagement',
            'dpemail_engagement_bounds',
        );
    }

    public function render_main_page(): void
    {
        // Get current provider and check if API key is configured
        $selected_provider = EmailServiceFactory::get_selected_provider();
        $provider_options = EmailServiceFactory::get_provider_options();
        $provider_name = $provider_options[$selected_provider]['display_name'] ?? 'Email Service';
        $validation = EmailServiceFactory::validate_provider_selection($selected_provider);
        $has_api_key = $validation['valid'];
        $connection_status = $has_api_key ? $this->api_client->test_connection() : null;

        ?>
        <div class="wrap dpemail-container">
            <div class="dpemail-page-header">
                <h1 class="dpemail-page-title"><?php printf(__('%s Dashboard', 'dp-email-newsletter'), $provider_name); ?></h1>
            </div>

            <?php if (!$has_api_key): ?>
                <div class="dpemail-notice dpemail-notice-warning">
                    <p>
                        <?php printf(__('Please configure your %s API key to start sending emails.', 'dp-email-newsletter'), $provider_name); ?>
                        <a href="<?php echo admin_url('admin.php?page=dpemail-wp-settings'); ?>" class="button button-primary">
                            <?php _e('Configure Now', 'dp-email-newsletter'); ?>
                        </a>
                    </p>
                </div>
            <?php elseif ($connection_status && !$connection_status['success']): ?>
                <div class="dpemail-notice dpemail-notice-error">
                    <p>
                        <?php _e('API Connection Error:', 'dp-email-newsletter'); ?>
                        <strong><?php echo esc_html($connection_status['message']); ?></strong>
                    </p>
                </div>
            <?php else: ?>
                <div class="dpemail-notice dpemail-notice-success">
                    <p><?php printf(__('%s is connected and ready to send emails!', 'dp-email-newsletter'), $provider_name); ?></p>
                </div>
            <?php endif; ?>

            <div class="dpemail-grid dpemail-grid-3">
                <div class="dpemail-card">
                    <div class="dpemail-card-header">
                        <h2 class="dpemail-card-title"><?php _e('Quick Stats', 'dp-email-newsletter'); ?></h2>
                    </div>
                    <div class="dpemail-card-body">
                        <?php $this->render_quick_stats(); ?>
                    </div>
                </div>

                <div class="dpemail-card">
                    <div class="dpemail-card-header">
                        <h2 class="dpemail-card-title"><?php _e('Recent Activity', 'dp-email-newsletter'); ?></h2>
                    </div>
                    <div class="dpemail-card-body">
                        <?php $this->render_recent_activity(); ?>
                    </div>
                </div>

                <div class="dpemail-card">
                    <div class="dpemail-card-header">
                        <h2 class="dpemail-card-title"><?php _e('System Health', 'dp-email-newsletter'); ?></h2>
                    </div>
                    <div class="dpemail-card-body">
                        <?php $this->render_system_health(); ?>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    public function render_settings_page(): void
    {
        if (isset($_POST['submit'])) {
            check_admin_referer('dpemail_wp_settings');
        }

        $active_tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'general';
        $notice = isset($_GET['dpemail_notice']) ? sanitize_key(wp_unslash($_GET['dpemail_notice'])) : '';

        ?>
        <div class="wrap dpemail-container">
            <?php if ($notice === 'legacy_deleted'): ?>
                <div class="notice notice-success is-dismissible"><p><?php _e('Legacy options have been deleted.', 'dp-email-newsletter'); ?></p></div>
            <?php endif; ?>
            <div class="dpemail-page-header">
                <h1 class="dpemail-page-title"><?php _e('Newsletter Settings', 'dp-email-newsletter'); ?></h1>
            </div>

            <nav class="nav-tab-wrapper">
                <a href="?page=dpemail-wp-settings&tab=general" class="nav-tab <?php echo $active_tab == 'general' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('General', 'dp-email-newsletter'); ?>
                </a>
                <a href="?page=dpemail-wp-settings&tab=email-defaults" class="nav-tab <?php echo $active_tab == 'email-defaults' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('Email Defaults', 'dp-email-newsletter'); ?>
                </a>
                <a href="?page=dpemail-wp-settings&tab=design-defaults" class="nav-tab <?php echo $active_tab == 'design-defaults' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('Design Defaults', 'dp-email-newsletter'); ?>
                </a>
                <a href="?page=dpemail-wp-settings&tab=queue" class="nav-tab <?php echo $active_tab == 'queue' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('Queue Settings', 'dp-email-newsletter'); ?>
                </a>
                <a href="?page=dpemail-wp-settings&tab=engagement" class="nav-tab <?php echo $active_tab == 'engagement' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('Engagement', 'dp-email-newsletter'); ?>
                </a>
                <a href="?page=dpemail-wp-settings&tab=advanced" class="nav-tab <?php echo $active_tab == 'advanced' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('Advanced', 'dp-email-newsletter'); ?>
                </a>
            </nav>

            <form method="post" action="options.php">
                <?php
                // Use the correct option group based on active tab
                if ($active_tab == 'advanced') {
                    settings_fields('dpemail_wp_advanced');
                } elseif ($active_tab == 'engagement') {
                    settings_fields('dpemail_engagement_settings');
                } else {
                    settings_fields('dpemail_wp_settings');
                }

        if ($active_tab == 'general') {
            do_settings_sections('dpemail_wp_general');
        } elseif ($active_tab == 'email-defaults') {
            do_settings_sections('dpemail_wp_email_defaults');
        } elseif ($active_tab == 'design-defaults') {
            do_settings_sections('dpemail_wp_design_defaults');
        } elseif ($active_tab == 'queue') {
            do_settings_sections('dpemail_wp_queue');
        } elseif ($active_tab == 'advanced') {
            do_settings_sections('dpemail_wp_advanced');
        } elseif ($active_tab == 'engagement') {
            do_settings_sections('dpemail_wp_engagement');
        }

        if ($active_tab == 'design-defaults') {
            // Marks this request as carrying the design form. Without it the sanitizer
            // cannot tell an unticked inheritance box from a tab that never rendered
            // those checkboxes, and saving any other tab would reset every flag.
            echo '<input type="hidden" name="dpemail_wp_settings[theme_inherit_submitted]" value="1" />';
        }

        if ($active_tab == 'email-defaults') {
            // Same reason as the design marker: the routing checkboxes only render on this
            // tab, so without it saving any other tab would read their absence as "unticked"
            // and silently switch system/WooCommerce routing off.
            echo '<input type="hidden" name="dpemail_wp_settings[email_defaults_submitted]" value="1" />';
        }

        submit_button();
        ?>
            </form>

            <?php if ($active_tab == 'engagement'): ?>
            <div class="dpemail-card dpemail-mt-lg">
                <div class="dpemail-card-header">
                    <h3 class="dpemail-card-title"><?php _e('Recalculate Scores from History', 'dp-email-newsletter'); ?></h3>
                </div>
                <div class="dpemail-card-body">
                    <p><?php _e('Rebuilds every subscriber\'s engagement score from the full event history using the weights above. Run this after changing weights to bring all historical scores in sync.', 'dp-email-newsletter'); ?></p>
                    <button type="button" id="dpemail-recalculate-engagement" class="button button-secondary">
                        <?php _e('Recalculate All Scores', 'dp-email-newsletter'); ?>
                    </button>
                    <span id="dpemail-recalculate-result" style="margin-left:12px;"></span>
                </div>
            </div>
            <script>
            document.getElementById('dpemail-recalculate-engagement').addEventListener('click', function() {
                const btn = this;
                const result = document.getElementById('dpemail-recalculate-result');
                btn.disabled = true;
                result.textContent = '<?php _e('Recalculating…', 'dp-email-newsletter'); ?>';
                fetch(ajaxurl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: new URLSearchParams({
                        action: 'dpemail_recalculate_engagement',
                        nonce: '<?php echo wp_create_nonce('dpemail_recalculate_engagement'); ?>'
                    })
                })
                .then(r => r.json())
                .then(data => {
                    result.textContent = data.success ? data.data.message : (data.data || '<?php _e('Error.', 'dp-email-newsletter'); ?>');
                    btn.disabled = false;
                })
                .catch(() => {
                    result.textContent = '<?php _e('Request failed.', 'dp-email-newsletter'); ?>';
                    btn.disabled = false;
                });
            });
            </script>
            <?php endif; ?>

            <?php if ($active_tab == 'advanced'): ?>
            <div class="dpemail-card dpemail-mt-lg">
                <div class="dpemail-card-header">
                    <h3 class="dpemail-card-title"><?php _e('Test Configuration', 'dp-email-newsletter'); ?></h3>
                </div>
                <div class="dpemail-card-body">
                    <p><?php _e('Send a test email to verify your configuration is working.', 'dp-email-newsletter'); ?></p>

                    <div class="dpemail-button-group">
                        <button type="button" id="dpemail-test-api" class="button button-secondary">
                            <?php _e('Test API Connection', 'dp-email-newsletter'); ?>
                        </button>
                    </div>

                    <?php
                    // Pre-fill the one-off recipient with the configured default so it's ready to go.
                    $health_settings_for_prefill = get_option('dpemail_health_check_settings', []);
                $default_test_recipient = \is_array($health_settings_for_prefill) && !empty($health_settings_for_prefill['test_email'])
                    ? (string) $health_settings_for_prefill['test_email']
                    : (string) get_option('admin_email');
                ?>
                    <div class="dpemail-mt-md" style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                        <label for="dpemail-test-email-recipient" style="font-weight: 600;">
                            <?php _e('Send test email to:', 'dp-email-newsletter'); ?>
                        </label>
                        <input
                            type="email"
                            id="dpemail-test-email-recipient"
                            class="regular-text"
                            value="<?php echo esc_attr($default_test_recipient); ?>"
                            placeholder="<?php esc_attr_e('you@example.com', 'dp-email-newsletter'); ?>"
                            style="flex: 1; min-width: 240px;"
                        />
                        <button type="button" id="dpemail-test-email" class="button button-primary">
                            <?php _e('Send Test Email', 'dp-email-newsletter'); ?>
                        </button>
                    </div>
                    <p class="description" style="margin-top: 6px;">
                        <?php _e('Defaults to the address configured under Health Check. Edit here to send a one-off test without changing the saved setting.', 'dp-email-newsletter'); ?>
                    </p>

                    <div id="dpemail-test-results" class="dpemail-mt-md"></div>
                </div>
            </div>

            <div class="dpemail-card">
                <div class="dpemail-card-header">
                    <h3 class="dpemail-card-title"><?php _e('Webhook Configuration', 'dp-email-newsletter'); ?></h3>
                </div>
                <div class="dpemail-card-body">
                    <p><?php _e('Webhooks are used to receive email event data (deliveries, opens, clicks, etc.) for analytics and reporting.', 'dp-email-newsletter'); ?></p>

                    <div class="dpemail-form-group">
                        <label><strong><?php _e('Webhook URL:', 'dp-email-newsletter'); ?></strong></label>
                        <div class="dpemail-flex dpemail-align-center dpemail-gap-sm">
                            <input type="text" readonly value="<?php echo esc_attr(rest_url('dpemail/v1/webhook')); ?>"
                                   style="flex: 1; background: var(--dpemail-bg-light);" id="webhook-url" />
                            <button type="button" id="copy-webhook-url" class="button button-secondary">
                                <?php _e('Copy', 'dp-email-newsletter'); ?>
                            </button>
                        </div>
                        <p class="dpemail-form-description"><?php _e('Configure this URL in your email service provider dashboard to receive event notifications.', 'dp-email-newsletter'); ?></p>
                    </div>

                    <div class="dpemail-form-group">
                        <label><strong><?php _e('Webhook Secret:', 'dp-email-newsletter'); ?></strong></label>
                        <div class="dpemail-flex dpemail-align-center dpemail-gap-sm">
                            <input type="password" readonly value="<?php echo esc_attr(get_option('dpemail_wp_webhook_secret')); ?>"
                                   style="flex: 1; background: var(--dpemail-bg-light);" id="webhook-secret" />
                            <button type="button" id="show-webhook-secret" class="button button-secondary">
                                <?php _e('Show', 'dp-email-newsletter'); ?>
                            </button>
                            <button type="button" id="regenerate-webhook-secret" class="button button-secondary">
                                <?php _e('Regenerate', 'dp-email-newsletter'); ?>
                            </button>
                        </div>
                        <p class="dpemail-form-description"><?php _e('Use this secret to validate webhook requests from your email service provider.', 'dp-email-newsletter'); ?></p>
                    </div>
                </div>
                <div class="dpemail-card-footer">
                    <div class="dpemail-button-group">
                        <button type="button" id="dpemail-test-webhook" class="button button-secondary">
                            <?php _e('Test Webhook', 'dp-email-newsletter'); ?>
                        </button>
                    </div>
                    <p class="dpemail-form-description dpemail-mb-0"><?php _e('Send a test webhook to verify the endpoint is working correctly.', 'dp-email-newsletter'); ?></p>
                </div>

                <div id="dpemail-webhook-results" class="dpemail-mt-md"></div>
            </div>


            <?php endif; ?>
        </div>

        <script>
        jQuery(document).ready(function($) {
            // Color pickers are initialized by admin-color-picker.js
            // No manual initialization needed here

            $('#dpemail-test-api').click(function() {
                var button = $(this);
                var results = $('#dpemail-test-results');

                button.prop('disabled', true).text('Testing...');
                results.html('<div class="notice notice-info"><p>Testing API connection...</p></div>');

                $.post(ajaxurl, {
                    action: 'dpemail_test_api',
                    nonce: '<?php echo wp_create_nonce('dpemail_test_api'); ?>'
                }, function(response) {
                    button.prop('disabled', false).text('Test API Connection');

                    if (response.success) {
                        results.html('<div class="notice notice-success"><p>' + response.data.message + '</p></div>');
                    } else {
                        results.html('<div class="notice notice-error"><p>' + response.data + '</p></div>');
                    }
                });
            });

            $('#dpemail-test-email').click(function() {
                var button = $(this);
                var results = $('#dpemail-test-results');
                var recipient = ($('#dpemail-test-email-recipient').val() || '').trim();

                // Minimal client-side sanity check. The server re-validates with is_email().
                if (recipient === '' || recipient.indexOf('@') === -1) {
                    results.html('<div class="notice notice-error"><p><?php echo esc_js(__('Please enter a valid email address before sending.', 'dp-email-newsletter')); ?></p></div>');
                    $('#dpemail-test-email-recipient').focus();
                    return;
                }

                button.prop('disabled', true).text('Sending...');
                results.html('<div class="notice notice-info"><p>Sending test email to ' + recipient + '...</p></div>');

                $.post(ajaxurl, {
                    action: 'dpemail_test_email',
                    nonce: '<?php echo wp_create_nonce('dpemail_test_email'); ?>',
                    recipient: recipient
                }, function(response) {
                    button.prop('disabled', false).text('Send Test Email');

                    if (response.success) {
                        results.html('<div class="notice notice-success"><p>' + response.data.message + '</p></div>');
                    } else {
                        results.html('<div class="notice notice-error"><p>' + response.data + '</p></div>');
                    }
                });
            });

            // Domain management
            $('#dpemail-check-domains').click(function() {
                var button = $(this);
                var results = $('#dpemail-domain-results');
                var domainsList = $('#dpemail-domains-list');

                button.prop('disabled', true).text('Checking...');
                results.html('<div class="notice notice-info"><p>Checking domains...</p></div>');

                $.post(ajaxurl, {
                    action: 'dpemail_check_domains',
                    nonce: '<?php echo wp_create_nonce('dpemail_domains'); ?>'
                }, function(response) {
                    button.prop('disabled', false).text('Check Domain Status');

                    if (response.success) {
                        domainsList.html(response.data.html);
                        results.html('<div class="notice notice-success"><p>Domains loaded successfully</p></div>');
                    } else {
                        results.html('<div class="notice notice-error"><p>' + response.data + '</p></div>');
                    }
                });
            });

            $('#dpemail-add-domain').click(function() {
                var button = $(this);
                var results = $('#dpemail-domain-results');
                var domainInput = $('#dpemail-new-domain');
                var domain = domainInput.val().trim();

                if (!domain) {
                    results.html('<div class="notice notice-error"><p>Please enter a domain name</p></div>');
                    return;
                }

                button.prop('disabled', true).text('Adding...');
                results.html('<div class="notice notice-info"><p>Adding domain...</p></div>');

                $.post(ajaxurl, {
                    action: 'dpemail_add_domain',
                    domain: domain,
                    nonce: '<?php echo wp_create_nonce('dpemail_domains'); ?>'
                }, function(response) {
                    button.prop('disabled', false).text('Add Domain');

                    if (response.success) {
                        domainInput.val('');
                        results.html('<div class="notice notice-success"><p>' + response.data.message + '</p></div>');
                        // Refresh domains list
                        $('#dpemail-check-domains').click();
                    } else {
                        results.html('<div class="notice notice-error"><p>' + response.data + '</p></div>');
                    }
                });
            });

            // Delegate click events for dynamically added buttons
            $(document).on('click', '.dpemail-check-dns', function() {
                var button = $(this);
                var domainId = button.data('domain-id');
                var statusDiv = button.closest('.domain-item').find('.dns-status');

                button.prop('disabled', true).text('Checking...');
                statusDiv.html('<p>Checking DNS records...</p>');

                $.post(ajaxurl, {
                    action: 'dpemail_check_domain_dns',
                    domain_id: domainId,
                    nonce: '<?php echo wp_create_nonce('dpemail_domains'); ?>'
                }, function(response) {
                    button.prop('disabled', false).text('Check DNS');

                    if (response.success) {
                        statusDiv.html(response.data.html);
                    } else {
                        statusDiv.html('<div class="notice notice-error"><p>' + response.data + '</p></div>');
                    }
                });
            });

            $(document).on('click', '.dpemail-delete-domain', function() {
                var button = $(this);
                var domainId = button.data('domain-id');
                var domainName = button.data('domain-name');

                if (!confirm('Are you sure you want to delete the domain "' + domainName + '"?')) {
                    return;
                }

                button.prop('disabled', true).text('Deleting...');

                $.post(ajaxurl, {
                    action: 'dpemail_delete_domain',
                    domain_id: domainId,
                    nonce: '<?php echo wp_create_nonce('dpemail_domains'); ?>'
                }, function(response) {
                    if (response.success) {
                        button.closest('.domain-item').fadeOut();
                    } else {
                        button.prop('disabled', false).text('Delete');
                        alert('Error: ' + response.data);
                    }
                });
            });

            // Webhook handlers
            $('#copy-webhook-url').click(function() {
                var text = $('#maileroo-webhook-url').text();
                var $btn = $('#copy-webhook-url');
                function done(success) {
                    $btn.text(success ? 'Copied!' : 'Copy failed');
                    setTimeout(function() { $btn.text('Copy'); }, 2000);
                }
                function fallbackCopy() {
                    try {
                        var ta = document.createElement('textarea');
                        ta.value = text;
                        ta.setAttribute('readonly', '');
                        ta.style.position = 'absolute';
                        ta.style.left = '-9999px';
                        document.body.appendChild(ta);
                        ta.select();
                        var ok = document.execCommand('copy');
                        document.body.removeChild(ta);
                        done(!!ok);
                    } catch (e) {
                        done(false);
                    }
                }
                if (navigator && navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(text).then(function() { done(true); }).catch(fallbackCopy);
                } else {
                    fallbackCopy();
                }
            });

            // Test Maileroo webhook button
            $('#test-maileroo-webhook').click(function() {
                var button = $(this);
                var result = $('#test-maileroo-webhook-result');
                button.prop('disabled', true).text('Testing...');
                result.text('');
                $.post(ajaxurl, {
                    action: 'dpemail_test_webhook',
                    nonce: '<?php echo wp_create_nonce('dpemail_webhook'); ?>'
                }, function(response) {
                    button.prop('disabled', false).text('Test Webhook');
                    if (response.success) {
                        result.text(response.data.message).css('color', '#008a20');
                    } else {
                        result.text(response.data || 'Webhook test failed').css('color', '#b32d2e');
                    }
                });
            });

            $('#regenerate-webhook-secret').click(function() {
                if (!confirm('Are you sure you want to regenerate the webhook secret? This will invalidate any existing webhook configurations.')) {
                    return;
                }

                var button = $(this);
                var results = $('#dpemail-webhook-results');

                button.prop('disabled', true).text('Regenerating...');
                results.html('<div class="notice notice-info"><p>Regenerating webhook secret...</p></div>');

                $.post(ajaxurl, {
                    action: 'dpemail_regenerate_webhook_secret',
                    nonce: '<?php echo wp_create_nonce('dpemail_webhook'); ?>'
                }, function(response) {
                    button.prop('disabled', false).text('Regenerate');

                    if (response.success) {
                        $('#webhook-secret').val(response.data.secret);
                        results.html('<div class="notice notice-success"><p>' + response.data.message + '</p></div>');
                    } else {
                        results.html('<div class="notice notice-error"><p>' + response.data + '</p></div>');
                    }
                });
            });

            $('#dpemail-test-webhook').click(function() {
                var button = $(this);
                var results = $('#dpemail-webhook-results');

                button.prop('disabled', true).text('Testing...');
                results.html('<div class="notice notice-info"><p>Testing webhook endpoint...</p></div>');

                $.post(ajaxurl, {
                    action: 'dpemail_test_webhook',
                    nonce: '<?php echo wp_create_nonce('dpemail_webhook'); ?>'
                }, function(response) {
                    button.prop('disabled', false).text('Test Webhook');

                    if (response.success) {
                        results.html('<div class="notice notice-success"><p>' + response.data.message + '</p></div>');
                    } else {
                        results.html('<div class="notice notice-error"><p>' + response.data + '</p></div>');
                    }
                });
            });
        });
        </script>
        <?php
    }

    public function render_logs_page(): void
    {
        $email_logs = new EmailLogs();
        $email_logs->render_page();
    }

    public function render_tools_page(): void
    {
        ?>
        <div class="wrap dpemail-container">
            <div class="dpemail-page-header">
                <h1 class="dpemail-page-title"><?php _e('Newsletter Tools', 'dp-email-newsletter'); ?></h1>
            </div>

            <div class="dpemail-grid dpemail-grid-2">

                <!-- Subscriber Import/Export -->
                <div class="dpemail-card">
                    <div class="dpemail-card-header">
                        <h2 class="dpemail-card-title"><?php _e('Subscriber Import/Export', 'dp-email-newsletter'); ?></h2>
                    </div>
                    <div class="dpemail-card-body">
                        <p><?php _e('Import subscribers from CSV files or export your subscriber list.', 'dp-email-newsletter'); ?></p>

                        <!-- Export Section -->
                        <div class="dpemail-form-group">
                            <h4><?php _e('Export Subscribers', 'dp-email-newsletter'); ?></h4>
                            <p class="dpemail-form-description"><?php _e('Download your subscribers as a CSV file.', 'dp-email-newsletter'); ?></p>

                            <div class="dpemail-form-row">
                                <div class="dpemail-form-group">
                                    <label for="export-status"><?php _e('Status Filter:', 'dp-email-newsletter'); ?></label>
                                    <select id="export-status">
                                        <option value="all"><?php _e('All Statuses', 'dp-email-newsletter'); ?></option>
                                        <option value="active"><?php _e('Active Only', 'dp-email-newsletter'); ?></option>
                                        <option value="inactive"><?php _e('Inactive Only', 'dp-email-newsletter'); ?></option>
                                        <option value="pending"><?php _e('Pending Only', 'dp-email-newsletter'); ?></option>
                                    </select>
                                </div>
                                <div class="dpemail-form-group">
                                    <label for="export-tags"><?php _e('Tag Filter:', 'dp-email-newsletter'); ?></label>
                                    <select id="export-tags">
                                        <option value="all"><?php _e('All Tags', 'dp-email-newsletter'); ?></option>
                                        <?php
                                        global $wpdb;
        $tags_table = \DpemailWP\Database\TableResolver::get('tags');
        $tags = $wpdb->get_results("SELECT id, name FROM $tags_table ORDER BY name");
        foreach ($tags as $tag): ?>
                                            <option value="<?php echo esc_attr($tag->id); ?>"><?php echo esc_html($tag->name); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>

                            <div class="dpemail-button-group">
                                <button type="button" id="dpemail-export-subscribers" class="button button-primary">
                                    <span class="dashicons dashicons-download" style="margin-right: 5px;"></span>
                                    <?php _e('Export Subscribers', 'dp-email-newsletter'); ?>
                                </button>
                                <a href="<?php echo wp_nonce_url(admin_url('admin.php?action=dpemail_delete_legacy_options'), 'dpemail_delete_legacy_options'); ?>" class="button" style="margin-left:8px;">
                                    <?php _e('Delete Legacy Options', 'dp-email-newsletter'); ?>
                                </a>
                            </div>
                        </div>

                        <hr style="margin: 30px 0;">

                        <!-- Import Section -->
                        <div class="dpemail-form-group">
                            <h4><?php _e('Import Subscribers', 'dp-email-newsletter'); ?></h4>
                            <p class="dpemail-form-description">
                                <?php _e('Upload a CSV file to import subscribers.', 'dp-email-newsletter'); ?><br>
                                <strong><?php _e('Required columns:', 'dp-email-newsletter'); ?></strong> email<br>
                                <strong><?php _e('Optional columns:', 'dp-email-newsletter'); ?></strong> first_name, last_name, status, phone, source, tags<br>
                                <em><?php _e('Note: Only columns with matching names will be imported. Extra columns will be ignored.', 'dp-email-newsletter'); ?></em>
                            </p>

                            <div class="dpemail-form-group">
                                <label for="subscriber-import-file"><?php _e('Select CSV File:', 'dp-email-newsletter'); ?></label>
                                <input type="file" id="subscriber-import-file" accept=".csv" />
                            </div>

                            <div class="dpemail-form-row">
                                <div class="dpemail-form-group">
                                    <label for="import-default-status"><?php _e('Default Status:', 'dp-email-newsletter'); ?></label>
                                    <select id="import-default-status">
                                        <option value="active"><?php _e('Active', 'dp-email-newsletter'); ?></option>
                                        <option value="pending"><?php _e('Pending', 'dp-email-newsletter'); ?></option>
                                        <option value="inactive"><?php _e('Inactive', 'dp-email-newsletter'); ?></option>
                                    </select>
                                </div>
                                <div class="dpemail-form-group">
                                    <label for="import-update-existing"><?php _e('Update Existing:', 'dp-email-newsletter'); ?></label>
                                    <select id="import-update-existing">
                                        <option value="skip"><?php _e('Skip Existing', 'dp-email-newsletter'); ?></option>
                                        <option value="update"><?php _e('Update Existing', 'dp-email-newsletter'); ?></option>
                                    </select>
                                </div>
                            </div>

                            <div class="dpemail-button-group">
                                <button type="button" id="dpemail-import-subscribers" class="button button-primary">
                                    <span class="dashicons dashicons-upload" style="margin-right: 5px;"></span>
                                    <?php _e('Import Subscribers', 'dp-email-newsletter'); ?>
                                </button>
                                <a href="<?php echo esc_url(admin_url('admin.php?action=dpemail_download_sample_csv')); ?>" class="button button-secondary">
                                    <span class="dashicons dashicons-media-spreadsheet" style="margin-right: 5px;"></span>
                                    <?php _e('Download Sample CSV', 'dp-email-newsletter'); ?>
                                </a>
                            </div>
                        </div>

                        <div id="import-results" class="dpemail-mt-md" style="display: none;"></div>

                        <hr style="margin: 30px 0;">

                        <!-- Import from WordPress Users -->
                        <div class="dpemail-form-group">
                            <h4><?php _e('Import from WordPress Users', 'dp-email-newsletter'); ?></h4>
                            <p class="dpemail-form-description">
                                <?php _e('Import subscribers directly from your WordPress user accounts. This will pull user email, first name, and last name from existing accounts.', 'dp-email-newsletter'); ?>
                            </p>

                            <?php
                            global $wpdb;
        $user_counts = count_users();
        $total_wp_users = isset($user_counts['total_users']) ? (int) $user_counts['total_users'] : 0;
        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
        $already_imported = $wpdb->get_var("SELECT COUNT(*) FROM {$subscribers_table} WHERE source = 'wp_user_import'");
        ?>

                            <div class="dpemail-form-description" style="margin-bottom: 15px;">
                                <strong><?php _e('WordPress Users:', 'dp-email-newsletter'); ?></strong> <?php echo dpemail_num($total_wp_users); ?> |
                                <strong><?php _e('Previously Imported:', 'dp-email-newsletter'); ?></strong> <?php echo dpemail_num($already_imported); ?>
                            </div>

                            <div class="dpemail-form-row">
                                <div class="dpemail-form-group">
                                    <label for="wp-import-role"><?php _e('User Role:', 'dp-email-newsletter'); ?></label>
                                    <select id="wp-import-role">
                                        <option value="all"><?php _e('All Roles', 'dp-email-newsletter'); ?></option>
                                        <?php
                    $editable_roles = get_editable_roles();
        foreach ($editable_roles as $role_key => $role_info): ?>
                                            <option value="<?php echo esc_attr($role_key); ?>"><?php echo esc_html($role_info['name']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="dpemail-form-group">
                                    <label for="wp-import-status"><?php _e('Subscriber Status:', 'dp-email-newsletter'); ?></label>
                                    <select id="wp-import-status">
                                        <option value="active"><?php _e('Active', 'dp-email-newsletter'); ?></option>
                                        <option value="pending"><?php _e('Pending', 'dp-email-newsletter'); ?></option>
                                        <option value="inactive"><?php _e('Inactive', 'dp-email-newsletter'); ?></option>
                                    </select>
                                </div>
                                <div class="dpemail-form-group">
                                    <label for="wp-import-update-existing"><?php _e('Existing Subscribers:', 'dp-email-newsletter'); ?></label>
                                    <select id="wp-import-update-existing">
                                        <option value="skip"><?php _e('Skip', 'dp-email-newsletter'); ?></option>
                                        <option value="update"><?php _e('Update', 'dp-email-newsletter'); ?></option>
                                    </select>
                                </div>
                            </div>

                            <div class="dpemail-button-group">
                                <button type="button" id="dpemail-import-wp-users" class="button button-primary">
                                    <span class="dashicons dashicons-admin-users" style="margin-right: 5px;"></span>
                                    <?php _e('Import WordPress Users', 'dp-email-newsletter'); ?>
                                </button>
                            </div>

                            <div id="wp-import-results" class="dpemail-mt-md" style="display: none;"></div>
                        </div>
                    </div>
                </div>

                <div class="dpemail-card">
                    <div class="dpemail-card-header">
                        <h2 class="dpemail-card-title"><?php _e('Database Management', 'dp-email-newsletter'); ?></h2>
                    </div>
                    <div class="dpemail-card-body">
                        <p><?php _e('Manage your email database tables and optimize performance.', 'dp-email-newsletter'); ?></p>

                        <?php
                        $schema = new \DpemailWP\Database\Schema();
        $tables_exist = $schema->tables_exist();
        if (!$tables_exist): ?>
                            <div class="dpemail-notice dpemail-notice-warning">
                                <p><strong><?php _e('Database tables are missing!', 'dp-email-newsletter'); ?></strong></p>
                                <p><?php _e('Click the button below to create the required database tables.', 'dp-email-newsletter'); ?></p>
                            </div>
                            <div class="dpemail-button-group dpemail-mb-md">
                                <button type="button" id="dpemail-create-tables" class="button button-primary">
                                    <?php _e('Create Database Tables', 'dp-email-newsletter'); ?>
                                </button>
                            </div>
                        <?php else: ?>
                            <div class="dpemail-notice dpemail-notice-success">
                                <p><?php _e('All database tables are properly installed.', 'dp-email-newsletter'); ?></p>
                            </div>
                        <?php endif; ?>

                        <div class="dpemail-button-group">
                            <button type="button" id="dpemail-optimize-db" class="button button-secondary">
                                <?php _e('Optimize Database', 'dp-email-newsletter'); ?>
                            </button>

                            <button type="button" id="dpemail-cleanup-old" class="button button-secondary">
                                <?php _e('Cleanup Old Records', 'dp-email-newsletter'); ?>
                            </button>
                        </div>

                        <div id="dpemail-db-results" class="dpemail-mt-md"></div>
                    </div>
                </div>

                <!-- Newsletter Management -->
                <div class="dpemail-card">
                    <div class="dpemail-card-header">
                        <h2 class="dpemail-card-title"><?php _e('Newsletter Management', 'dp-email-newsletter'); ?></h2>
                    </div>
                    <div class="dpemail-card-body">
                        <p><?php _e('Tools for managing newsletter sending and troubleshooting issues.', 'dp-email-newsletter'); ?></p>

                        <?php
        // Handle manual stuck newsletter fix
        $tools_nonce = isset($_POST['tools_nonce']) ? sanitize_text_field(wp_unslash($_POST['tools_nonce'])) : '';
        if (isset($_POST['fix_stuck_newsletters']) && $tools_nonce !== '' && wp_verify_nonce($tools_nonce, 'dpemail_tools_nonce')) {
            try {
                if (class_exists(\DpemailWP\Newsletter\SendQueue::class)) {
                    $send_queue = new \DpemailWP\Newsletter\SendQueue();
                    $fixed_count = $send_queue->fix_stuck_newsletters();

                    if ($fixed_count > 0) {
                        echo '<div class="dpemail-notice dpemail-notice-success"><p>' .
                             \sprintf(__('Fixed %d stuck newsletters.', 'dp-email-newsletter'), $fixed_count) .
                             '</p></div>';
                    } else {
                        echo '<div class="dpemail-notice dpemail-notice-info"><p>' .
                             __('No stuck newsletters found.', 'dp-email-newsletter') .
                             '</p></div>';
                    }
                } else {
                    echo '<div class="dpemail-notice dpemail-notice-error"><p>' .
                         __('SendQueue class not available.', 'dp-email-newsletter') .
                         '</p></div>';
                }
            } catch (Exception $e) {
                echo '<div class="dpemail-notice dpemail-notice-error"><p>' .
                     __('Error fixing stuck newsletters: ', 'dp-email-newsletter') . esc_html($e->getMessage()) .
                     '</p></div>';
            }
        }

        // Handle manual queue processing
        if (isset($_POST['process_queue']) && $tools_nonce !== '' && wp_verify_nonce($tools_nonce, 'dpemail_tools_nonce')) {
            try {
                if (class_exists(\DpemailWP\Newsletter\SendQueue::class)) {
                    $send_queue = new \DpemailWP\Newsletter\SendQueue();
                    // Use configured batch size from settings, or default to 100
                    $settings = get_option('dpemail_wp_settings', []);
                    $batch_size = isset($settings['queue_batch_size']) ? \intval($settings['queue_batch_size']) : 100;
                    $send_queue->process_queue($batch_size);

                    echo '<div class="dpemail-notice dpemail-notice-success"><p>' .
                         __('Queue processing triggered. Check the logs for details.', 'dp-email-newsletter') .
                         '</p></div>';
                } else {
                    echo '<div class="dpemail-notice dpemail-notice-error"><p>' .
                         __('SendQueue class not available.', 'dp-email-newsletter') .
                         '</p></div>';
                }
            } catch (Exception $e) {
                echo '<div class="dpemail-notice dpemail-notice-error"><p>' .
                     __('Error processing queue: ', 'dp-email-newsletter') . esc_html($e->getMessage()) .
                     '</p></div>';
            }
        }

        // Handle clear queue
        if (isset($_POST['clear_queue']) && $tools_nonce !== '' && wp_verify_nonce($tools_nonce, 'dpemail_tools_nonce')) {
            try {
                if (class_exists(\DpemailWP\Newsletter\SendQueue::class)) {
                    $send_queue = new \DpemailWP\Newsletter\SendQueue();
                    $include_sent = isset($_POST['include_sent']) && sanitize_text_field(wp_unslash($_POST['include_sent'])) === '1';
                    $deleted = $send_queue->clear_queue($include_sent);

                    echo '<div class="dpemail-notice dpemail-notice-success"><p>' .
                         \sprintf(__('Cleared %d queue items%s.', 'dp-email-newsletter'), (int) $deleted, $include_sent ? __(' (including sent)', 'dp-email-newsletter') : '') .
                         '</p></div>';
                } else {
                    echo '<div class="dpemail-notice dpemail-notice-error"><p>' .
                         __('SendQueue class not available.', 'dp-email-newsletter') .
                         '</p></div>';
                }
            } catch (Exception $e) {
                echo '<div class="dpemail-notice dpemail-notice-error"><p>' .
                     __('Error clearing queue: ', 'dp-email-newsletter') . esc_html($e->getMessage()) .
                     '</p></div>';
            }
        }
        ?>

                        <form method="post" style="margin: 20px 0;">
                            <?php wp_nonce_field('dpemail_tools_nonce', 'tools_nonce'); ?>

                            <div class="dpemail-button-group dpemail-mb-md">
                                <button type="submit" name="fix_stuck_newsletters" class="button button-primary">
                                    <span class="dashicons dashicons-update" style="margin-right: 5px;"></span>
                                    <?php _e('Fix Stuck Newsletters', 'dp-email-newsletter'); ?>
                                </button>
                                <button type="submit" name="process_queue" class="button button-secondary">
                                    <span class="dashicons dashicons-controls-play" style="margin-right: 5px;"></span>
                                    <?php _e('Process Queue Now', 'dp-email-newsletter'); ?>
                                </button>
                                <button type="submit" name="clear_queue" class="button button-secondary" onclick="return confirm('<?php echo esc_js(__('This will delete queue items. Continue?', 'dp-email-newsletter')); ?>');">
                                    <span class="dashicons dashicons-trash" style="margin-right: 5px;"></span>
                                    <?php _e('Clear Queue', 'dp-email-newsletter'); ?>
                                </button>
                                <label style="margin-left:8px;">
                                    <input type="checkbox" name="include_sent" value="1" />
                                    <?php _e('Also delete sent items', 'dp-email-newsletter'); ?>
                                </label>
                            </div>
                        </form>

                        <!-- Queue Status -->
                        <div class="dpemail-form-group">
                            <h4><?php _e('Queue Status', 'dp-email-newsletter'); ?></h4>
                            <?php $this->render_queue_status(); ?>
                        </div>
                    </div>
                </div>

                <div class="dpemail-card">
                    <div class="dpemail-card-header">
                        <h2 class="dpemail-card-title"><?php _e('System Information', 'dp-email-newsletter'); ?></h2>
                    </div>
                    <div class="dpemail-card-body">
                        <?php $this->render_system_info(); ?>
                    </div>
                </div>

                <div class="dpemail-card">
                    <div class="dpemail-card-header">
                        <h2 class="dpemail-card-title"><?php _e('Export/Import', 'dp-email-newsletter'); ?></h2>
                    </div>
                    <div class="dpemail-card-body">
                        <p><?php _e('Export settings or import configuration.', 'dp-email-newsletter'); ?></p>

                        <div class="dpemail-button-group dpemail-mb-md">
                            <button type="button" id="dpemail-export-settings" class="button button-secondary">
                                <?php _e('Export Settings', 'dp-email-newsletter'); ?>
                            </button>
                        </div>

                        <div class="dpemail-form-group">
                            <label for="dpemail-import-file"><?php _e('Import Settings:', 'dp-email-newsletter'); ?></label>
                            <div class="dpemail-flex dpemail-align-center dpemail-gap-sm">
                                <input type="file" id="dpemail-import-file" accept=".json" style="flex: 1;" />
                                <button type="button" id="dpemail-import-settings" class="button button-secondary">
                                    <?php _e('Import', 'dp-email-newsletter'); ?>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </div>

        <script>
        jQuery(document).ready(function($) {
            // Create database tables
            $('#dpemail-create-tables').click(function() {
                var button = $(this);
                var results = $('#dpemail-db-results');

                button.prop('disabled', true).text('Creating Tables...');

                $.post(ajaxurl, {
                    action: 'dpemail_create_tables',
                    nonce: '<?php echo wp_create_nonce('dpemail_tools'); ?>'
                }, function(response) {
                    button.prop('disabled', false).text('Create Database Tables');

                    if (response.success) {
                        results.html('<div class="notice notice-success"><p>Database tables created successfully! Please refresh the page.</p></div>');
                        setTimeout(function() {
                            location.reload();
                        }, 2000);
                    } else {
                        results.html('<div class="notice notice-error"><p>' + response.data + '</p></div>');
                    }
                });
            });

            // Database tools
            $('#dpemail-optimize-db').click(function() {
                var button = $(this);
                var results = $('#dpemail-db-results');

                button.prop('disabled', true).text('Optimizing...');

                $.post(ajaxurl, {
                    action: 'dpemail_optimize_db',
                    nonce: '<?php echo wp_create_nonce('dpemail_tools'); ?>'
                }, function(response) {
                    button.prop('disabled', false).text('Optimize Database');

                    if (response.success) {
                        results.html('<div class="notice notice-success"><p>Database optimized successfully</p></div>');
                    } else {
                        results.html('<div class="notice notice-error"><p>' + response.data + '</p></div>');
                    }
                });
            });

            $('#dpemail-cleanup-old').click(function() {
                if (!confirm('This will permanently delete old email records. Continue?')) {
                    return;
                }

                var button = $(this);
                var results = $('#dpemail-db-results');

                button.prop('disabled', true).text('Cleaning...');

                $.post(ajaxurl, {
                    action: 'dpemail_cleanup_old',
                    nonce: '<?php echo wp_create_nonce('dpemail_tools'); ?>'
                }, function(response) {
                    button.prop('disabled', false).text('Cleanup Old Records');

                    if (response.success) {
                        results.html('<div class="notice notice-success"><p>' + response.data.message + '</p></div>');
                    } else {
                        results.html('<div class="notice notice-error"><p>' + response.data + '</p></div>');
                    }
                });
            });

            // Export subscribers
            $('#dpemail-export-subscribers').click(function() {
                var button = $(this);
                var status = $('#export-status').val();
                var tags = $('#export-tags').val();

                button.prop('disabled', true).text('Exporting...');

                $.post(ajaxurl, {
                    action: 'dpemail_export_subscribers',
                    nonce: '<?php echo wp_create_nonce('dpemail_tools'); ?>',
                    status: status,
                    tags: tags
                }, function(response) {
                    button.prop('disabled', false).text('Export Subscribers');

                    if (response.success) {
                        // Create download link
                        var link = document.createElement('a');
                        link.href = 'data:text/csv;charset=utf-8,' + encodeURIComponent(response.data.csv);
                        link.download = response.data.filename;
                        link.click();

                        $('#import-results').show().html('<div class="notice notice-success"><p>Export completed! ' + response.data.count + ' subscribers exported.</p></div>');
                    } else {
                        $('#import-results').show().html('<div class="notice notice-error"><p>' + response.data + '</p></div>');
                    }
                });
            });

            // Import subscribers
            $('#dpemail-import-subscribers').click(function() {
                var button = $(this);
                var fileInput = document.getElementById('subscriber-import-file');
                var defaultStatus = $('#import-default-status').val();
                var updateExisting = $('#import-update-existing').val();
                var resultsDiv = $('#import-results');

                if (!fileInput.files[0]) {
                    alert('Please select a CSV file to import.');
                    return;
                }

                var formData = new FormData();
                formData.append('action', 'dpemail_import_subscribers');
                formData.append('nonce', '<?php echo wp_create_nonce('dpemail_tools'); ?>');
                formData.append('csv_file', fileInput.files[0]);
                formData.append('default_status', defaultStatus);
                formData.append('update_existing', updateExisting);

                button.prop('disabled', true).text('Importing...');
                resultsDiv.show().html('<div class="notice notice-info"><p>Processing import... Please wait.</p></div>');

                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: formData,
                    processData: false,
                    contentType: false,
                    success: function(response) {
                        button.prop('disabled', false).text('Import Subscribers');

                        if (response.success) {
                            var result = response.data;
                            var message = '<strong>Import completed!</strong><br>';
                            message += 'Imported: ' + result.imported + ' subscribers<br>';
                            message += 'Updated: ' + result.updated + ' subscribers<br>';
                            message += 'Skipped: ' + result.skipped + ' subscribers<br>';
                            if (result.errors.length > 0) {
                                message += 'Errors: ' + result.errors.length + ' (see details below)<br>';
                                message += '<details><summary>Error Details</summary><ul>';
                                result.errors.forEach(function(error) {
                                    message += '<li>' + error + '</li>';
                                });
                                message += '</ul></details>';
                            }

                            resultsDiv.html('<div class="notice notice-success"><p>' + message + '</p></div>');

                            // Clear file input
                            fileInput.value = '';
                        } else {
                            resultsDiv.html('<div class="notice notice-error"><p>' + response.data + '</p></div>');
                        }
                    },
                    error: function() {
                        button.prop('disabled', false).text('Import Subscribers');
                        resultsDiv.html('<div class="notice notice-error"><p>Import failed due to a server error.</p></div>');
                    }
                });
            });

            // Import from WordPress Users
            $('#dpemail-import-wp-users').click(function() {
                var button = $(this);
                var role = $('#wp-import-role').val();
                var status = $('#wp-import-status').val();
                var updateExisting = $('#wp-import-update-existing').val();
                var resultsDiv = $('#wp-import-results');

                if (!confirm('This will import WordPress user accounts as newsletter subscribers. Continue?')) {
                    return;
                }

                button.prop('disabled', true).text('Importing...');
                resultsDiv.show().html('<div class="notice notice-info"><p>Importing WordPress users... Please wait.</p></div>');

                $.post(ajaxurl, {
                    action: 'dpemail_import_wp_users',
                    nonce: '<?php echo wp_create_nonce('dpemail_tools'); ?>',
                    role: role,
                    default_status: status,
                    update_existing: updateExisting
                }, function(response) {
                    button.prop('disabled', false).html('<span class="dashicons dashicons-admin-users" style="margin-right: 5px;"></span> Import WordPress Users');

                    if (response.success) {
                        var result = response.data;
                        var message = '<strong>Import completed!</strong><br>';
                        message += 'Imported: ' + result.imported + ' subscribers<br>';
                        message += 'Updated: ' + result.updated + ' subscribers<br>';
                        message += 'Skipped: ' + result.skipped + ' subscribers<br>';
                        message += 'Total users processed: ' + result.total_users + '<br>';
                        if (result.errors.length > 0) {
                            message += 'Errors: ' + result.errors.length + '<br>';
                            message += '<details><summary>Error Details</summary><ul>';
                            result.errors.forEach(function(error) {
                                message += '<li>' + error + '</li>';
                            });
                            message += '</ul></details>';
                        }

                        resultsDiv.html('<div class="notice notice-success"><p>' + message + '</p></div>');
                    } else {
                        resultsDiv.html('<div class="notice notice-error"><p>' + response.data + '</p></div>');
                    }
                }).fail(function() {
                    button.prop('disabled', false).html('<span class="dashicons dashicons-admin-users" style="margin-right: 5px;"></span> Import WordPress Users');
                    resultsDiv.html('<div class="notice notice-error"><p>Import failed due to a server error.</p></div>');
                });
            });
        });
        </script>
        <?php
    }

    // Field rendering methods
    public function render_general_section(): void
    {
        echo '<p>' . __('General plugin settings and basic configuration.', 'dp-email-newsletter') . '</p>';
    }

    public function render_email_defaults_section(): void
    {
        echo '<p>' . __('Configure default email settings and sending options. These settings apply to all newsletters unless overridden.', 'dp-email-newsletter') . '</p>';
    }

    public function render_design_defaults_section(): void
    {
        echo '<p>' . __('Set default colors for newsletter elements. These will be used as defaults when creating new blocks.', 'dp-email-newsletter') . '</p>';
    }

    // General Settings Fields
    public function render_store_address_line_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $wc_address = class_exists('WooCommerce') ? get_option('woocommerce_store_address', '') : '';
        $address_line = $settings['store_address_line'] ?? $wc_address;

        echo '<input type="text" id="store_address_line" name="dpemail_wp_settings[store_address_line]" value="' . esc_attr($address_line) . '" class="regular-text" />';
        if (class_exists('WooCommerce')) {
            echo '<p class="description">' . __('Store address line. Defaults to WooCommerce store address if available.', 'dp-email-newsletter') . '</p>';
        } else {
            echo '<p class="description">' . __('Store address line for newsletter footers.', 'dp-email-newsletter') . '</p>';
        }
    }

    public function render_store_city_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $wc_city = class_exists('WooCommerce') ? get_option('woocommerce_store_city', '') : '';
        $city = $settings['store_city'] ?? $wc_city;

        echo '<input type="text" id="store_city" name="dpemail_wp_settings[store_city]" value="' . esc_attr($city) . '" class="regular-text" />';
        if (class_exists('WooCommerce')) {
            echo '<p class="description">' . __('Store city. Defaults to WooCommerce store city if available.', 'dp-email-newsletter') . '</p>';
        } else {
            echo '<p class="description">' . __('Store city for newsletter footers.', 'dp-email-newsletter') . '</p>';
        }
    }

    public function render_store_state_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $wc_state = class_exists('WooCommerce') ? get_option('woocommerce_default_country', '') : '';
        // Extract state from country:state format (e.g., "US:CA" -> "CA")
        $wc_state = $wc_state && str_contains($wc_state, ':') ? explode(':', $wc_state)[1] : '';
        $state = $settings['store_state'] ?? $wc_state;

        echo '<input type="text" id="store_state" name="dpemail_wp_settings[store_state]" value="' . esc_attr($state) . '" class="regular-text" />';
        if (class_exists('WooCommerce')) {
            echo '<p class="description">' . __('Store state/province. Defaults to WooCommerce store state if available.', 'dp-email-newsletter') . '</p>';
        } else {
            echo '<p class="description">' . __('Store state/province for newsletter footers.', 'dp-email-newsletter') . '</p>';
        }
    }

    public function render_store_postcode_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $wc_postcode = class_exists('WooCommerce') ? get_option('woocommerce_store_postcode', '') : '';
        $postcode = $settings['store_postcode'] ?? $wc_postcode;

        echo '<input type="text" id="store_postcode" name="dpemail_wp_settings[store_postcode]" value="' . esc_attr($postcode) . '" class="regular-text" />';
        if (class_exists('WooCommerce')) {
            echo '<p class="description">' . __('Store postcode/zip. Defaults to WooCommerce store postcode if available.', 'dp-email-newsletter') . '</p>';
        } else {
            echo '<p class="description">' . __('Store postcode/zip for newsletter footers.', 'dp-email-newsletter') . '</p>';
        }
    }

    // Email Defaults Tab
    public function render_queue_section(): void
    {
        echo '<p>' . __('Configure how newsletters are queued and processed. Adjust these settings to optimize performance for large campaigns.', 'dp-email-newsletter') . '</p>';

        // Display queue status
        $send_queue = new \DpemailWP\Newsletter\SendQueue();
        $stats = $send_queue->get_queue_stats();
        $pending = \intval($stats['pending'] ?? 0);

        if ($pending > 0) {
            echo '<div class="notice notice-info inline">';
            echo '<p><strong>' . \sprintf(__('%d emails pending in queue', 'dp-email-newsletter'), $pending) . '</strong></p>';
            echo '</div>';
        }
    }

    public function render_queue_batch_size_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $batch_size = isset($settings['queue_batch_size']) ? \intval($settings['queue_batch_size']) : 100;

        echo '<input type="number" id="queue_batch_size" name="dpemail_wp_settings[queue_batch_size]" value="' . esc_attr($batch_size) . '" min="25" max="500" step="25" />';
        echo '<p class="description">' . __('Number of emails to process per batch (25-500). Higher values process faster but use more memory. Default: 100', 'dp-email-newsletter') . '</p>';
    }

    public function render_send_rate_limit_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $rate_limit = isset($settings['send_rate_limit']) ? \intval($settings['send_rate_limit']) : 100;

        echo '<input type="number" id="send_rate_limit" name="dpemail_wp_settings[send_rate_limit]" value="' . esc_attr($rate_limit) . '" min="0" max="1000" step="10" />';
        echo '<p class="description">' . __('Maximum emails to send per minute (0 = unlimited). Use this to throttle sending and avoid hitting API rate limits. Default: 100', 'dp-email-newsletter') . '</p>';
    }

    public function render_queue_system_cron_field(): void
    {
        $send_queue = new \DpemailWP\Newsletter\SendQueue();
        $cron_info = $send_queue->get_system_cron_command();

        echo '<div class="dpemail-system-cron-info">';
        echo '<p class="description">' . __('For better scalability, configure your server to trigger queue processing via system cron instead of WordPress cron.', 'dp-email-newsletter') . '</p>';

        echo '<h4>' . __('Recommended: Use System Cron', 'dp-email-newsletter') . '</h4>';
        echo '<p class="description">' . __('Add this to your crontab (runs every minute):', 'dp-email-newsletter') . '</p>';
        echo '<pre style="background: #f5f5f5; padding: 10px; border-radius: 4px; overflow-x: auto;">';
        echo esc_html($cron_info['rest_command']);
        echo '</pre>';

        echo '<h4>' . __('Alternative: Use WP-CLI', 'dp-email-newsletter') . '</h4>';
        echo '<pre style="background: #f5f5f5; padding: 10px; border-radius: 4px; overflow-x: auto;">';
        echo esc_html('*/1 * * * * cd ' . ABSPATH . ' && ' . $cron_info['wp_cli_command']);
        echo '</pre>';

        echo '<h4>' . __('Alternative: Use WordPress Cron URL', 'dp-email-newsletter') . '</h4>';
        echo '<pre style="background: #f5f5f5; padding: 10px; border-radius: 4px; overflow-x: auto;">';
        echo esc_html('*/1 * * * * curl -X POST "' . $cron_info['wp_cron_url'] . '" > /dev/null 2>&1');
        echo '</pre>';

        echo '<p class="description"><strong>' . __('API Key:', 'dp-email-newsletter') . '</strong> <code>' . esc_html($cron_info['api_key']) . '</code></p>';
        echo '<p class="description">' . __('Keep this API key secure. It is used to authenticate REST API requests from your system cron.', 'dp-email-newsletter') . '</p>';
        echo '</div>';
    }

    public function render_advanced_section(): void
    {
        echo '<p>' . __('Advanced configuration including fallback settings and technical options.', 'dp-email-newsletter') . '</p>';
    }

    /**
     * Render provider selection field
     */
    public function render_provider_selection_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $selected_provider = $settings['email_provider'] ?? EmailServiceFactory::get_selected_provider();
        $provider_options = EmailServiceFactory::get_provider_options();

        echo '<div class="dpemail-provider-selection">';

        foreach ($provider_options as $provider_key => $provider_info) {
            $checked = ($provider_key === $selected_provider) ? 'checked' : '';
            $recommended_badge = $provider_info['recommended'] ? ' <span class="dpemail-recommended-badge">Recommended</span>' : '';

            echo '<div class="dpemail-provider-option">';
            echo '<label class="dpemail-provider-label">';
            echo '<input type="radio" name="dpemail_wp_settings[email_provider]" value="' . esc_attr($provider_key) . '" ' . $checked . ' />';
            echo '<div class="dpemail-provider-info">';
            echo '<strong>' . esc_html($provider_info['display_name']) . '</strong>' . $recommended_badge;
            echo '<p class="description">' . esc_html($provider_info['description']) . '</p>';
            echo '<ul class="dpemail-feature-list">';
            foreach ($provider_info['features'] as $feature) {
                echo '<li>✓ ' . esc_html($feature) . '</li>';
            }
            echo '</ul>';
            echo '</div>';
            echo '</label>';
            echo '</div>';
        }

        // Provider status indicator
        echo '<div id="provider-status" class="dpemail-provider-status"></div>';

        echo '</div>';

        // Add inline CSS for styling
        echo '<style>
        .dpemail-provider-selection { margin: 10px 0; }
        .dpemail-provider-option {
            border: 1px solid #ddd;
            border-radius: 4px;
            margin: 10px 0;
            padding: 15px;
            background: #fafafa;
        }
        .dpemail-provider-option input[type="radio"]:checked + .dpemail-provider-info {
            background: #e7f3ff;
            border-left: 3px solid #0073aa;
            padding-left: 10px;
        }
        .dpemail-recommended-badge {
            background: #00a32a;
            color: white;
            padding: 2px 6px;
            border-radius: 3px;
            font-size: 11px;
            font-weight: normal;
        }
        .dpemail-feature-list {
            margin: 5px 0 0 0;
            padding-left: 15px;
            font-size: 12px;
            color: #666;
        }
        .dpemail-feature-list li {
            margin: 2px 0;
        }
        .dpemail-provider-status {
            margin-top: 10px;
            padding: 10px;
            border-radius: 4px;
        }
        .dpemail-provider-status.success {
            background: #d1e7dd;
            color: #0f5132;
            border: 1px solid #badbcc;
        }
        .dpemail-provider-status.error {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }
        </style>';

        // Add JavaScript for real-time validation and interactive functionality
        echo '<script>
        document.addEventListener("DOMContentLoaded", function() {
            const providerRadios = document.querySelectorAll("input[name=\'dpemail_wp_settings[email_provider]\']");
            const statusDiv = document.getElementById("provider-status");
            const mailerooSettings = document.querySelectorAll(".maileroo-settings");
            const emailitSettings = document.querySelectorAll(".dpemail-settings");

            function toggleProviderSettings() {
                const selectedProvider = document.querySelector("input[name=\'dpemail_wp_settings[email_provider]\']:checked")?.value;
                if (!selectedProvider) return;

                // Show/hide provider-specific settings
                mailerooSettings.forEach(el => el.style.display = selectedProvider === "maileroo" ? "block" : "none");
                emailitSettings.forEach(el => el.style.display = selectedProvider === "emailit" ? "block" : "none");

                // Update status
                statusDiv.innerHTML = "✓ " + selectedProvider.charAt(0).toUpperCase() + selectedProvider.slice(1) + " selected";
                statusDiv.className = "dpemail-provider-status success";
            }

            providerRadios.forEach(radio => {
                radio.addEventListener("change", toggleProviderSettings);
            });

            // Connection test handlers
            const testMailerooBtn = document.getElementById("test-maileroo-connection");
            const testEmailitBtn = document.getElementById("test-dpemail-connection");
            const generateSecretBtn = document.getElementById("generate-webhook-secret");

            if (testMailerooBtn) {
                testMailerooBtn.addEventListener("click", function() {
                    const apiKey = document.getElementById("maileroo_api_key").value;
                    if (!apiKey) {
                        alert("Please enter a Maileroo API key first");
                        return;
                    }

                    this.disabled = true;
                    this.textContent = "Testing...";

                    fetch(ajaxurl, {
                        method: "POST",
                        headers: {"Content-Type": "application/x-www-form-urlencoded"},
                        body: new URLSearchParams({
                            action: "dpemail_test_maileroo_connection",
                            api_key: apiKey,
                            nonce: "' . wp_create_nonce('dpemail_test_maileroo_api') . '"
                        })
                    })
                    .then(response => response.json())
                    .then(data => {
                        const statusDiv = document.getElementById("maileroo-connection-status");
                        if (data.success) {
                            statusDiv.innerHTML = "<p style=\"color: green;\">✓ " + data.data.message + "</p>";
                        } else {
                            statusDiv.innerHTML = "<p style=\"color: red;\">✗ " + data.data + "</p>";
                        }
                        this.disabled = false;
                        this.textContent = "Test Connection";
                    })
                    .catch(error => {
                        document.getElementById("maileroo-connection-status").innerHTML = "<p style=\"color: red;\">✗ Connection test failed</p>";
                        this.disabled = false;
                        this.textContent = "Test Connection";
                    });
                });
            }

            if (testEmailitBtn) {
                testEmailitBtn.addEventListener("click", function() {
                    const apiKey = document.getElementById("emailit_api_key").value;
                    if (!apiKey) {
                        alert("Please enter an API key first");
                        return;
                    }

                    this.disabled = true;
                    this.textContent = "Testing...";

                    fetch(ajaxurl, {
                        method: "POST",
                        headers: {"Content-Type": "application/x-www-form-urlencoded"},
                        body: new URLSearchParams({
                            action: "dpemail_test_dpemail_connection",
                            api_key: apiKey,
                            nonce: "' . wp_create_nonce('dpemail_test_dpemail_api') . '"
                        })
                    })
                    .then(response => response.json())
                    .then(data => {
                        const statusDiv = document.getElementById("dpemail-connection-status");
                        if (data.success) {
                            statusDiv.innerHTML = "<p style=\"color: green;\">✓ " + data.data.message + "</p>";
                        } else {
                            statusDiv.innerHTML = "<p style=\"color: red;\">✗ " + data.data + "</p>";
                        }
                        this.disabled = false;
                        this.textContent = "Test Connection";
                    })
                    .catch(error => {
                        document.getElementById("dpemail-connection-status").innerHTML = "<p style=\"color: red;\">✗ Connection test failed</p>";
                        this.disabled = false;
                        this.textContent = "Test Connection";
                    });
                });
            }

            if (generateSecretBtn) {
                generateSecretBtn.addEventListener("click", function() {
                    this.disabled = true;
                    this.textContent = "Generating...";

                    fetch(ajaxurl, {
                        method: "POST",
                        headers: {"Content-Type": "application/x-www-form-urlencoded"},
                        body: new URLSearchParams({
                            action: "dpemail_generate_webhook_secret",
                            nonce: "' . wp_create_nonce('dpemail_generate_webhook_secret') . '"
                        })
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            document.getElementById("maileroo_webhook_secret").value = data.data.secret;
                            alert("Webhook secret generated successfully!");
                        } else {
                            alert("Failed to generate secret: " + data.data);
                        }
                        this.disabled = false;
                        this.textContent = "Generate Secret";
                    })
                    .catch(error => {
                        alert("Failed to generate webhook secret");
                        this.disabled = false;
                        this.textContent = "Generate Secret";
                    });
                });
            }

            // Initial setup
            toggleProviderSettings();
        });
        </script>';
    }

    /**
     * Render Maileroo API key field
     */
    public function render_maileroo_api_key_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $stored_encrypted = get_option('dpemail_secret_maileroo_api_key', '');
        $api_key = \is_string($stored_encrypted) && $stored_encrypted !== ''
            ? Encryption::decrypt($stored_encrypted)
            : '';
        $is_encrypted = !empty($stored_encrypted);
        $selected_provider = $settings['email_provider'] ?? EmailServiceFactory::get_selected_provider();

        // Show/hide based on selected provider
        $display_style = ($selected_provider === 'maileroo') ? '' : 'style="display:none;"';

        echo '<div class="maileroo-settings" ' . $display_style . '>';
        echo '<input type="password" id="maileroo_api_key" name="dpemail_wp_settings[maileroo_api_key]" value="' . esc_attr($api_key) . '" class="regular-text" />';
        echo '<button type="button" class="button" id="test-maileroo-connection">Test Connection</button>';
        echo '<p class="description">' . __('Your Maileroo API key. Get it from your Maileroo dashboard. This will be encrypted when saved.', 'dp-email-newsletter') . '</p>';

        if ($is_encrypted) {
            echo '<p class="description" style="color: green;">✓ ' . __('API key is encrypted', 'dp-email-newsletter') . '</p>';
        }

        echo '<div id="maileroo-connection-status"></div>';
        echo '</div>';
    }

    /**
     * Render Maileroo webhook secret field
     */
    public function render_maileroo_webhook_secret_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $stored_webhook_secret = get_option('dpemail_secret_maileroo_webhook_secret', '');
        $webhook_secret = \is_string($stored_webhook_secret) && $stored_webhook_secret !== ''
            ? Encryption::decrypt($stored_webhook_secret)
            : '';
        $selected_provider = $settings['email_provider'] ?? EmailServiceFactory::get_selected_provider();

        // Show/hide based on selected provider
        $display_style = ($selected_provider === 'maileroo') ? '' : 'style="display:none;"';

        echo '<div class="maileroo-settings" ' . $display_style . '>';
        echo '<input type="password" id="maileroo_webhook_secret" name="dpemail_wp_settings[maileroo_webhook_secret]" value="' . esc_attr($webhook_secret) . '" class="regular-text" />';
        echo '<button type="button" class="button" id="test-maileroo-webhook">' . esc_html(__('Test Webhook', 'dp-email-newsletter')) . '</button>';
        echo '<span id="test-maileroo-webhook-result" class="description" style="margin-left:10px;"></span>';
        echo '<p class="description">' . __('Paste the secret generated in your Maileroo dashboard, then test the endpoint.', 'dp-email-newsletter') . '</p>';

        // Show webhook URL
        $webhook_url = rest_url('dpemail/v1/webhook');
        echo '<p class="description"><strong>Webhook URL:</strong> <code id="maileroo-webhook-url">' . esc_html($webhook_url) . '</code> ';
        echo '<button type="button" class="button-link" id="copy-webhook-url">' . esc_html(__('Copy', 'dp-email-newsletter')) . '</button></p>';
        echo '</div>';
    }

    /**
     * Render Legacy API key field
     */
    public function render_dpemail_api_key_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $stored_encrypted = get_option('dpemail_secret_emailit_api_key', '');
        if (\is_string($stored_encrypted) && $stored_encrypted !== '') {
            $api_key = Encryption::decrypt($stored_encrypted);
            $is_encrypted = true;
        } else {
            $api_key = get_option('emailit_wp_api_key', '');
            $is_encrypted = false;
        }
        $selected_provider = $settings['email_provider'] ?? EmailServiceFactory::get_selected_provider();

        // Show/hide based on selected provider
        $display_style = ($selected_provider === 'emailit') ? '' : 'style="display:none;"';

        echo '<div class="dpemail-settings" ' . $display_style . '>';
        echo '<input type="password" id="emailit_api_key" name="dpemail_wp_settings[emailit_api_key]" value="' . esc_attr($api_key) . '" class="regular-text" />';
        echo '<button type="button" class="button" id="test-dpemail-connection">Test Connection</button>';
        echo '<p class="description">' . __('Your legacy API key. This will be encrypted when saved.', 'dp-email-newsletter') . '</p>';

        if ($is_encrypted) {
            echo '<p class="description" style="color: green;">✓ ' . __('API key is encrypted', 'dp-email-newsletter') . '</p>';
        }

        echo '<div id="dpemail-connection-status"></div>';
        echo '</div>';
    }

    public function render_tracking_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $enable_tracking = $settings['enable_tracking'] ?? true;

        echo '<label><input type="checkbox" name="dpemail_wp_settings[enable_tracking]" value="1" ' . checked($enable_tracking, true, false) . ' /> ';
        echo __('Enable email open and click tracking', 'dp-email-newsletter') . '</label>';
        echo '<p class="description">' . __('On by default. When ticked, Maileroo adds an open pixel to each email and rewrites links so clicks can be counted. When unticked, newsletters and other emails sent through Maileroo carry no open pixel and no rewritten links, and open and click figures stop being recorded. Opens and clicks share this one switch.', 'dp-email-newsletter') . '</p>';
    }

    public function render_attachments_field(): void
    {
        $settings = get_option('dpemail_advanced_options', []);
        $enable_attachments = $settings['enable_attachments'] ?? true;
        $max_size = $settings['max_attachment_size'] ?? 5242880;

        echo '<label><input type="checkbox" name="dpemail_advanced_options[enable_attachments]" value="1" ' . checked($enable_attachments, true, false) . ' /> ';
        echo __('Enable email attachments', 'dp-email-newsletter') . '</label><br><br>';

        echo '<label>' . __('Maximum attachment size (MB):', 'dp-email-newsletter') . ' ';
        echo '<input type="number" name="dpemail_advanced_options[max_attachment_size_mb]" value="' . ($max_size / 1048576) . '" min="1" max="25" step="0.1" /></label>';
    }

    public function render_fallback_field(): void
    {
        $settings = get_option('dpemail_advanced_options', []);
        $fallback_enabled = $settings['fallback_enabled'] ?? true;
        $fallback_threshold = $settings['fallback_threshold'] ?? 3;

        echo '<label><input type="checkbox" name="dpemail_advanced_options[fallback_enabled]" value="1" ' . checked($fallback_enabled, true, false) . ' /> ';
        echo __('Enable fallback to WordPress mail when API fails', 'dp-email-newsletter') . '</label><br><br>';

        echo '<label>' . __('Failure threshold:', 'dp-email-newsletter') . ' ';
        echo '<input type="number" name="dpemail_advanced_options[fallback_threshold]" value="' . $fallback_threshold . '" min="1" max="10" /></label>';
        echo '<p class="description">' . __('Number of consecutive failures before using fallback', 'dp-email-newsletter') . '</p>';
    }

    public function render_webhook_test_mode_field(): void
    {
        $settings = get_option('dpemail_advanced_options', []);
        $test_mode = !empty($settings['webhook_test_mode']);
        echo '<label><input type="checkbox" name="dpemail_advanced_options[webhook_test_mode]" value="1" ' . checked($test_mode, true, false) . ' /> ';
        echo __('Bypass webhook signature verification (testing only).', 'dp-email-newsletter') . '</label>';
        echo '<p class="description">' . __('Leave unchecked in production. When enabled, webhook requests are accepted without signature verification.', 'dp-email-newsletter') . '</p>';
    }

    public function render_skip_domain_match_field(): void
    {
        $settings = get_option('dpemail_advanced_options', []);
        $skip = !empty($settings['skip_domain_match']);
        echo '<label><input type="checkbox" name="dpemail_advanced_options[skip_domain_match]" value="1" ' . checked($skip, true, false) . ' /> ';
        echo __('Process webhook events even if the sender domain does not match this site.', 'dp-email-newsletter') . '</label>';
        echo '<p class="description">' . __('By default, the plugin rejects webhook payloads whose <code>from</code> address or <code>message_id</code> references a different domain than this WordPress site — this prevents cross-site contamination when the same Maileroo account has webhook URLs registered against multiple sites. Enable only if you intentionally aggregate events from multiple domains into this install.', 'dp-email-newsletter') . '</p>';
    }

    public function render_disable_signup_form_css_field(): void
    {
        $settings = get_option('dpemail_advanced_options', []);
        $disabled = !empty($settings['disable_signup_form_css']);
        echo '<label><input type="checkbox" name="dpemail_advanced_options[disable_signup_form_css]" value="1" ' . checked($disabled, true, false) . ' /> ';
        echo __('Disable the plugin\'s frontend signup-form stylesheet — your theme provides all form styling.', 'dp-email-newsletter') . '</label>';
        echo '<p class="description">' . __('Dequeues the <code>dpemail-signup-form</code> stylesheet on the frontend only; the block editor preview stays styled and the form\'s JavaScript (validation, AJAX submit) is unaffected. The block Style panel\'s values are still printed as <code>--dpemail-*</code> CSS variables, so theme CSS can opt in to them via <code>var(--dpemail-primary-color)</code> etc.', 'dp-email-newsletter') . '</p>';
    }

    public function render_verbose_webhook_logs_field(): void
    {
        $settings = get_option('dpemail_advanced_options', []);
        $verbose = !empty($settings['verbose_webhook_logs']);
        echo '<label><input type="checkbox" name="dpemail_advanced_options[verbose_webhook_logs]" value="1" ' . checked($verbose, true, false) . ' /> ';
        echo __('Log every received webhook attempt (not just failures).', 'dp-email-newsletter') . '</label>';
        echo '<p class="description">' . __('Off by default. When off, only signature failures and processing errors are logged — successful webhook deliveries are still stored as events but their pre-verification log line is suppressed (saves ~200–500ms per request and one DB write). Turn on while troubleshooting a specific webhook problem, then turn off again.', 'dp-email-newsletter') . '</p>';
    }

    public function render_maileroo_domain_id_field(): void
    {
        $settings = get_option('dpemail_advanced_options', []);
        $domain_id = !empty($settings['maileroo_domain_id']) ? (int) $settings['maileroo_domain_id'] : '';
        echo '<input type="number" id="maileroo_domain_id" name="dpemail_advanced_options[maileroo_domain_id]" value="' . esc_attr((string) $domain_id) . '" class="small-text" min="1" />';
        echo '<p class="description">' . __('The numeric Maileroo Domain ID for this site\'s sending domain (e.g. 12345). When set, incoming webhooks are validated against the <code>X-Maileroo-Domain-Id</code> header — more reliable than the payload hostname heuristic. Find your Domain ID in the Maileroo dashboard under Sending Domains. Leave empty to use payload-based domain matching instead.', 'dp-email-newsletter') . '</p>';
    }

    public function render_health_check_section(): void
    {
        echo '<p>' . __('Automatically test email sending daily to ensure your email service is working correctly. You will receive alert emails only if tests fail.', 'dp-email-newsletter') . '</p>';
    }

    public function render_health_check_enabled_field(): void
    {
        $health_settings = \DpemailWP\Admin\HealthCheck::get_settings();
        $enabled = $health_settings['enabled'] ?? true;

        echo '<label><input type="checkbox" name="dpemail_health_check_settings[enabled]" value="1" ' . checked($enabled, true, false) . ' /> ';
        echo __('Enable daily health checks', 'dp-email-newsletter') . '</label>';
        echo '<p class="description">' . __('Automatically test email sending once per day.', 'dp-email-newsletter') . '</p>';
    }

    public function render_health_check_time_field(): void
    {
        $health_settings = \DpemailWP\Admin\HealthCheck::get_settings();
        $check_time = $health_settings['check_time'] ?? '06:00';

        echo '<input type="time" name="dpemail_health_check_settings[check_time]" value="' . esc_attr($check_time) . '" class="regular-text" />';
        echo '<p class="description">' . __('Time of day to run the health check (server time).', 'dp-email-newsletter') . '</p>';
    }

    public function render_health_check_emails_field(): void
    {
        $health_settings = \DpemailWP\Admin\HealthCheck::get_settings();
        $test_email = $health_settings['test_email'] ?? get_option('admin_email');
        $alert_email = $health_settings['alert_email'] ?? get_option('admin_email');

        echo '<div style="margin-bottom: 10px;">';
        echo '<label>' . __('Test email recipient:', 'dp-email-newsletter') . '<br>';
        echo '<input type="email" name="dpemail_health_check_settings[test_email]" value="' . esc_attr($test_email) . '" class="regular-text" />';
        echo '</label>';
        echo '<p class="description">' . __('Where to send daily test emails.', 'dp-email-newsletter') . '</p>';
        echo '</div>';

        echo '<div>';
        echo '<label>' . __('Alert email recipient:', 'dp-email-newsletter') . '<br>';
        echo '<input type="email" name="dpemail_health_check_settings[alert_email]" value="' . esc_attr($alert_email) . '" class="regular-text" />';
        echo '</label>';
        echo '<p class="description">' . __('Where to send failure alerts (uses wp_mail as fallback).', 'dp-email-newsletter') . '</p>';
        echo '</div>';
    }

    public function render_health_check_status_field(): void
    {
        $last_check = \DpemailWP\Admin\HealthCheck::get_last_check();

        if (!$last_check) {
            echo '<p><em>' . __('No health checks have been run yet.', 'dp-email-newsletter') . '</em></p>';
            echo '<button type="button" id="run-manual-health-check" class="button button-secondary">' . __('Run Check Now', 'dp-email-newsletter') . '</button>';
            echo '<div id="health-check-result" style="margin-top: 10px;"></div>';

            // Add JavaScript for manual check (same as below)
            $this->render_health_check_javascript();
            return;
        }

        $status_class = $last_check['success'] ? 'notice-success' : 'notice-error';
        $status_icon = $last_check['success'] ? '✓' : '✗';
        $status_text = $last_check['success'] ? __('Passed', 'dp-email-newsletter') : __('Failed', 'dp-email-newsletter');

        echo '<div class="notice ' . $status_class . ' inline" style="margin: 0; padding: 10px;">';
        echo '<p style="margin: 0;"><strong>' . $status_icon . ' ' . $status_text . '</strong></p>';
        echo '<p style="margin: 5px 0 0 0;">';
        echo '<strong>' . __('Last check:', 'dp-email-newsletter') . '</strong> ' . esc_html($last_check['timestamp']) . '<br>';
        echo '<strong>' . __('Duration:', 'dp-email-newsletter') . '</strong> ' . esc_html($last_check['duration']) . 's<br>';
        if (!$last_check['success']) {
            echo '<strong>' . __('Error:', 'dp-email-newsletter') . '</strong> ' . esc_html($last_check['message']);
        }
        echo '</p>';
        echo '</div>';

        echo '<p style="margin-top: 10px;">';
        echo '<button type="button" id="run-manual-health-check" class="button button-secondary">' . __('Run Check Now', 'dp-email-newsletter') . '</button>';
        echo '</p>';
        echo '<div id="health-check-result" style="margin-top: 10px;"></div>';

        // Add JavaScript for manual check
        $this->render_health_check_javascript();
    }

    /**
     * Render JavaScript for health check button
     */
    private function render_health_check_javascript(): void
    {
        ?>
        <script>
        jQuery(document).ready(function($) {
            console.log('Health check button initialized');

            $('#run-manual-health-check').on('click', function(e) {
                e.preventDefault();
                console.log('Health check button clicked');

                var button = $(this);
                var resultDiv = $('#health-check-result');

                button.prop('disabled', true).text('<?php echo esc_js(__('Running...', 'dp-email-newsletter')); ?>');
                resultDiv.html('<div class="notice notice-info inline"><p><?php echo esc_js(__('Running health check...', 'dp-email-newsletter')); ?></p></div>');

                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'dpemail_run_manual_health_check',
                        nonce: '<?php echo wp_create_nonce('dpemail_manual_health_check'); ?>'
                    },
                    success: function(response) {
                        console.log('AJAX response:', response);
                        button.prop('disabled', false).text('<?php echo esc_js(__('Run Check Now', 'dp-email-newsletter')); ?>');

                        if (response.success) {
                            var data = response.data;
                            var statusClass = data.success ? 'notice-success' : 'notice-error';
                            var statusIcon = data.success ? '✓' : '✗';
                            var statusText = data.success ? '<?php echo esc_js(__('Passed', 'dp-email-newsletter')); ?>' : '<?php echo esc_js(__('Failed', 'dp-email-newsletter')); ?>';

                            var html = '<div class="notice ' + statusClass + ' inline"><p><strong>' + statusIcon + ' ' + statusText + '</strong></p>';
                            html += '<p>';
                            html += '<strong><?php echo esc_js(__('Duration:', 'dp-email-newsletter')); ?></strong> ' + data.duration + 's<br>';
                            if (!data.success) {
                                html += '<strong><?php echo esc_js(__('Error:', 'dp-email-newsletter')); ?></strong> ' + data.message;
                            } else {
                                html += '<?php echo esc_js(__('All checks passed successfully!', 'dp-email-newsletter')); ?>';
                            }
                            html += '</p></div>';
                            resultDiv.html(html);

                            // Reload page after 2 seconds to update status
                            setTimeout(function() {
                                location.reload();
                            }, 2000);
                        } else {
                            resultDiv.html('<div class="notice notice-error inline"><p>' + (response.data || 'Unknown error') + '</p></div>');
                        }
                    },
                    error: function(jqXHR, textStatus, errorThrown) {
                        console.error('AJAX error:', textStatus, errorThrown);
                        console.error('Response:', jqXHR.responseText);
                        button.prop('disabled', false).text('<?php echo esc_js(__('Run Check Now', 'dp-email-newsletter')); ?>');
                        resultDiv.html('<div class="notice notice-error inline"><p><?php echo esc_js(__('AJAX Error:', 'dp-email-newsletter')); ?> ' + textStatus + '</p></div>');
                    }
                });
            });
        });
        </script>
        <?php
    }

    public function render_from_name_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $from_name = $settings['default_from_name'] ?? get_bloginfo('name');

        echo '<input type="text" id="default_from_name" name="dpemail_wp_settings[default_from_name]" value="' . esc_attr($from_name) . '" class="regular-text" />';
        echo '<p class="description">' . __('Default name for outgoing emails. Used when newsletters don\'t specify a from name.', 'dp-email-newsletter') . '</p>';
    }

    public function render_from_email_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $from_email = $settings['default_from_email'] ?? get_option('admin_email');

        echo '<input type="email" id="default_from_email" name="dpemail_wp_settings[default_from_email]" value="' . esc_attr($from_email) . '" class="regular-text" />';
        echo '<p class="description">' . __('Default email address for outgoing emails. Used when newsletters don\'t specify a from email.', 'dp-email-newsletter') . '</p>';
    }

    public function render_reply_to_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $reply_to = $settings['default_reply_to'] ?? get_option('admin_email');

        echo '<input type="email" id="default_reply_to" name="dpemail_wp_settings[default_reply_to]" value="' . esc_attr($reply_to) . '" class="regular-text" />';
        echo '<p class="description">' . __('Default reply-to email address. Used when newsletters don\'t specify a reply-to email.', 'dp-email-newsletter') . '</p>';
    }

    public function render_force_from_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $force_from = !empty($settings['force_from']);

        echo '<label><input type="checkbox" name="dpemail_wp_settings[force_from]" value="1" ' . checked($force_from, true, false) . ' /> ';
        echo __('Always use the Default From Name and Default From Email above', 'dp-email-newsletter') . '</label>';
        echo '<p class="description">' . __('When enabled, any From: header set by other plugins (e.g. WooCommerce, forms) is overridden with the addresses configured above. Useful when third-party plugins set an unverified sender domain that Maileroo would reject.', 'dp-email-newsletter') . '</p>';
    }

    public function render_route_system_emails_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $route_system = !empty($settings['route_system_emails']);

        echo '<label><input type="checkbox" name="dpemail_wp_settings[route_system_emails]" value="1" ' . checked($route_system, true, false) . ' /> ';
        echo __('Route WordPress system emails through Maileroo', 'dp-email-newsletter') . '</label>';
        echo '<p class="description">' . __('When enabled, WordPress system emails (password resets, new user notifications, etc.) will be sent through Maileroo instead of the default WordPress mail system.', 'dp-email-newsletter') . '</p>';
        echo '<p class="description"><strong>' . __('Note:', 'dp-email-newsletter') . '</strong> ' . __('Ensure your Maileroo API key is configured before enabling this option. Disabling WordPress default mail may affect delivery if Maileroo is unavailable.', 'dp-email-newsletter') . '</p>';
    }

    public function render_route_woocommerce_emails_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $route_wc = !empty($settings['route_woocommerce_emails']);
        $woocommerce_active = class_exists('WooCommerce');

        if (!$woocommerce_active) {
            echo '<p class="description" style="color: #666;">' . __('WooCommerce is not active. Enable this setting after installing WooCommerce.', 'dp-email-newsletter') . '</p>';
            return;
        }

        echo '<label><input type="checkbox" name="dpemail_wp_settings[route_woocommerce_emails]" value="1" ' . checked($route_wc, true, false) . ' /> ';
        echo __('Route WooCommerce emails through Maileroo', 'dp-email-newsletter') . '</label>';
        echo '<p class="description">' . __('When enabled, WooCommerce emails (order confirmations, shipping notifications, etc.) will be sent through Maileroo instead of the default WordPress mail system.', 'dp-email-newsletter') . '</p>';
        echo '<p class="description"><strong>' . __('Note:', 'dp-email-newsletter') . '</strong> ' . __('Ensure your Maileroo API key is configured before enabling this option. Disabling WordPress default mail may affect delivery if Maileroo is unavailable.', 'dp-email-newsletter') . '</p>';
    }

    // Design Defaults Color Fields
    public function render_default_text_color_field(): void
    {
        $this->render_color_field_with_picker('default_text_color', __('Default text color for newsletter content.', 'dp-email-newsletter'));
    }

    public function render_default_background_color_field(): void
    {
        $this->render_color_field_with_picker('default_background_color', __('Default background color for newsletter containers.', 'dp-email-newsletter'));
    }

    public function render_default_button_bg_color_field(): void
    {
        $this->render_color_field_with_picker('default_button_background_color', __('Default background color for newsletter buttons.', 'dp-email-newsletter'));
    }

    public function render_default_button_text_color_field(): void
    {
        $this->render_color_field_with_picker('default_button_text_color', __('Default text color for newsletter buttons.', 'dp-email-newsletter'));
    }

    public function render_default_header_type_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $type = $settings['default_header_type'] ?? 'text';

        $options = [
            'text'     => __('Text only (site name as heading)', 'dp-email-newsletter'),
            'logo'     => __('Logo only', 'dp-email-newsletter'),
            'logo_text' => __('Logo + text', 'dp-email-newsletter'),
        ];

        foreach ($options as $value => $label) {
            echo '<label style="display:block;margin-bottom:6px;">';
            echo '<input type="radio" name="dpemail_wp_settings[default_header_type]" value="' . esc_attr($value) . '"' . checked($type, $value, false) . ' style="margin-right:6px;" class="dpemail-header-type-radio">';
            echo esc_html($label);
            echo '</label>';
        }
        echo '<p class="description">' . esc_html__('What to show in email headers — applies to newsletters and contact form emails. Individual newsletter header blocks can override this.', 'dp-email-newsletter') . '</p>';
    }

    public function render_default_logo_url_field(): void
    {
        $settings  = get_option('dpemail_wp_settings', []);
        $logo_url  = $settings['default_logo_url'] ?? '';

        echo '<div class="dpemail-logo-field-wrap">';
        echo '<div class="dpemail-logo-preview" style="margin-bottom:8px;min-height:0;">';
        if ($logo_url) {
            echo '<img src="' . esc_url($logo_url) . '" alt="" style="max-height:60px;max-width:300px;display:block;border:1px solid #dcdcde;border-radius:4px;padding:4px;background:#fff;">';
        }
        echo '</div>';
        echo '<input type="hidden" id="default_logo_url" name="dpemail_wp_settings[default_logo_url]" value="' . esc_attr($logo_url) . '" class="dpemail-logo-url-input">';
        echo '<button type="button" class="button dpemail-logo-upload-btn">' . ($logo_url ? esc_html__('Change Logo', 'dp-email-newsletter') : esc_html__('Select Logo', 'dp-email-newsletter')) . '</button>';
        if ($logo_url) {
            echo ' <button type="button" class="button dpemail-logo-remove-btn">' . esc_html__('Remove Logo', 'dp-email-newsletter') . '</button>';
        }
        echo '</div>';
        echo '<p class="description">' . esc_html__('Default logo used in email headers. Can be overridden per newsletter in the Header block.', 'dp-email-newsletter') . '</p>';
    }

    public function render_default_logo_max_height_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $height   = $settings['default_logo_max_height'] ?? 60;

        echo '<input type="number" id="default_logo_max_height" name="dpemail_wp_settings[default_logo_max_height]" value="' . esc_attr((string) $height) . '" min="20" max="200" step="1"> px';
        echo '<p class="description">' . esc_html__('Maximum height for the logo image in emails (20–200 px). Width scales automatically.', 'dp-email-newsletter') . '</p>';
    }

    public function render_default_logo_alignment_field(): void
    {
        $settings  = get_option('dpemail_wp_settings', []);
        $alignment = $settings['default_logo_alignment'] ?? 'center';

        echo '<select id="default_logo_alignment" name="dpemail_wp_settings[default_logo_alignment]">';
        foreach (['left' => __('Left', 'dp-email-newsletter'), 'center' => __('Center', 'dp-email-newsletter'), 'right' => __('Right', 'dp-email-newsletter')] as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected($alignment, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select>';
        echo '<p class="description">' . esc_html__('Alignment of the logo within email headers.', 'dp-email-newsletter') . '</p>';
    }

    public function render_default_header_bg_color_field(): void
    {
        $this->render_color_field_with_picker('default_header_background_color', __('Default background color for newsletter headers.', 'dp-email-newsletter'));
    }

    public function render_default_header_text_color_field(): void
    {
        $this->render_color_field_with_picker('default_header_text_color', __('Default text color for newsletter headers.', 'dp-email-newsletter'));
    }

    public function render_default_footer_bg_color_field(): void
    {
        $this->render_color_field_with_picker('default_footer_background_color', __('Default background color for newsletter footers.', 'dp-email-newsletter'));
    }

    public function render_default_footer_text_color_field(): void
    {
        $this->render_color_field_with_picker('default_footer_text_color', __('Default text color for newsletter footers.', 'dp-email-newsletter'));
    }

    // Design Defaults Size & Padding Fields
    public function render_default_text_size_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $size = $settings['default_text_size'] ?? 14;

        echo '<input type="number" id="default_text_size" name="dpemail_wp_settings[default_text_size]" value="' . esc_attr($size) . '" min="8" max="32" step="1" /> px';
        echo '<p class="description">' . __('Default text size for newsletter content (8-32px).', 'dp-email-newsletter') . '</p>';
    }

    public function render_default_button_text_size_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $size = $settings['default_button_text_size'] ?? 14;

        echo '<input type="number" id="default_button_text_size" name="dpemail_wp_settings[default_button_text_size]" value="' . esc_attr($size) . '" min="8" max="24" step="1" /> px';
        echo '<p class="description">' . __('Default text size for newsletter buttons (8-24px).', 'dp-email-newsletter') . '</p>';
    }

    public function render_default_button_padding_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $padding = $settings['default_button_padding'] ?? 12;

        echo '<input type="number" id="default_button_padding" name="dpemail_wp_settings[default_button_padding]" value="' . esc_attr($padding) . '" min="4" max="32" step="1" /> px';
        echo '<p class="description">' . __('Default padding for newsletter buttons (4-32px).', 'dp-email-newsletter') . '</p>';
    }

    public function render_default_header_text_size_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $size = $settings['default_header_text_size'] ?? 24;

        echo '<input type="number" id="default_header_text_size" name="dpemail_wp_settings[default_header_text_size]" value="' . esc_attr($size) . '" min="16" max="48" step="1" /> px';
        echo '<p class="description">' . __('Default text size for newsletter headers (16-48px).', 'dp-email-newsletter') . '</p>';
    }

    public function render_default_footer_text_size_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $size = $settings['default_footer_text_size'] ?? 12;

        echo '<input type="number" id="default_footer_text_size" name="dpemail_wp_settings[default_footer_text_size]" value="' . esc_attr($size) . '" min="8" max="18" step="1" /> px';
        echo '<p class="description">' . __('Default text size for newsletter footers (8-18px).', 'dp-email-newsletter') . '</p>';
    }

    public function render_default_footer_legal_text_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $default = \DpemailWP\Newsletter\Blocks::DEFAULT_FOOTER_LEGAL_TEXT;
        $text = $settings['default_footer_legal_text'] ?? $default;

        echo '<textarea id="default_footer_legal_text" name="dpemail_wp_settings[default_footer_legal_text]" rows="3" class="large-text code">' . esc_textarea($text) . '</textarea>';
        echo '<p class="description">';
        echo esc_html__('Default compliance line shown in the newsletter footer. Use ', 'dp-email-newsletter');
        echo '<code>{{UNSUBSCRIBE}}</code>';
        echo esc_html__(' where you want the unsubscribe link to appear. Per-newsletter overrides can be set in the Newsletter Footer block. If the token is missing, the unsubscribe link is automatically appended at the end to stay compliant.', 'dp-email-newsletter');
        echo '</p>';
    }

    public function render_default_body_background_color_field(): void
    {
        $this->render_color_field_with_picker('default_body_background_color', __('Background color for the email body. This appears around the newsletter container.', 'dp-email-newsletter'));
    }

    public function render_default_container_shadow_field(): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $shadow = $settings['default_container_shadow'] ?? '0 4px 8px rgba(0, 0, 0, 0.1)';

        echo '<input type="text" id="default_container_shadow" name="dpemail_wp_settings[default_container_shadow]" value="' . esc_attr($shadow) . '" class="regular-text" />';
        echo '<p class="description">' . __('CSS box-shadow for the newsletter container. Example: "0 4px 8px rgba(0, 0, 0, 0.1)" or "none" for no shadow.', 'dp-email-newsletter') . '</p>';
    }

    /**
     * Initialize WordPress color picker in admin footer
     * Only runs on settings page
     */
    public function init_color_picker_in_footer(): void
    {
        // Only initialize if we're on the settings page
        if (!$this->should_init_color_picker) {
            return;
        }

        // Double-check we're on the settings page
        $screen = get_current_screen();
        $current_page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $is_settings_page = (
            ($screen && (str_contains($screen->id, 'dpemail-wp-settings') || str_contains($screen->id, 'dp-email-newsletter_page_dpemail-wp-settings'))) ||
            $current_page === 'dpemail-wp-settings'
        );

        if (!$is_settings_page) {
            return;
        }
        ?>
        <script type="text/javascript">
        jQuery(document).ready(function($) {
            // Wait a bit to ensure WordPress core scripts are fully loaded
            setTimeout(function() {
                // Initialize WordPress Iris color picker on all .wp-color-picker fields
                if (typeof $.fn.wpColorPicker !== 'undefined') {
                    $('input.wp-color-picker').each(function(index) {
                        var $field = $(this);

                        // Skip if already wrapped in wp-picker-container (already initialized by WordPress or us)
                        if ($field.closest('.wp-picker-container').length > 0) {
                            return;
                        }

                        // Get the default color from value attribute
                        var defaultValue = $field.data('default-color') || $field.val() || false;

                        // Initialize with WordPress default options
                        $field.wpColorPicker({
                            defaultColor: defaultValue,
                            hide: true,
                            palettes: true,
                            // Ensure the change event properly toggles wp-picker-active
                            change: function(event, ui) {
                                // WordPress should handle this, but ensure the holder is shown
                                var $container = $(this).closest('.wp-picker-container');
                                var $holder = $container.find('.wp-picker-holder');
                                if ($holder.length && !$holder.hasClass('wp-picker-active')) {
                                    $holder.addClass('wp-picker-active');
                                }
                            }
                        });

                        // Manually bind click handler to ensure wp-picker-active class is toggled
                        setTimeout(function() {
                            var $container = $field.closest('.wp-picker-container');
                            var $colorButton = $container.find('.wp-color-result');
                            var $holder = $container.find('.wp-picker-holder');

                            if ($colorButton.length && $holder.length) {
                                // Remove any existing click handlers and add our own that ensures the class is toggled
                                $colorButton.off('click.colorpicker');
                                $colorButton.on('click.colorpicker', function(e) {
                                    e.preventDefault();
                                    e.stopPropagation();

                                    // Toggle the wp-picker-active class
                                    if ($holder.hasClass('wp-picker-active')) {
                                        $holder.removeClass('wp-picker-active');
                                    } else {
                                        // Close any other open pickers first
                                        $('.wp-picker-holder.wp-picker-active').removeClass('wp-picker-active');
                                        // Show this one
                                        $holder.addClass('wp-picker-active');
                                    }
                                });

                                // Close picker when clicking outside
                                $(document).on('click.colorpicker', function(e) {
                                    if (!$(e.target).closest('.wp-picker-container').length) {
                                        $('.wp-picker-holder.wp-picker-active').removeClass('wp-picker-active');
                                    }
                                });
                            }
                        }, 50);
                    });
                }
            }, 100);
        });

        // Media uploader for logo field
        jQuery(document).ready(function($) {
            var mediaFrame;

            $(document).on('click', '.dpemail-logo-upload-btn', function(e) {
                e.preventDefault();
                var $wrap = $(this).closest('.dpemail-logo-field-wrap');

                if (mediaFrame) {
                    mediaFrame.open();
                    return;
                }

                mediaFrame = wp.media({
                    title: 'Select Logo Image',
                    button: { text: 'Use This Image' },
                    multiple: false,
                    library: { type: 'image' }
                });

                mediaFrame.on('select', function() {
                    var attachment = mediaFrame.state().get('selection').first().toJSON();
                    $wrap.find('.dpemail-logo-url-input').val(attachment.url);
                    $wrap.find('.dpemail-logo-preview').html('<img src="' + attachment.url + '" alt="" style="max-height:60px;max-width:300px;display:block;border:1px solid #dcdcde;border-radius:4px;padding:4px;background:#fff;">');
                    $wrap.find('.dpemail-logo-upload-btn').text('Change Logo');
                    if (!$wrap.find('.dpemail-logo-remove-btn').length) {
                        $wrap.find('.dpemail-logo-upload-btn').after(' <button type="button" class="button dpemail-logo-remove-btn">Remove Logo</button>');
                    }
                });

                mediaFrame.open();
            });

            $(document).on('click', '.dpemail-logo-remove-btn', function(e) {
                e.preventDefault();
                var $wrap = $(this).closest('.dpemail-logo-field-wrap');
                $wrap.find('.dpemail-logo-url-input').val('');
                $wrap.find('.dpemail-logo-preview').html('');
                $wrap.find('.dpemail-logo-upload-btn').text('Select Logo');
                $(this).remove();
            });
        });
        </script>
        <?php
    }

    /**
     * Render a color field with WordPress color picker
     */
    private function render_color_field_with_picker(string $field_name, string $description = ''): void
    {
        $token = array_search($field_name, \DpemailWP\Utils\ThemeTokens::SETTING_KEY, true);
        $tokens = \DpemailWP\Utils\ThemeTokens::global();
        $inherits = \is_string($token) && $tokens->inherits($token);

        // The input carries the administrator's STORED value, never the resolved one.
        // Posting the resolved value back would overwrite their override with the
        // theme's colour on the next save, so unticking would no longer restore it.
        $settings = get_option('dpemail_wp_settings', []);
        $stored = \is_array($settings) && isset($settings[$field_name]) && \is_string($settings[$field_name])
            ? $settings[$field_name]
            : (\is_string($token) ? \DpemailWP\Utils\ThemeTokens::CANONICAL[$token] : '');

        echo '<div class="dpemail-color-field-container">';

        // readonly, NOT disabled: the trailing merge in sanitize_settings() means
        // disabled wouldn't lose data either, but readonly keeps the submitted form a
        // complete representation of the state (the value round-trips through hex
        // validation on every save) rather than depending on a merge at the far end of
        // a long method.
        echo '<input type="text" id="' . esc_attr($field_name) . '"'
            . ' name="dpemail_wp_settings[' . esc_attr($field_name) . ']"'
            . ' value="' . esc_attr($stored) . '"'
            . ' class="wp-color-picker" data-default-color="' . esc_attr($stored) . '"'
            . ($inherits ? ' readonly="readonly"' : '')
            . ' />';

        if (\is_string($token)) {
            $resolved = $tokens->get($token);

            echo '<label class="dpemail-inherit-toggle">';
            echo '<input type="checkbox" name="dpemail_wp_settings[theme_inherit][' . esc_attr($token) . ']"'
                . ' value="1"' . checked($inherits, true, false) . ' /> ';
            echo esc_html__('Use theme colour', 'dp-email-newsletter');
            echo '</label>';

            if ($inherits) {
                echo '<span class="dpemail-resolved-swatch" style="display:inline-block;width:1.2em;height:1.2em;'
                    . 'vertical-align:middle;border:1px solid #ccd0d4;background-color:' . esc_attr($resolved) . ';"></span> ';
                echo '<code>' . esc_html($resolved) . '</code>';
                echo '<p class="description">'
                    . esc_html__('Resolved from the active theme.', 'dp-email-newsletter')
                    . '</p>';
            }
        }

        if (!empty($description)) {
            echo '<p class="description color-picker-description">' . esc_html($description) . '</p>';
        }

        echo '</div>';
    }


    // Helper methods
    private function render_quick_stats(): void
    {
        global $wpdb;
        $events_table = \DpemailWP\Database\TableResolver::get('events');

        if ($wpdb->get_var("SHOW TABLES LIKE '$events_table'") !== $events_table) {
            echo '<p>' . __('No data available yet.', 'dp-email-newsletter') . '</p>';
            return;
        }

        $today = $wpdb->get_var("SELECT COUNT(*) FROM $events_table WHERE DATE(created_at) = CURDATE() AND event_type = 'sent'");
        $week = $wpdb->get_var("SELECT COUNT(*) FROM $events_table WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) AND event_type = 'sent'");
        $total = $wpdb->get_var("SELECT COUNT(*) FROM $events_table WHERE event_type = 'sent'");

        echo '<div class="dpemail-grid dpemail-grid-3">';
        echo '<div class="dpemail-stat-card">';
        echo '<div class="dpemail-stat-value">' . $today . '</div>';
        echo '<div class="dpemail-stat-label">Today</div>';
        echo '</div>';
        echo '<div class="dpemail-stat-card">';
        echo '<div class="dpemail-stat-value">' . $week . '</div>';
        echo '<div class="dpemail-stat-label">This Week</div>';
        echo '</div>';
        echo '<div class="dpemail-stat-card">';
        echo '<div class="dpemail-stat-value">' . $total . '</div>';
        echo '<div class="dpemail-stat-label">Total Sent</div>';
        echo '</div>';
        echo '</div>';
    }

    private function render_recent_activity(): void
    {
        global $wpdb;
        $events_table = \DpemailWP\Database\TableResolver::get('events');

        $recent_events = $wpdb->get_results("
            SELECT event_type, recipient, subject, created_at
            FROM $events_table
            WHERE event_type != 'system_error'
            ORDER BY created_at DESC
            LIMIT 5
        ");

        if (empty($recent_events)) {
            echo '<p class="dpemail-text-muted">' . __('No recent activity.', 'dp-email-newsletter') . '</p>';
            return;
        }

        echo '<ul class="dpemail-m-0" style="list-style: none; padding: 0;">';
        foreach ($recent_events as $event) {
            $time_diff = human_time_diff(strtotime($event->created_at));
            echo '<li class="dpemail-p-sm" style="border-bottom: 1px solid var(--dpemail-border-lighter); margin-bottom: var(--dpemail-spacing-sm); padding-bottom: var(--dpemail-spacing-sm);">';
            echo '<div class="dpemail-flex dpemail-justify-between dpemail-align-start">';
            echo '<div>';
            echo '<span class="dpemail-status-badge dpemail-status-success">' . ucfirst($event->event_type) . '</span>';
            echo '<div class="dpemail-mt-xs">' . esc_html($event->subject) . '</div>';
            echo '</div>';
            echo '<span class="dpemail-text-muted dpemail-font-size-sm">' . $time_diff . ' ago</span>';
            echo '</div>';
            echo '</li>';
        }
        echo '</ul>';
    }

    private function render_system_health(): void
    {
        $schema = new Schema();
        $health = $schema->get_health_status();
        $badge_class = $health['status'] === 'healthy' ? 'dpemail-status-success' : ($health['status'] === 'warning' ? 'dpemail-status-pending' : 'dpemail-status-inactive');

        echo '<div class="dpemail-flex dpemail-align-center dpemail-gap-sm dpemail-mb-md">';
        echo '<strong>' . __('Status:', 'dp-email-newsletter') . '</strong>';
        echo '<span class="dpemail-status-badge ' . $badge_class . '">' . ucfirst((string) $health['status']) . '</span>';
        echo '</div>';

        if (!empty($health['issues'])) {
            echo '<div class="dpemail-notice dpemail-notice-error dpemail-mb-md">';
            echo '<strong>' . __('Issues:', 'dp-email-newsletter') . '</strong>';
            echo '<ul class="dpemail-mt-sm dpemail-mb-0">';
            foreach ($health['issues'] as $issue) {
                echo '<li>' . esc_html($issue) . '</li>';
            }
            echo '</ul>';
            echo '</div>';
        }

        if (!empty($health['recommendations'])) {
            echo '<div class="dpemail-notice dpemail-notice-warning">';
            echo '<strong>' . __('Recommendations:', 'dp-email-newsletter') . '</strong>';
            echo '<ul class="dpemail-mt-sm dpemail-mb-0">';
            foreach ($health['recommendations'] as $rec) {
                echo '<li>' . esc_html($rec) . '</li>';
            }
            echo '</ul>';
            echo '</div>';
        }
    }

    private function render_system_info(): void
    {
        echo '<div class="dpemail-table-container">';
        echo '<table class="widefat">';
        echo '<tr><td><strong>Plugin Version:</strong></td><td>' . DPEMAIL_WP_VERSION . '</td></tr>';
        echo '<tr><td><strong>WordPress Version:</strong></td><td>' . get_bloginfo('version') . '</td></tr>';
        echo '<tr><td><strong>PHP Version:</strong></td><td>' . PHP_VERSION . '</td></tr>';
        echo '<tr><td><strong>Database Version:</strong></td><td>' . get_option('dpemail_wp_version', get_option('emailit_wp_version', 'Not set')) . '</td></tr>';

        // Check for Maileroo API key in the dedicated secret option
        $api_key = get_option('dpemail_secret_maileroo_api_key', '');

        // Fallback to legacy emailit_wp_api_key if Maileroo key not found
        if (empty($api_key)) {
            $api_key = get_option('emailit_wp_api_key', '');
        }

        $api_status = empty($api_key) ? 'Not configured' : 'Configured';
        $api_badge_class = empty($api_key) ? 'dpemail-status-inactive' : 'dpemail-status-success';
        echo '<tr><td><strong>API Key Status:</strong></td><td><span class="dpemail-status-badge ' . $api_badge_class . '">' . $api_status . '</span></td></tr>';

        $schema = new Schema();
        $tables_exist = $schema->tables_exist();
        $tables_status = $tables_exist ? 'OK' : 'Missing';
        $tables_badge_class = $tables_exist ? 'dpemail-status-success' : 'dpemail-status-inactive';
        echo '<tr><td><strong>Database Tables:</strong></td><td><span class="dpemail-status-badge ' . $tables_badge_class . '">' . $tables_status . '</span></td></tr>';
        echo '</table>';
        echo '</div>';
    }

    // Sanitization callbacks
    public function sanitize_api_key($value)
    {
        if (empty($value)) {
            return '';
        }

        // If not encrypted, encrypt it
        if (!Encryption::is_encrypted($value)) {
            return Encryption::encrypt(sanitize_text_field($value));
        }

        return $value;
    }

    public function sanitize_settings($value): array
    {
        $sanitized = [];

        // Email defaults
        if (isset($value['default_from_name'])) {
            $sanitized['default_from_name'] = sanitize_text_field($value['default_from_name']);
        }

        if (isset($value['default_from_email'])) {
            $from_email = sanitize_email($value['default_from_email']);
            if (is_email($from_email)) {
                $sanitized['default_from_email'] = $from_email;
            }
        }

        if (isset($value['default_reply_to'])) {
            $reply_to = sanitize_email($value['default_reply_to']);
            if (is_email($reply_to)) {
                $sanitized['default_reply_to'] = $reply_to;
            }
        }

        // force_from lives on the Email Defaults tab. Only rewrite it when that tab was
        // the one submitted; otherwise an unrelated tab's save (which never carries this
        // checkbox) would read its absence as "unticked" and reset it. The trailing
        // array_merge preserves the stored value when we skip it here.
        if (!empty($value['email_defaults_submitted'])) {
            $sanitized['force_from'] = !empty($value['force_from']) ? 1 : 0;
        }

        // General Settings - Store Address fields
        $address_fields = ['store_address_line', 'store_city', 'store_state', 'store_postcode'];
        foreach ($address_fields as $field) {
            if (isset($value[$field])) {
                $sanitized[$field] = sanitize_text_field($value[$field]);
            }
        }

        // Header / Logo settings
        if (isset($value['default_header_type']) && \in_array($value['default_header_type'], ['logo', 'text', 'logo_text'], true)) {
            $sanitized['default_header_type'] = $value['default_header_type'];
        }

        if (isset($value['default_logo_url'])) {
            $sanitized['default_logo_url'] = esc_url_raw(trim($value['default_logo_url']));
        }

        if (isset($value['default_logo_max_height'])) {
            $h = \intval($value['default_logo_max_height']);
            if ($h >= 20 && $h <= 200) {
                $sanitized['default_logo_max_height'] = $h;
            }
        }

        if (isset($value['default_logo_alignment']) && \in_array($value['default_logo_alignment'], ['left', 'center', 'right'], true)) {
            $sanitized['default_logo_alignment'] = $value['default_logo_alignment'];
        }

        // Design Defaults - Color fields
        $color_fields = [
            'default_text_color',
            'default_background_color',
            'default_button_background_color',
            'default_button_text_color',
            'default_header_background_color',
            'default_header_text_color',
            'default_footer_background_color',
            'default_footer_text_color',
            'default_body_background_color',
        ];

        foreach ($color_fields as $field) {
            if (isset($value[$field])) {
                $color = sanitize_text_field($value[$field]);
                // Validate hex color format
                if (preg_match('/^#[a-f0-9]{6}$/i', $color)) {
                    $sanitized[$field] = $color;
                }
            }
        }

        // Design Defaults - Size and padding fields
        $size_fields = [
            'default_text_size' => ['min' => 8, 'max' => 32, 'default' => 14],
            'default_button_text_size' => ['min' => 8, 'max' => 24, 'default' => 14],
            'default_button_padding' => ['min' => 4, 'max' => 32, 'default' => 12],
            'default_header_text_size' => ['min' => 16, 'max' => 48, 'default' => 24],
            'default_footer_text_size' => ['min' => 8, 'max' => 18, 'default' => 12],
        ];

        foreach ($size_fields as $field => $constraints) {
            if (isset($value[$field])) {
                $size = \intval($value[$field]);
                // Validate within min/max range
                if ($size >= $constraints['min'] && $size <= $constraints['max']) {
                    $sanitized[$field] = $size;
                }
            }
        }

        // Default footer legal text
        if (isset($value['default_footer_legal_text'])) {
            $legal = wp_kses(
                (string) wp_unslash($value['default_footer_legal_text']),
                ['a' => ['href' => true, 'style' => true], 'br' => [], 'strong' => [], 'em' => [], 'b' => [], 'i' => []],
            );
            $sanitized['default_footer_legal_text'] = trim($legal);
        }

        // Container shadow field
        if (isset($value['default_container_shadow'])) {
            $shadow = sanitize_text_field($value['default_container_shadow']);
            // Allow CSS shadow values or 'none'
            if ($shadow === 'none' || preg_match('/^[0-9px\s,rgba().\-]+$/i', $shadow)) {
                $sanitized['default_container_shadow'] = $shadow;
            }
        }

        // Existing settings
        // enable_tracking lives on the Email Defaults tab. Only rewrite it when that tab
        // was submitted, so saving another tab cannot silently switch tracking off.
        if (!empty($value['email_defaults_submitted'])) {
            $sanitized['enable_tracking'] = isset($value['enable_tracking']) ? 1 : 0;
        }
        $sanitized['enable_attachments'] = isset($value['enable_attachments']) ? 1 : 0;
        $sanitized['fallback_enabled'] = isset($value['fallback_enabled']) ? 1 : 0;
        $sanitized['webhook_test_mode'] = isset($value['webhook_test_mode']) ? 1 : 0;
        $sanitized['skip_domain_match'] = isset($value['skip_domain_match']) ? 1 : 0;
        $sanitized['verbose_webhook_logs'] = isset($value['verbose_webhook_logs']) ? 1 : 0;
        $sanitized['maileroo_domain_id'] = isset($value['maileroo_domain_id']) && (int) $value['maileroo_domain_id'] > 0
            ? (int) $value['maileroo_domain_id']
            : 0;
        // Both routing checkboxes live on the Email Defaults tab. Only rewrite them when
        // that tab was submitted, so saving another tab cannot silently switch routing
        // off — this is what keeps the default-on state durable after upgrade.
        if (!empty($value['email_defaults_submitted'])) {
            $sanitized['route_system_emails'] = isset($value['route_system_emails']) ? 1 : 0;
            $sanitized['route_woocommerce_emails'] = isset($value['route_woocommerce_emails']) ? 1 : 0;
        }

        if (isset($value['max_attachment_size_mb'])) {
            $sanitized['max_attachment_size'] = max(1, min(25, \floatval($value['max_attachment_size_mb']))) * 1048576;
        }

        if (isset($value['fallback_threshold'])) {
            $sanitized['fallback_threshold'] = max(1, min(10, \intval($value['fallback_threshold'])));
        }

        // Email Service Provider Selection
        if (isset($value['email_provider'])) {
            $provider = sanitize_text_field($value['email_provider']);
            $allowed_providers = EmailServiceFactory::get_available_providers();

            if (\in_array($provider, $allowed_providers, true)) {
                $sanitized['email_provider'] = $provider;

                // Reset factory instance to use new provider
                EmailServiceFactory::reset_instance();

                $this->logger->info('Email provider changed', [
                    'new_provider' => $provider,
                    'available_providers' => $allowed_providers,
                ]);
            } else {
                add_settings_error(
                    'dpemail_wp_settings',
                    'invalid_provider',
                    \sprintf(__('Invalid email provider: %s', 'dp-email-newsletter'), $provider),
                    'error',
                );
            }
        }

        // API Key Fields (encrypt sensitive data and route to dedicated options).
        // These are submitted via the dpemail_wp_settings form but stored in
        // dedicated non-autoloaded `dpemail_secret_*` options so the settings
        // blob remains safe to export for support. They are intentionally NOT
        // written back into $sanitized so they never land in the settings blob.
        $secret_field_map = [
            'maileroo_api_key' => 'dpemail_secret_maileroo_api_key',
            'maileroo_webhook_secret' => 'dpemail_secret_maileroo_webhook_secret',
            'emailit_api_key' => 'dpemail_secret_emailit_api_key',
        ];

        foreach ($secret_field_map as $field => $option_name) {
            if (!isset($value[$field])) {
                continue;
            }

            $key_value = sanitize_text_field($value[$field]);

            if ($key_value === '') {
                // Explicit clear
                update_option($option_name, '', false);
                continue;
            }

            // If the form round-tripped an already-encrypted blob (shouldn't
            // happen now that render reads plaintext, but defensive), unwrap
            // it first so we store a clean encrypted value.
            if (Encryption::is_encrypted($key_value)) {
                $key_value = Encryption::decrypt($key_value);
            }

            $encrypted = Encryption::encrypt($key_value);
            update_option($option_name, $encrypted, false);
            $this->logger->info('Secret stored in dedicated option', [
                'field' => $field,
                'option' => $option_name,
            ]);
        }


        // Validate provider-specific settings
        if (isset($sanitized['email_provider'])) {
            $validation_result = EmailServiceFactory::validate_provider_selection($sanitized['email_provider']);

            if (!$validation_result['valid']) {
                add_settings_error(
                    'dpemail_wp_settings',
                    'provider_validation_error',
                    $validation_result['message'],
                    'error',
                );
            } else {
                add_settings_error(
                    'dpemail_wp_settings',
                    'provider_validation_success',
                    $validation_result['message'],
                    'success',
                );
            }
        }

        $existing = get_option('dpemail_wp_settings', []);
        if (!\is_array($existing)) {
            $existing = [];
        }

        // Strip any legacy secret keys from the existing blob so a re-save
        // evicts them even if the 2.1.0 migration hasn't run yet.
        unset(
            $existing['maileroo_api_key'],
            $existing['maileroo_webhook_secret'],
            $existing['emailit_api_key'],
            $existing['queue_api_key'],
        );

        // Only rewrite the inheritance flags when the design form was actually
        // submitted. Every tab posts to this same option but renders only its own
        // fields, so an absent theme_inherit key means "not on this form", not
        // "everything unticked". The marker is never persisted.
        if (!empty($value['theme_inherit_submitted'])) {
            $submitted = \is_array($value['theme_inherit'] ?? null) ? $value['theme_inherit'] : [];
            $flags = [];
            foreach (\DpemailWP\Utils\ThemeTokens::SETTING_KEY as $token => $unused_key) {
                // Unchecked checkboxes are absent from the POST entirely.
                $flags[$token] = !empty($submitted[$token]);
            }

            // `link` has no settings field, so the form renders no checkbox for it and
            // it can never appear in the POST. It follows button_background, which it
            // already aliases via OVERRIDE_ALIAS when it is not inheriting — so an
            // admin who has taken control of the button colour has taken control of
            // links too. Looping TOKENS here instead would set it false on every save
            // with no way to turn it back on.
            $flags['link'] = $flags['button_background'];

            $sanitized['theme_inherit'] = $flags;
        }

        return array_merge($existing, $sanitized);
    }

    /**
     * Handle AJAX request to test API connection
     */
    public function handle_test_api(): void
    {
        if (false === check_ajax_referer('dpemail_test_api', 'nonce', false)) {
            wp_die('Security check failed');
        }

        // Check user permissions
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }

        // First test basic connectivity to Emailit
        $connectivity_test = $this->test_basic_connectivity();
        if (!$connectivity_test['success']) {
            wp_send_json_error($connectivity_test['message']);
            return;
        }

        $result = $this->api_client->test_connection();

        if ($result['success']) {
            wp_send_json_success([
                'message' => $result['message'],
                'account_info' => $result['account_info'] ?? null,
            ]);
        } else {
            wp_send_json_error($result['message']);
        }
    }

    /**
     * Test basic connectivity to Emailit domain
     */
    private function test_basic_connectivity(): array
    {
        $test_url = 'https://emailit.com';

        $response = wp_remote_get($test_url, [
            'timeout' => 5,
            'user-agent' => 'EmailitWP/' . DPEMAIL_WP_VERSION,
        ]);

        if (is_wp_error($response)) {
            return [
                'success' => false,
                'message' => 'Cannot reach Emailit servers. Please check your internet connection. Error: ' . $response->get_error_message(),
            ];
        }

        $status_code = wp_remote_retrieve_response_code($response);
        if ($status_code >= 400) {
            return [
                'success' => false,
                'message' => 'Emailit servers returned error ' . $status_code . '. Please try again later.',
            ];
        }

        return ['success' => true];
    }

    /**
     * Handle AJAX request to send test email
     */
    public function handle_test_email(): void
    {
        if (false === check_ajax_referer('dpemail_test_email', 'nonce', false)) {
            wp_die('Security check failed');
        }

        // Check user permissions
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }

        // Resolve recipient. Priority order:
        //   1. Address passed explicitly in the AJAX request (one-off override from the button)
        //   2. Configured "Test email recipient" in Advanced → Health Check settings
        //   3. WordPress admin_email (last-resort fallback)
        $to_email = '';
        if (!empty($_POST['recipient'])) {
            $candidate = sanitize_email(wp_unslash($_POST['recipient']));
            if ($candidate && is_email($candidate)) {
                $to_email = $candidate;
            }
        }
        if ($to_email === '') {
            $health_settings = get_option('dpemail_health_check_settings', []);
            $configured = \is_array($health_settings) ? ($health_settings['test_email'] ?? '') : '';
            if (\is_string($configured) && $configured !== '' && is_email($configured)) {
                $to_email = $configured;
            }
        }
        if ($to_email === '') {
            $admin_email = get_option('admin_email');
            if (\is_string($admin_email) && is_email($admin_email)) {
                $to_email = $admin_email;
            }
        }

        if ($to_email === '') {
            wp_send_json_error(__('No valid test email recipient configured. Set one under Advanced → Health Check, or ensure the WordPress admin email is valid.', 'dp-email-newsletter'));
            return;
        }

        $site_name = get_bloginfo('name');

        if (empty($site_name)) {
            $site_name = 'WordPress Site'; // Fallback if site name is not set
            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('DpemailWP: Using fallback site name');
            }
        }

        // From address should be the configured default sender, not the recipient.
        $settings = get_option('dpemail_wp_settings', []);
        $from_email = \is_array($settings) && !empty($settings['default_from_email'])
            ? (string) $settings['default_from_email']
            : (string) get_option('admin_email');
        $from_name = \is_array($settings) && !empty($settings['default_from_name'])
            ? (string) $settings['default_from_name']
            : $site_name;

        $test_email_data = [
            'to' => $to_email,
            'subject' => 'Test Email - ' . $site_name,
            'message' => $this->get_test_email_content(),
            'from_email' => $from_email,
            'from_name' => $from_name,
        ];

        $result = $this->api_client->send_email($test_email_data);

        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
        } else {
            wp_send_json_success([
                'message' => \sprintf(
                    __('Test email sent successfully to %s', 'dp-email-newsletter'),
                    $to_email,
                ),
                'email_id' => $result['email_id'] ?? 'unknown',
            ]);
        }
    }

    /**
     * Get test email content
     */
    private function get_test_email_content(): string
    {
        $site_name = get_bloginfo('name');
        $site_url = home_url();
        $current_time = current_time('mysql');

        return \sprintf(
            '
<!DOCTYPE html>
<html>
<head>
    <title>Test Email</title>
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333;">
    <div style="max-width: 600px; margin: 0 auto; padding: 20px;">
        <h1 style="color: #0073aa;">Test Email</h1>

        <p>Hello!</p>

        <p>This is a test email sent from your WordPress site <strong>%s</strong> using your configured email service.</p>

        <div style="background: #f9f9f9; padding: 15px; border-left: 4px solid #0073aa; margin: 20px 0;">
            <h3 style="margin-top: 0;">Test Details:</h3>
            <ul style="margin-bottom: 0;">
                <li><strong>Site:</strong> <a href="%s">%s</a></li>
                <li><strong>Sent at:</strong> %s</li>
                <li><strong>Plugin:</strong> Dpemail for WordPress</li>
            </ul>
        </div>

        <p>If you received this email, your email service integration is working correctly!</p>

        <hr style="border: none; border-top: 1px solid #ddd; margin: 30px 0;">

        <p style="font-size: 12px; color: #666;">
            This email was sent automatically to test your email service configuration.
            You can safely delete this email.
        </p>
    </div>
</body>
</html>',
            esc_html($site_name),
            esc_url($site_url),
            esc_html($site_name),
            esc_html($current_time),
        );
    }

    /**
     * Handle AJAX request to test Maileroo connection
     */
    public function handle_test_maileroo_connection(): void
    {
        if (false === check_ajax_referer('dpemail_test_maileroo_api', 'nonce', false)) {
            wp_send_json_error('Security check failed');
        }

        // Check user permissions
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions');
        }

        // Get API key from form data
        $api_key = isset($_POST['api_key']) ? sanitize_text_field(wp_unslash($_POST['api_key'])) : '';

        if (empty($api_key)) {
            wp_send_json_error('API key is required');
        }

        // Swap the dedicated secret option with the submitted key for the
        // duration of the test, then restore the original.
        $original_encrypted = get_option('dpemail_secret_maileroo_api_key', '');

        try {
            update_option('dpemail_secret_maileroo_api_key', Encryption::encrypt($api_key), false);

            // Reset factory to use new key
            EmailServiceFactory::reset_instance();
            $maileroo_client = EmailServiceFactory::create('maileroo');

            // Test connection
            $result = $maileroo_client->test_connection();

            // Restore original key
            update_option('dpemail_secret_maileroo_api_key', $original_encrypted, false);
            EmailServiceFactory::reset_instance();

            if ($result['success']) {
                wp_send_json_success([
                    'message' => $result['message'],
                    'account_info' => $result['account_info'] ?? null,
                ]);
            } else {
                wp_send_json_error($result['message']);
            }

        } catch (Exception $e) {
            // Restore original key on error
            update_option('dpemail_secret_maileroo_api_key', $original_encrypted, false);
            EmailServiceFactory::reset_instance();

            wp_send_json_error('Connection test failed: ' . $e->getMessage());
        }
    }

    /**
     * Handle AJAX request to test Emailit connection
     */
    public function handle_test_dpemail_connection(): void
    {
        if (false === check_ajax_referer('dpemail_test_dpemail_api', 'nonce', false)) {
            wp_send_json_error('Security check failed');
        }

        // Check user permissions
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions');
        }

        // Get API key from form data
        $api_key = isset($_POST['api_key']) ? sanitize_text_field(wp_unslash($_POST['api_key'])) : '';

        if (empty($api_key)) {
            wp_send_json_error('API key is required');
        }

        // Swap the dedicated secret option with the submitted key for the
        // duration of the test, then restore the original.
        $original_encrypted = get_option('dpemail_secret_emailit_api_key', '');

        try {
            update_option('dpemail_secret_emailit_api_key', Encryption::encrypt($api_key), false);

            // Reset factory to use new key
            EmailServiceFactory::reset_instance();
            $emailit_client = EmailServiceFactory::create('emailit');

            // Test connection
            $result = $emailit_client->test_connection();

            // Restore original key
            update_option('dpemail_secret_emailit_api_key', $original_encrypted, false);
            EmailServiceFactory::reset_instance();

            if ($result['success']) {
                wp_send_json_success([
                    'message' => $result['message'],
                    'account_info' => $result['account_info'] ?? null,
                ]);
            } else {
                wp_send_json_error($result['message']);
            }

        } catch (Exception $e) {
            // Restore original key on error
            update_option('dpemail_secret_emailit_api_key', $original_encrypted, false);
            EmailServiceFactory::reset_instance();

            wp_send_json_error('Connection test failed: ' . $e->getMessage());
        }
    }

    /**
     * Handle AJAX request to generate webhook secret
     */
    public function handle_generate_webhook_secret(): void
    {
        if (false === check_ajax_referer('dpemail_generate_webhook_secret', 'nonce', false)) {
            wp_send_json_error('Security check failed');
        }

        // Check user permissions
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions');
        }

        try {
            // Generate a secure random secret
            $secret = bin2hex(random_bytes(32)); // 64 character hex string

            wp_send_json_success([
                'secret' => $secret,
                'message' => 'Webhook secret generated successfully',
            ]);

        } catch (Exception $e) {
            wp_send_json_error('Failed to generate webhook secret: ' . $e->getMessage());
        }
    }

    /**
     * Handle AJAX request to check domains
     */
    public function handle_check_domains(): void
    {
        if (false === check_ajax_referer('dpemail_domains', 'nonce', false)) {
            wp_die('Security check failed');
        }

        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }

        $result = $this->api_client->get_sending_domains();

        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
            return;
        }

        $html = $this->render_domains_list($result['data'] ?? []);

        wp_send_json_success(['html' => $html]);
    }

    /**
     * Handle AJAX request to add domain
     */
    public function handle_add_domain(): void
    {
        if (false === check_ajax_referer('dpemail_domains', 'nonce', false)) {
            wp_die('Security check failed');
        }

        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }

        $domain = isset($_POST['domain']) ? sanitize_text_field(wp_unslash($_POST['domain'])) : '';

        if (empty($domain)) {
            wp_send_json_error('Domain name is required');
            return;
        }

        // Basic domain validation
        if (!filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            wp_send_json_error('Invalid domain name format');
            return;
        }

        $result = $this->api_client->create_sending_domain($domain);

        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
            return;
        }

        wp_send_json_success([
            'message' => \sprintf(__('Domain "%s" added successfully. Please configure DNS records.', 'dp-email-newsletter'), $domain),
            'domain' => $result,
        ]);
    }

    /**
     * Handle AJAX request to check domain DNS
     */
    public function handle_check_domain_dns(): void
    {
        if (false === check_ajax_referer('dpemail_domains', 'nonce', false)) {
            wp_die('Security check failed');
        }

        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }

        $domain_id = isset($_POST['domain_id']) ? sanitize_text_field(wp_unslash($_POST['domain_id'])) : '';

        if (empty($domain_id)) {
            wp_send_json_error('Domain ID is required');
            return;
        }

        $result = $this->api_client->check_domain_dns($domain_id);

        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
            return;
        }

        $html = $this->render_dns_status($result);

        wp_send_json_success(['html' => $html]);
    }

    /**
     * Handle AJAX request to delete domain
     */
    public function handle_delete_domain(): void
    {
        if (false === check_ajax_referer('dpemail_domains', 'nonce', false)) {
            wp_die('Security check failed');
        }

        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }

        $domain_id = isset($_POST['domain_id']) ? sanitize_text_field(wp_unslash($_POST['domain_id'])) : '';

        if (empty($domain_id)) {
            wp_send_json_error('Domain ID is required');
            return;
        }

        $result = $this->api_client->delete_sending_domain($domain_id);

        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
            return;
        }

        wp_send_json_success(['message' => 'Domain deleted successfully']);
    }

    /**
     * Render domains list HTML
     */
    private function render_domains_list($domains): string|false
    {
        if (empty($domains)) {
            return '<p>' . __('No sending domains found. Add your first domain above.', 'dp-email-newsletter') . '</p>';
        }

        ob_start();
        ?>
        <div class="dpemail-domains">
            <?php foreach ($domains as $domain): ?>
                <div class="domain-item" style="border: 1px solid #ddd; padding: 15px; margin-bottom: 10px; border-radius: 4px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
                        <h4 style="margin: 0; color: #333;">
                            <?php echo esc_html($domain['name']); ?>
                            <?php if ($domain['dns_checked_at']): ?>
                                <span style="color: green;">✓</span>
                            <?php else: ?>
                                <span style="color: red;">⚠</span>
                            <?php endif; ?>
                        </h4>
                        <div>
                            <button type="button" class="button button-small dpemail-check-dns" data-domain-id="<?php echo esc_attr($domain['id']); ?>">
                                <?php _e('Check DNS', 'dp-email-newsletter'); ?>
                            </button>
                            <button type="button" class="button button-small dpemail-delete-domain" data-domain-id="<?php echo esc_attr($domain['id']); ?>" data-domain-name="<?php echo esc_attr($domain['name']); ?>">
                                <?php _e('Delete', 'dp-email-newsletter'); ?>
                            </button>
                        </div>
                    </div>

                    <div class="dns-status">
                        <?php if ($domain['dns_checked_at']): ?>
                            <p style="color: green;"><?php printf(__('Last checked: %s', 'dp-email-newsletter'), date('Y-m-d H:i:s', strtotime((string) $domain['dns_checked_at']))); ?></p>
                        <?php else: ?>
                            <p style="color: orange;"><?php _e('DNS not verified yet. Click "Check DNS" to verify.', 'dp-email-newsletter'); ?></p>
                        <?php endif; ?>
                    </div>

                    <?php if (!$domain['dns_checked_at']): ?>
                        <div class="dns-instructions" style="background: #f0f8ff; padding: 10px; border-left: 4px solid #0073aa; margin-top: 10px;">
                            <h5><?php _e('DNS Setup Instructions for:', 'dp-email-newsletter'); ?> <?php echo esc_html($domain['name']); ?></h5>
                            <?php echo $this->render_dns_instructions($domain); ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render DNS status HTML
     */
    private function render_dns_status($dns_result): string|false
    {
        // Handle if response is wrapped in data object or direct
        $domain_data = $dns_result['data'] ?? $dns_result;

        ob_start();
        ?>
        <div class="dns-status-result">
            <h5><?php _e('DNS Records Status:', 'dp-email-newsletter'); ?></h5>

            <?php if (isset($domain_data['dns_checked_at'])): ?>
                <p style="color: green; margin-bottom: 15px;">
                    <strong><?php _e('Last checked:', 'dp-email-newsletter'); ?></strong>
                    <?php echo esc_html(date('Y-m-d H:i:s', strtotime((string) $domain_data['dns_checked_at']))); ?>
                </p>
            <?php endif; ?>

            <table style="width: 100%; border-collapse: collapse; border: 1px solid #ddd;">
                <thead>
                    <tr style="background: #f5f5f5;">
                        <th style="padding: 8px; text-align: left; border-bottom: 1px solid #ddd;"><?php _e('Record Type', 'dp-email-newsletter'); ?></th>
                        <th style="padding: 8px; text-align: left; border-bottom: 1px solid #ddd;"><?php _e('Status', 'dp-email-newsletter'); ?></th>
                        <th style="padding: 8px; text-align: left; border-bottom: 1px solid #ddd;"><?php _e('Details', 'dp-email-newsletter'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd;"><strong><?php _e('SPF Record', 'dp-email-newsletter'); ?></strong></td>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd;">
                            <?php echo $this->render_dns_record_status($domain_data['spf_status'] ?? 'unknown'); ?>
                        </td>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd; font-size: 12px;">
                            <?php echo $domain_data['spf_error'] ? esc_html($domain_data['spf_error']) : '—'; ?>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd;"><strong><?php _e('DKIM Record', 'dp-email-newsletter'); ?></strong></td>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd;">
                            <?php echo $this->render_dns_record_status($domain_data['dkim_status'] ?? 'unknown'); ?>
                        </td>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd; font-size: 12px;">
                            <?php echo $domain_data['dkim_error'] ? esc_html($domain_data['dkim_error']) : '—'; ?>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd;"><strong><?php _e('MX Record', 'dp-email-newsletter'); ?></strong></td>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd;">
                            <?php echo $this->render_dns_record_status($domain_data['mx_status'] ?? 'unknown'); ?>
                        </td>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd; font-size: 12px;">
                            <?php echo $domain_data['mx_error'] ? esc_html($domain_data['mx_error']) : '—'; ?>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd;"><strong><?php _e('DMARC Record', 'dp-email-newsletter'); ?></strong></td>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd;">
                            <?php echo $this->render_dns_record_status($domain_data['dmarc_status'] ?? 'unknown'); ?>
                        </td>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd; font-size: 12px;">
                            <?php echo $domain_data['dmarc_error'] ? esc_html($domain_data['dmarc_error']) : '—'; ?>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd;"><strong><?php _e('Return Path', 'dp-email-newsletter'); ?></strong></td>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd;">
                            <?php echo $this->render_dns_record_status($domain_data['return_path_status'] ?? 'unknown'); ?>
                        </td>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd; font-size: 12px;">
                            <?php echo $domain_data['return_path_error'] ? esc_html($domain_data['return_path_error']) : '—'; ?>
                        </td>
                    </tr>
                </tbody>
            </table>

            <?php if (isset($domain_data['name'])): ?>
                <p style="margin-top: 15px; font-size: 12px; color: #666;">
                    <strong><?php _e('Domain:', 'dp-email-newsletter'); ?></strong> <?php echo esc_html($domain_data['name']); ?>
                </p>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render DNS record status
     */
    private function render_dns_record_status($status): string
    {
        switch ($status) {
            case 'ok':
                return '<span style="color: green; font-weight: bold;">✓ ' . __('Verified', 'dp-email-newsletter') . '</span>';
            case 'error':
                return '<span style="color: red; font-weight: bold;">✗ ' . __('Error', 'dp-email-newsletter') . '</span>';
            case 'missing':
                return '<span style="color: orange; font-weight: bold;">⚠ ' . __('Missing', 'dp-email-newsletter') . '</span>';
            case null:
            case '':
                return '<span style="color: gray;">— ' . __('Not checked', 'dp-email-newsletter') . '</span>';
            default:
                return '<span style="color: orange; font-weight: bold;">⚠ ' . __('Unknown', 'dp-email-newsletter') . '</span> <small>(' . esc_html($status) . ')</small>';
        }
    }

    /**
     * Render DNS setup instructions
     */
    private function render_dns_instructions(array $domain): string|false
    {
        ob_start();
        ?>
        <p><?php _e('Add these DNS records to your domain:', 'dp-email-newsletter'); ?></p>
        <ol>
            <li><strong><?php _e('SPF Record:', 'dp-email-newsletter'); ?></strong>
                <p><?php _e('Add a TXT record with:', 'dp-email-newsletter'); ?></p>
                <code>v=spf1 include:spf.emailit.com ~all</code>
            </li>
            <li><strong><?php _e('DKIM Record:', 'dp-email-newsletter'); ?></strong>
                <p><?php _e('Contact Emailit support for your specific DKIM record values.', 'dp-email-newsletter'); ?></p>
            </li>
            <li><strong><?php _e('MX Record:', 'dp-email-newsletter'); ?></strong>
                <p><?php _e('Add MX record pointing to Emailit servers (if using Emailit for receiving emails).', 'dp-email-newsletter'); ?></p>
            </li>
            <li><strong><?php _e('DMARC Record:', 'dp-email-newsletter'); ?></strong>
                <p><?php _e('Add a TXT record for _dmarc subdomain:', 'dp-email-newsletter'); ?></p>
                <code>v=DMARC1; p=quarantine; rua=mailto:dmarc@<?php echo esc_html($domain['name']); ?></code>
            </li>
        </ol>
        <p><strong><?php _e('Note:', 'dp-email-newsletter'); ?></strong> <?php _e('DNS changes can take up to 24 hours to propagate. After making changes, click "Check DNS" to verify.', 'dp-email-newsletter'); ?></p>
        <?php
        return ob_get_clean();
    }

    /**
     * Handle webhook test AJAX request
     */
    public function handle_test_webhook(): void
    {
        check_admin_referer('dpemail_webhook', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        // Import WebhookHandler class
        $webhook_handler = new \DpemailWP\Api\WebhookHandler();

        // Test the webhook endpoint
        $result = $webhook_handler->test_webhook();

        if ($result['success']) {
            wp_send_json_success([
                'message' => __('Webhook test successful! The endpoint is working correctly.', 'dp-email-newsletter'),
                'details' => $result,
            ]);
        } else {
            wp_send_json_error(__('Webhook test failed: ', 'dp-email-newsletter') . $result['message']);
        }
    }

    /**
     * Handle manual health check AJAX request
     */
    public function handle_manual_health_check(): void
    {
        try {
            check_admin_referer('dpemail_manual_health_check', 'nonce');

            if (!current_user_can('manage_options')) {
                wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
                return;
            }

            // Run health check
            $health_check = new \DpemailWP\Admin\HealthCheck();
            $result = $health_check->trigger_manual_check();

            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('DpemailWP: Health check completed, success=' . ($result['success'] ? 'true' : 'false'));
            }

            if ($result['success']) {
                wp_send_json_success($result);
            } else {
                wp_send_json_error($result['message']);
            }
        } catch (\Exception $e) {
            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('DpemailWP: Health check exception: ' . $e->getMessage());
            }
            wp_send_json_error('Error: ' . $e->getMessage());
        } catch (\Error $e) {
            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('DpemailWP: Health check fatal error: ' . $e->getMessage());
            }
            wp_send_json_error('Fatal error: ' . $e->getMessage());
        }
    }

    /**
     * Handle regenerate webhook secret AJAX request
     */
    public function handle_regenerate_webhook_secret(): void
    {
        check_admin_referer('dpemail_webhook', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        // Generate new webhook secret
        $new_secret = wp_generate_password(32, false);
        update_option('dpemail_wp_webhook_secret', $new_secret, false);

        $this->logger->info('Webhook secret regenerated', [
            'user_id' => get_current_user_id(),
        ]);

        wp_send_json_success([
            'message' => __('Webhook secret regenerated successfully. Make sure to update your webhook configuration with the new secret.', 'dp-email-newsletter'),
            'secret' => $new_secret,
        ]);
    }

    /**
     * AJAX handler for creating database tables
     */
    public function handle_create_tables(): void
    {
        check_admin_referer('dpemail_tools', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        try {
            $schema = new \DpemailWP\Database\Schema();
            $migration = new \DpemailWP\Database\Migration();

            // Create tables
            $schema->create_tables();

            // Run migration to set default data
            $migration->migrate();

            // Verify tables were created
            if ($schema->tables_exist()) {
                $this->logger->info('Database tables created via Tools page', [
                    'user_id' => get_current_user_id(),
                ]);

                wp_send_json_success(__('Database tables created successfully!', 'dp-email-newsletter'));
            } else {
                wp_send_json_error(__('Failed to create some database tables. Check error logs.', 'dp-email-newsletter'));
            }

        } catch (Exception $e) {
            $this->logger->error('Failed to create database tables', [
                'error' => $e->getMessage(),
                'user_id' => get_current_user_id(),
            ]);

            wp_send_json_error(__('Error creating tables: ', 'dp-email-newsletter') . $e->getMessage());
        }
    }

    /**
     * AJAX handler for optimizing database
     */
    public function handle_optimize_db(): void
    {
        check_admin_referer('dpemail_tools', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        try {
            $schema = new \DpemailWP\Database\Schema();
            $results = $schema->optimize_tables();

            $this->logger->info('Database optimization completed', [
                'results' => $results,
                'user_id' => get_current_user_id(),
            ]);

            wp_send_json_success(__('Database optimized successfully!', 'dp-email-newsletter'));

        } catch (Exception $e) {
            $this->logger->error('Database optimization failed', [
                'error' => $e->getMessage(),
                'user_id' => get_current_user_id(),
            ]);

            wp_send_json_error(__('Error optimizing database: ', 'dp-email-newsletter') . $e->getMessage());
        }
    }

    /**
     * AJAX handler for cleaning up old records
     */
    public function handle_cleanup_old(): void
    {
        check_admin_referer('dpemail_tools', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        try {
            $schema = new \DpemailWP\Database\Schema();
            $results = $schema->cleanup_old_records();

            $message = \sprintf(
                __('Cleanup completed! Removed %d events, %d errors, and %d queue items.', 'dp-email-newsletter'),
                $results['events_deleted'],
                $results['errors_deleted'],
                $results['queue_deleted'],
            );

            $this->logger->info('Database cleanup completed', [
                'results' => $results,
                'user_id' => get_current_user_id(),
            ]);

            wp_send_json_success([
                'message' => $message,
                'results' => $results,
            ]);

        } catch (Exception $e) {
            $this->logger->error('Database cleanup failed', [
                'error' => $e->getMessage(),
                'user_id' => get_current_user_id(),
            ]);

            wp_send_json_error(__('Error cleaning up database: ', 'dp-email-newsletter') . $e->getMessage());
        }
    }

    /**
     * Handle subscriber export
     */
    public function handle_export_subscribers(): void
    {
        if (false === check_ajax_referer('dpemail_tools', 'nonce', false)) {
            wp_die('Security check failed');
        }

        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }

        try {
            global $wpdb;
            $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
            $tags_table = \DpemailWP\Database\TableResolver::get('tags');
            $subscriber_tags_table = \DpemailWP\Database\TableResolver::get('subscriber_tags');

            $status = sanitize_text_field($_POST['status'] ?? 'all');
            $tag_filter = sanitize_text_field($_POST['tags'] ?? 'all');

            // Build query
            $query = "SELECT s.email, s.first_name, s.last_name, s.status, s.created_at, s.last_activity,
                      GROUP_CONCAT(t.name SEPARATOR '; ') as tags
                      FROM $subscribers_table s
                      LEFT JOIN $subscriber_tags_table st ON s.id = st.subscriber_id
                      LEFT JOIN $tags_table t ON st.tag_id = t.id
                      WHERE 1=1";

            // Apply filters
            if ($status !== 'all') {
                $query .= $wpdb->prepare(' AND s.status = %s', $status);
            }

            if ($tag_filter !== 'all') {
                $query .= $wpdb->prepare(' AND st.tag_id = %d', \intval($tag_filter));
            }

            $query .= ' GROUP BY s.id ORDER BY s.created_at DESC';

            $subscribers = $wpdb->get_results($query);

            // Generate CSV
            $csv_data = [];
            $csv_data[] = ['Email', 'First Name', 'Last Name', 'Status', 'Created Date', 'Last Activity', 'Tags'];

            foreach ($subscribers as $subscriber) {
                $csv_data[] = [
                    $subscriber->email,
                    $subscriber->first_name,
                    $subscriber->last_name,
                    $subscriber->status,
                    $subscriber->created_at,
                    $subscriber->last_activity,
                    $subscriber->tags,
                ];
            }

            // Convert to CSV string
            $csv_string = '';
            foreach ($csv_data as $row) {
                $csv_string .= implode(',', array_map(fn($field): string => '"' . str_replace('"', '""', $field) . '"', $row)) . "\n";
            }

            $filename = 'dpemail-subscribers-' . date('Y-m-d-H-i-s') . '.csv';

            wp_send_json_success([
                'csv' => $csv_string,
                'filename' => $filename,
                'count' => \count($subscribers),
            ]);

        } catch (Exception $e) {
            $this->logger->error('Subscriber export failed', [
                'error' => $e->getMessage(),
                'user_id' => get_current_user_id(),
            ]);

            wp_send_json_error(__('Export failed: ', 'dp-email-newsletter') . $e->getMessage());
        }
    }

    /**
     * Handle subscriber import
     */
    public function handle_import_subscribers(): void
    {
        if (false === check_ajax_referer('dpemail_tools', 'nonce', false)) {
            wp_die('Security check failed');
        }

        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }

        if (!isset($_FILES['csv_file']) || !isset($_FILES['csv_file']['error']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
            wp_send_json_error(__('No file uploaded or upload error.', 'dp-email-newsletter'));
            return;
        }

        try {
            $default_status = sanitize_text_field($_POST['default_status'] ?? 'active');
            $update_existing = sanitize_text_field($_POST['update_existing'] ?? 'skip');

            $file_path = isset($_FILES['csv_file']['tmp_name']) ? sanitize_text_field(wp_unslash($_FILES['csv_file']['tmp_name'])) : '';
            if ($file_path === '') {
                throw new Exception('Uploaded file path is missing');
            }

            // Validate file exists and is readable
            if (!file_exists($file_path) || !is_readable($file_path)) {
                throw new Exception('Uploaded file is not accessible');
            }

            $csv_data = array_map('str_getcsv', file($file_path));

            if ($csv_data === []) {
                throw new Exception('CSV file is empty or could not be read');
            }

            $headers = array_shift($csv_data); // Remove header row

            // Normalize headers
            $headers = array_map('strtolower', array_map('trim', $headers));

            // Define expected fields and their mapping
            $expected_fields = [
                'email' => 'email',
                'first_name' => 'first_name',
                'last_name' => 'last_name',
                'status' => 'status',
                'phone' => 'phone',
                'source' => 'source',
                'tags' => 'tags',
            ];

            // Filter headers to only include expected fields
            $valid_headers = [];
            $ignored_headers = [];
            foreach ($headers as $header) {
                if (isset($expected_fields[$header])) {
                    $valid_headers[] = $header;
                } else {
                    $ignored_headers[] = $header;
                }
            }

            // Log import attempt
            $this->logger->info('Starting subscriber import', [
                'all_headers' => $headers,
                'valid_headers' => $valid_headers,
                'ignored_headers' => $ignored_headers,
                'row_count' => \count($csv_data),
                'user_id' => get_current_user_id(),
            ]);

            // Validate required headers
            if (!\in_array('email', $valid_headers, true)) {
                throw new Exception('CSV file must contain an "email" column');
            }

            $stats = [
                'imported' => 0,
                'updated' => 0,
                'skipped' => 0,
                'errors' => [],
                'warnings' => [],
            ];

            // Add warning about ignored columns if any
            if ($ignored_headers !== []) {
                $stats['warnings'][] = 'The following columns were ignored: ' . implode(', ', $ignored_headers);
            }

            $subscriber_manager = new \DpemailWP\Subscriber\Manager();

            foreach ($csv_data as $row_index => $row) {
                $row_number = $row_index + 2; // +2 because we removed header and array is 0-indexed

                // Skip empty rows
                if (array_filter($row) === []) {
                    continue;
                }

                // Map CSV data - only process valid fields
                $subscriber_data = [];
                foreach ($valid_headers as $header) {
                    $csv_index = array_search($header, $headers, true);
                    if ($csv_index !== false && isset($row[$csv_index])) {
                        $subscriber_data[$header] = trim($row[$csv_index]);
                    }
                }

                // Validate required fields
                if (empty($subscriber_data['email'])) {
                    $stats['errors'][] = "Row $row_number: Email is required";
                    continue;
                }

                if (!is_email($subscriber_data['email'])) {
                    $stats['errors'][] = "Row $row_number: Invalid email format: " . $subscriber_data['email'];
                    continue;
                }

                // Prepare subscriber data
                $data = [
                    'email' => sanitize_email($subscriber_data['email']),
                    'first_name' => sanitize_text_field($subscriber_data['first_name'] ?? ''),
                    'last_name' => sanitize_text_field($subscriber_data['last_name'] ?? ''),
                    'phone' => sanitize_text_field($subscriber_data['phone'] ?? ''),
                    'status' => \in_array($subscriber_data['status'] ?? '', ['active', 'inactive', 'pending', 'lead'], true)
                              ? $subscriber_data['status']
                              : $default_status,
                    'source' => empty($subscriber_data['source']) ? 'csv_import' : $subscriber_data['source'],
                ];

                // Handle tags if present.
                // Accept ';' and ',' as separators so exports from spreadsheets
                // work even when users forget the recommended semicolon format.
                // Also strip stray surrounding quotes (happens when users type
                // quotes into the cell; the spreadsheet double-escapes them).
                $tags_to_add = [];
                if (isset($subscriber_data['tags']) && ($subscriber_data['tags'] !== '' && $subscriber_data['tags'] !== '0')) {
                    $raw = (string) $subscriber_data['tags'];
                    $tag_names = preg_split('/[;,]/', $raw) ?: [];
                    foreach ($tag_names as $tag_name) {
                        $tag_name = trim((string) $tag_name);
                        // Strip surrounding ", ', or Unicode quotes that leaked in from the cell.
                        $tag_name = trim($tag_name, " \t\n\r\0\x0B\"'“”‘’");
                        if ($tag_name !== '') {
                            $tags_to_add[] = $tag_name;
                        }
                    }
                }

                // Check if subscriber exists
                global $wpdb;
                $existing = $wpdb->get_var($wpdb->prepare(
                    'SELECT id FROM ' . TableResolver::get('subscribers') . ' WHERE email = %s',
                    $data['email'],
                ));

                if ($existing) {
                    if ($update_existing === 'update') {
                        $subscriber_manager->update_subscriber($existing, $data);
                        $stats['updated']++;

                        // Update tags if present
                        if ($tags_to_add !== []) {
                            $this->update_subscriber_tags($existing, $tags_to_add);
                        }
                    } else {
                        $stats['skipped']++;
                    }
                } else {
                    $result = $subscriber_manager->create_or_update_subscriber($data['email'], $data);
                    if ($result) {
                        $stats['imported']++;

                        // Add tags if present
                        if ($tags_to_add !== []) {
                            $this->update_subscriber_tags($result, $tags_to_add);
                        }
                    } else {
                        $stats['errors'][] = "Row $row_number: Failed to create subscriber for " . $data['email'];
                    }
                }
            }

            $this->logger->info('Subscriber import completed', [
                'stats' => $stats,
                'user_id' => get_current_user_id(),
            ]);

            wp_send_json_success($stats);

        } catch (Exception $e) {
            $this->logger->error('Subscriber import failed', [
                'error' => $e->getMessage(),
                'user_id' => get_current_user_id(),
            ]);

            wp_send_json_error(__('Import failed: ', 'dp-email-newsletter') . $e->getMessage());
        }
    }

    /**
     * Handle importing WordPress user accounts as subscribers
     */
    public function handle_import_wp_users(): void
    {
        if (false === check_ajax_referer('dpemail_tools', 'nonce', false)) {
            wp_die('Security check failed');
        }

        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }

        try {
            $role = sanitize_text_field($_POST['role'] ?? 'all');
            $default_status = sanitize_text_field($_POST['default_status'] ?? 'active');
            $update_existing = sanitize_text_field($_POST['update_existing'] ?? 'skip');

            // Build user query args
            $args = [
                'number' => -1,
                'fields' => ['ID', 'user_email', 'display_name'],
            ];

            if ($role !== 'all') {
                $args['role'] = $role;
            }

            $wp_users = get_users($args);

            $stats = [
                'imported' => 0,
                'updated' => 0,
                'skipped' => 0,
                'total_users' => \count($wp_users),
                'errors' => [],
            ];

            $subscriber_manager = new \DpemailWP\Subscriber\Manager();
            global $wpdb;
            $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');

            foreach ($wp_users as $wp_user) {
                $email = sanitize_email($wp_user->user_email);

                if (!is_email($email)) {
                    $stats['errors'][] = \sprintf('User #%d: Invalid email address', $wp_user->ID);
                    continue;
                }

                // Get full user meta for first/last name
                $first_name = get_user_meta($wp_user->ID, 'first_name', true);
                $last_name = get_user_meta($wp_user->ID, 'last_name', true);

                // Fallback: parse display_name if names are empty
                if (empty($first_name) && empty($last_name) && !empty($wp_user->display_name)) {
                    $name_parts = explode(' ', $wp_user->display_name, 2);
                    $first_name = $name_parts[0] ?? '';
                    $last_name = $name_parts[1] ?? '';
                }

                $data = [
                    'first_name' => sanitize_text_field($first_name),
                    'last_name' => sanitize_text_field($last_name),
                    'status' => $default_status,
                    'source' => 'wp_user_import',
                ];

                // Check if subscriber already exists
                $existing = $wpdb->get_var($wpdb->prepare(
                    "SELECT id FROM {$subscribers_table} WHERE email = %s",
                    $email,
                ));

                if ($existing) {
                    if ($update_existing === 'update') {
                        $subscriber_manager->update_subscriber($existing, $data);
                        // Link user_id if not already set
                        $wpdb->update($subscribers_table, ['user_id' => $wp_user->ID], ['id' => $existing]);
                        $stats['updated']++;
                    } else {
                        $stats['skipped']++;
                    }
                } else {
                    $result = $subscriber_manager->create_or_update_subscriber($email, $data);
                    if ($result) {
                        // Link the WordPress user_id to the subscriber
                        $wpdb->update($subscribers_table, ['user_id' => $wp_user->ID], ['id' => $result]);
                        $stats['imported']++;
                    } else {
                        $stats['errors'][] = \sprintf('User #%d (%s): Failed to create subscriber', $wp_user->ID, $email);
                    }
                }
            }

            $this->logger->info('WordPress user import completed', [
                'stats' => $stats,
                'role' => $role,
                'user_id' => get_current_user_id(),
            ]);

            wp_send_json_success($stats);

        } catch (\Exception $e) {
            $this->logger->error('WordPress user import failed', [
                'error' => $e->getMessage(),
                'user_id' => get_current_user_id(),
            ]);

            wp_send_json_error(__('Import failed: ', 'dp-email-newsletter') . $e->getMessage());
        }
    }

    /**
     * Handle sample CSV download
     */
    public function handle_download_sample_csv(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }

        // Include all possible fields that can be imported
        $csv_content = "email,first_name,last_name,status,phone,source,tags\n";
        $csv_content .= "john.doe@example.com,John,Doe,active,555-0123,website,newsletter;customer\n";
        $csv_content .= "jane.smith@example.com,Jane,Smith,pending,555-0124,form,newsletter\n";
        $csv_content .= "bob.johnson@example.com,Bob,Johnson,active,555-0125,import,premium\n";

        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="dpemail-sample-import.csv"');
        header('Content-Length: ' . \strlen($csv_content));

        echo $csv_content;
        exit;
    }

    /**
     * Render queue status information with enhanced metrics
     */
    private function render_queue_status(): void
    {
        global $wpdb;

        try {
            $queue_table = \DpemailWP\Database\TableResolver::get('queue');

            // Check if queue table exists
            $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$queue_table'");

            if (!$table_exists) {
                echo '<div class="dpemail-notice dpemail-notice-warning"><p>' .
                     __('Queue table not found. Newsletter sending may not be set up properly.', 'dp-email-newsletter') .
                     '</p></div>';
                return;
            }

            $stats = [
                'pending' => \intval($wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'") ?: 0),
                'sending' => \intval($wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'sending'") ?: 0),
                'sent' => \intval($wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'sent'") ?: 0),
                'failed' => \intval($wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'failed'") ?: 0),
            ];

            // Calculate processing rate (emails sent in the last 10 minutes)
            $ten_minutes_ago = date('Y-m-d H:i:s', strtotime('-10 minutes'));
            $recent_sent = \intval($wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $queue_table
                 WHERE status = 'sent'
                 AND sent_at >= %s",
                $ten_minutes_ago,
            )) ?: 0);

            // Processing rate: emails per minute
            $processing_rate = $recent_sent > 0 ? round($recent_sent / 10, 1) : 0;

            // Estimated time to completion (in minutes)
            $estimated_minutes = 0;
            if ($stats['pending'] > 0 && $processing_rate > 0) {
                $estimated_minutes = ceil($stats['pending'] / $processing_rate);
            }

            // Get queue settings for batch size
            $settings = get_option('dpemail_wp_settings', []);
            $batch_size = isset($settings['queue_batch_size']) ? \intval($settings['queue_batch_size']) : 100;
            $rate_limit = isset($settings['send_rate_limit']) ? \intval($settings['send_rate_limit']) : 100;

            // Check for stuck newsletters
            $stuck_newsletters = $wpdb->get_var(
                "SELECT COUNT(*) FROM {$wpdb->posts}
                 WHERE post_type = 'dpemail_newsletter'
                 AND post_status = 'sending'
                 AND post_modified < DATE_SUB(NOW(), INTERVAL 2 HOUR)",
            ) ?: 0;

            // Get recent errors (failed items in last hour - check by last_attempt_at or created_at)
            $one_hour_ago = date('Y-m-d H:i:s', strtotime('-1 hour'));
            $recent_failures = \intval($wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $queue_table
                 WHERE status = 'failed'
                 AND (last_attempt_at >= %s OR (last_attempt_at IS NULL AND created_at >= %s))",
                $one_hour_ago,
                $one_hour_ago,
            )) ?: 0);

            ?>
        <div class="dpemail-queue-dashboard">
            <!-- Queue Statistics -->
            <div class="dpemail-grid dpemail-grid-4" style="margin-bottom: 20px;">
                <div class="dpemail-stat-card">
                    <div class="dpemail-stat-value"><?php echo dpemail_num($stats['pending']); ?></div>
                    <div class="dpemail-stat-label"><?php _e('Pending', 'dp-email-newsletter'); ?></div>
                </div>
                <div class="dpemail-stat-card">
                    <div class="dpemail-stat-value"><?php echo dpemail_num($stats['sending']); ?></div>
                    <div class="dpemail-stat-label"><?php _e('Sending', 'dp-email-newsletter'); ?></div>
                </div>
                <div class="dpemail-stat-card">
                    <div class="dpemail-stat-value" style="color: #00a32a;"><?php echo dpemail_num($stats['sent']); ?></div>
                    <div class="dpemail-stat-label"><?php _e('Sent', 'dp-email-newsletter'); ?></div>
                </div>
                <div class="dpemail-stat-card">
                    <div class="dpemail-stat-value" style="color: #d63638;"><?php echo dpemail_num($stats['failed']); ?></div>
                    <div class="dpemail-stat-label"><?php _e('Failed', 'dp-email-newsletter'); ?></div>
                </div>
            </div>

            <!-- Processing Metrics -->
            <div class="dpemail-card" style="margin-bottom: 15px;">
                <div class="dpemail-card-body">
                    <h4 style="margin-top: 0;"><?php _e('Processing Metrics', 'dp-email-newsletter'); ?></h4>
                    <div class="dpemail-grid dpemail-grid-3">
                        <div>
                            <strong><?php _e('Processing Rate:', 'dp-email-newsletter'); ?></strong><br>
                            <span style="font-size: 18px; color: #0073aa;">
                                <?php echo $processing_rate > 0 ? dpemail_num($processing_rate, 1) : __('N/A', 'dp-email-newsletter'); ?>
                                <?php _e('emails/min', 'dp-email-newsletter'); ?>
                            </span>
                        </div>
                        <div>
                            <strong><?php _e('Estimated Time:', 'dp-email-newsletter'); ?></strong><br>
                            <span style="font-size: 18px; color: #0073aa;">
                                <?php if ($estimated_minutes > 0): ?>
                                    <?php
                                        if ($estimated_minutes < 60) {
                                            printf(_n('%d minute', '%d minutes', $estimated_minutes, 'dp-email-newsletter'), $estimated_minutes);
                                        } else {
                                            $hours = floor($estimated_minutes / 60);
                                            $mins = $estimated_minutes % 60;
                                            printf(__('%d hour(s) %d minute(s)', 'dp-email-newsletter'), $hours, $mins);
                                        }
            ?>
                                <?php else: ?>
                                    <?php _e('N/A', 'dp-email-newsletter'); ?>
                                <?php endif; ?>
                            </span>
                        </div>
                        <div>
                            <strong><?php _e('Configuration:', 'dp-email-newsletter'); ?></strong><br>
                            <span style="font-size: 14px; color: #666;">
                                <?php printf(__('Batch: %d, Rate Limit: %d/min', 'dp-email-newsletter'), $batch_size, $rate_limit); ?>
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Recent Errors/Warnings -->
            <?php if ($recent_failures > 0 || $stuck_newsletters > 0): ?>
            <div class="dpemail-card" style="margin-bottom: 15px;">
                <div class="dpemail-card-body">
                    <h4 style="margin-top: 0; color: #d63638;"><?php _e('Warnings & Errors', 'dp-email-newsletter'); ?></h4>
                    <?php if ($recent_failures > 0): ?>
                    <div class="dpemail-notice dpemail-notice-error" style="margin-bottom: 10px;">
                        <p>
                            <strong><?php _e('Recent Failures:', 'dp-email-newsletter'); ?></strong>
                            <?php printf(
                                _n('%d email failed in the last hour', '%d emails failed in the last hour', $recent_failures, 'dp-email-newsletter'),
                                $recent_failures,
                            ); ?>
                        </p>
                    </div>
                    <?php endif; ?>

                    <?php if ($stuck_newsletters > 0): ?>
                    <div class="dpemail-notice dpemail-notice-warning">
                        <p>
                            <strong><?php _e('Stuck Newsletters:', 'dp-email-newsletter'); ?></strong>
                            <?php printf(
                                _n('%d newsletter is stuck in sending status', '%d newsletters are stuck in sending status', $stuck_newsletters, 'dp-email-newsletter'),
                                $stuck_newsletters,
                            ); ?>
                            <?php _e('Use the "Fix Stuck Newsletters" button above to resolve this.', 'dp-email-newsletter'); ?>
                        </p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Manual Queue Processing -->
            <?php if ($stats['pending'] > 0): ?>
            <div class="dpemail-card">
                <div class="dpemail-card-body">
                    <h4 style="margin-top: 0;"><?php _e('Manual Processing', 'dp-email-newsletter'); ?></h4>
                    <form method="post" action="" style="margin: 0;">
                        <?php wp_nonce_field('dpemail_tools_nonce', 'tools_nonce'); ?>
                        <p>
                            <?php printf(
                                __('There are %s pending emails in the queue. Click the button below to process them manually.', 'dp-email-newsletter'),
                                '<strong>' . dpemail_num($stats['pending']) . '</strong>',
                            ); ?>
                        </p>
                        <p>
                            <button type="submit" name="process_queue" class="button button-primary">
                                <span class="dashicons dashicons-controls-play" style="margin-right: 5px;"></span>
                                <?php _e('Process Queue Now', 'dp-email-newsletter'); ?>
                            </button>
                        </p>
                    </form>
                </div>
            </div>
            <?php else: ?>
            <div class="dpemail-notice dpemail-notice-success">
                <p>
                    <strong><?php _e('Queue Status:', 'dp-email-newsletter'); ?></strong>
                    <?php _e('All emails have been processed. No pending items in the queue.', 'dp-email-newsletter'); ?>
                </p>
            </div>
            <?php endif; ?>
        </div>

        <?php
        } catch (Exception $e) {
            echo '<div class="dpemail-notice dpemail-notice-error"><p>' .
                 __('Error loading queue status: ', 'dp-email-newsletter') . esc_html($e->getMessage()) .
                 '</p></div>';
        }
    }

    /**
     * Helper method to update subscriber tags during import
     */
    private function update_subscriber_tags($subscriber_id, $tag_names): void
    {
        global $wpdb;

        $tags_table = \DpemailWP\Database\TableResolver::get('tags');
        $subscriber_tags_table = \DpemailWP\Database\TableResolver::get('subscriber_tags');

        foreach ($tag_names as $tag_name) {
            $slug = sanitize_title($tag_name);

            // Check if tag exists (by slug, matching the UNIQUE index), create if not
            $tag_id = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM $tags_table WHERE slug = %s",
                $slug,
            ));

            if (!$tag_id) {
                $inserted = $wpdb->insert($tags_table, [
                    'name' => $tag_name,
                    'slug' => $slug,
                    'color' => '#' . substr(md5((string) $tag_name), 0, 6), // Generate random color
                    'subscriber_count' => 0,
                    'created_at' => current_time('mysql'),
                ]);
                if ($inserted === false) {
                    $this->logger->error('Failed to create tag during import', [
                        'tag_name' => $tag_name,
                        'slug' => $slug,
                        'db_error' => $wpdb->last_error,
                    ]);
                    continue;
                }
                $tag_id = (int) $wpdb->insert_id;
            }

            // Check if subscriber already has this tag
            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM $subscriber_tags_table WHERE subscriber_id = %d AND tag_id = %d",
                $subscriber_id,
                $tag_id,
            ));

            if (!$existing) {
                // Add tag to subscriber
                $wpdb->insert($subscriber_tags_table, [
                    'subscriber_id' => $subscriber_id,
                    'tag_id' => $tag_id,
                    'created_at' => current_time('mysql'),
                ]);

                // Increment tag count
                $wpdb->query($wpdb->prepare(
                    "UPDATE $tags_table SET subscriber_count = subscriber_count + 1 WHERE id = %d",
                    $tag_id,
                ));
            }
        }
    }

    public function handle_delete_legacy_options(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(__('You do not have permission to perform this action.', 'dp-email-newsletter'));
        }
        check_admin_referer('dpemail_delete_legacy_options');
        delete_option('emailit_wp_settings');
        delete_option('emailit_wp_api_key');
        wp_safe_redirect(add_query_arg(['page' => 'dpemail-wp-settings', 'dpemail_notice' => 'legacy_deleted'], admin_url('admin.php')));
        exit;
    }

    public function cli_health_check(): void
    {
        $results = [];
        global $wpdb;

        // Tables check
        $tables = [
            'subscribers' => \DpemailWP\Database\TableResolver::get('subscribers'),
            'tags' => \DpemailWP\Database\TableResolver::get('tags'),
            'subscriber_tags' => \DpemailWP\Database\TableResolver::get('subscriber_tags'),
        ];
        foreach ($tables as $label => $table) {
            $exists = ($wpdb->get_var("SHOW TABLES LIKE '$table'") === $table);
            $results["table_$label"] = $exists ? 'ok' : 'missing';
        }

        // Provider & keys
        $settings = get_option('dpemail_wp_settings', []);
        $selected = $settings['email_provider'] ?? null;
        $has_maileroo = !empty(get_option('dpemail_secret_maileroo_api_key', ''));
        $has_emailit = !empty(get_option('dpemail_secret_emailit_api_key', '')) || get_option('dpemail_wp_api_key');
        $results['provider_selected'] = $selected ?: 'auto';
        $results['key_maileroo'] = $has_maileroo ? 'present' : 'absent';
        $results['key_emailit'] = $has_emailit ? 'present' : 'absent';

        // AJAX nonce sanity
        $nonce = wp_create_nonce('dpemail_subscribers');
        $results['nonce_generated'] = empty($nonce) ? 'failed' : 'ok';

        // Output
        foreach ($results as $k => $v) {
            \WP_CLI::log(\sprintf('%s: %s', $k, $v));
        }
    }

    /**
     * Render Email Verification section description
     */
    public function render_verification_section(): void
    {
        echo '<p>' . __('Configure email verification using Zeruh.com to validate email addresses during registration.', 'dp-email-newsletter') . '</p>';
        echo '<p><a href="https://zeruh.com" target="_blank">' . __('Get your Zeruh API key', 'dp-email-newsletter') . '</a></p>';
    }

    /**
     * Render Zeruh API key field
     */
    public function render_zeruh_api_key_field(): void
    {
        $api_key = get_option('dpemail_zeruh_api_key');
        $is_encrypted = !empty($api_key);
        ?>
        <input type="text"
               name="dpemail_zeruh_api_key"
               id="dpemail_zeruh_api_key"
               value="<?php echo $is_encrypted ? '********************' : ''; ?>"
               class="regular-text"
               placeholder="<?php esc_attr_e('Enter your Zeruh API key', 'dp-email-newsletter'); ?>"
               onfocus="if(this.value === '********************') this.value = '';">
        <p class="description">
            <?php _e('Your Zeruh API key for email verification. Keys are encrypted before storage.', 'dp-email-newsletter'); ?>
            <?php if ($is_encrypted): ?>
                <br><strong><?php _e('API key is configured', 'dp-email-newsletter'); ?></strong>
                <br><em><?php _e('Leave as-is to keep existing key, or enter a new key to replace it.', 'dp-email-newsletter'); ?></em>
            <?php endif; ?>
        </p>
        <?php
    }

    /**
     * Render Zeruh API endpoint field
     */
    public function render_zeruh_api_endpoint_field(): void
    {
        $endpoint = get_option('dpemail_zeruh_api_endpoint', 'https://api.zeruh.com/v1');
        ?>
        <input type="text"
               name="dpemail_zeruh_api_endpoint"
               id="dpemail_zeruh_api_endpoint"
               value="<?php echo esc_attr($endpoint); ?>"
               class="regular-text"
               placeholder="https://api.zeruh.com/v1">
        <p class="description">
            <?php _e('Your Zeruh API endpoint URL. This is provided in your Zeruh account dashboard.', 'dp-email-newsletter'); ?>
            <br><strong><?php _e('Default:', 'dp-email-newsletter'); ?></strong> https://api.zeruh.com/v1
        </p>
        <?php
    }

    /**
     * Render verify WordPress registration field
     */
    public function render_verify_wordpress_field(): void
    {
        $settings = get_option('dpemail_verification_settings', []);
        $enabled = !empty($settings['verify_wordpress_registration']);
        ?>
        <label>
            <input type="checkbox"
                   name="dpemail_verification_settings[verify_wordpress_registration]"
                   value="1"
                   <?php checked($enabled); ?>>
            <?php _e('Require email verification for WordPress user registrations', 'dp-email-newsletter'); ?>
        </label>
        <p class="description">
            <?php _e('When enabled, new WordPress users must verify their email address before their subscriber account is activated.', 'dp-email-newsletter'); ?>
        </p>
        <?php
    }

    /**
     * Render verify WooCommerce registration field
     */
    public function render_verify_woocommerce_field(): void
    {
        $settings = get_option('dpemail_verification_settings', []);
        $enabled = !empty($settings['verify_woocommerce_registration']);
        ?>
        <label>
            <input type="checkbox"
                   name="dpemail_verification_settings[verify_woocommerce_registration]"
                   value="1"
                   <?php checked($enabled); ?>>
            <?php _e('Require email verification for WooCommerce customer registrations', 'dp-email-newsletter'); ?>
        </label>
        <p class="description">
            <?php _e('When enabled, new WooCommerce customers must verify their email address before their subscriber account is activated.', 'dp-email-newsletter'); ?>
        </p>
        <?php
    }

    /**
     * Render enable batch re-verification field
     */
    public function render_enable_batch_reverification_field(): void
    {
        $settings = get_option('dpemail_verification_settings', []);
        $enabled = !empty($settings['enable_batch_reverification']);
        ?>
        <label>
            <input type="checkbox"
                   name="dpemail_verification_settings[enable_batch_reverification]"
                   value="1"
                   <?php checked($enabled); ?>>
            <?php _e('Automatically re-verify emails older than 30 days', 'dp-email-newsletter'); ?>
        </label>
        <p class="description">
            <?php _e('When enabled, a daily cron job will re-verify emails that haven\'t been checked in 30+ days. Runs at 2 AM daily.', 'dp-email-newsletter'); ?>
        </p>
        <?php
    }

    /**
     * Render delete undeliverable users field
     */
    public function render_delete_undeliverable_users_field(): void
    {
        $settings = get_option('dpemail_verification_settings', []);
        $enabled = !empty($settings['delete_undeliverable_users']);
        ?>
        <label>
            <input type="checkbox"
                   name="dpemail_verification_settings[delete_undeliverable_users]"
                   value="1"
                   <?php checked($enabled); ?>>
            <?php _e('Automatically delete WordPress user accounts with undeliverable emails', 'dp-email-newsletter'); ?>
        </label>
        <p class="description">
            <strong style="color: #d63638;"><?php _e('Warning:', 'dp-email-newsletter'); ?></strong>
            <?php _e('When batch re-verification finds undeliverable emails, the associated WordPress user accounts will be permanently deleted (except administrators). You will receive an email notification with details.', 'dp-email-newsletter'); ?>
        </p>
        <?php
    }

    /**
     * Render verify contact form emails field
     */
    public function render_verify_contact_form_field(): void
    {
        $settings = get_option('dpemail_verification_settings', []);
        $enabled  = !empty($settings['verify_contact_form']);
        $has_key  = !empty(get_option('dpemail_zeruh_api_key'));
        ?>
        <label>
            <input type="checkbox"
                   name="dpemail_verification_settings[verify_contact_form]"
                   value="1"
                   <?php checked($enabled); ?>
                   <?php disabled(!$has_key); ?>>
            <?php _e('Verify email addresses submitted via contact forms using Zeruh', 'dp-email-newsletter'); ?>
        </label>
        <p class="description">
            <?php if ($has_key): ?>
                <?php _e('When enabled, each submitted email is checked against Zeruh. Undeliverable addresses are rejected with an error message.', 'dp-email-newsletter'); ?>
            <?php else: ?>
                <strong><?php _e('A Zeruh API key is required. Add your key above to enable this option.', 'dp-email-newsletter'); ?></strong>
            <?php endif; ?>
        </p>
        <?php
    }

    /**
     * Render Cloudflare Turnstile section description
     */
    public function render_turnstile_section(): void
    {
        echo '<p>' . __('Configure Cloudflare Turnstile for spam protection on public forms.', 'dp-email-newsletter') . '</p>';
        echo '<p><a href="https://dash.cloudflare.com/?to=/:account/turnstile" target="_blank">' . __('Get your Turnstile keys', 'dp-email-newsletter') . '</a></p>';
    }

    /**
     * Render Turnstile site key field
     */
    public function render_turnstile_site_key_field(): void
    {
        $site_key = get_option('dpemail_turnstile_site_key', '');
        ?>
        <input type="text"
               name="dpemail_turnstile_site_key"
               id="dpemail_turnstile_site_key"
               value="<?php echo esc_attr($site_key); ?>"
               class="regular-text"
               placeholder="<?php esc_attr_e('Enter your Turnstile site key', 'dp-email-newsletter'); ?>">
        <p class="description">
            <?php _e('Your Cloudflare Turnstile site key (visible in frontend code).', 'dp-email-newsletter'); ?>
        </p>
        <?php
    }

    /**
     * Render Turnstile secret key field
     */
    public function render_turnstile_secret_key_field(): void
    {
        $secret_key = get_option('dpemail_turnstile_secret_key', '');
        $has_key = !empty($secret_key);
        ?>
        <input type="text"
               name="dpemail_turnstile_secret_key"
               id="dpemail_turnstile_secret_key"
               value="<?php echo $has_key ? '********************' : ''; ?>"
               class="regular-text"
               placeholder="<?php esc_attr_e('Enter your Turnstile secret key', 'dp-email-newsletter'); ?>"
               onfocus="if(this.value === '********************') this.value = '';">
        <p class="description">
            <?php _e('Your Cloudflare Turnstile secret key (used for server-side verification).', 'dp-email-newsletter'); ?>
            <?php if ($has_key): ?>
                <br><strong><?php _e('Secret key is configured', 'dp-email-newsletter'); ?></strong>
                <br><em><?php _e('Leave as-is to keep existing key, or enter a new key to replace it.', 'dp-email-newsletter'); ?></em>
            <?php endif; ?>
        </p>
        <?php
    }

    /**
     * Sanitize advanced options (attachments, fallback, webhook test mode)
     */
    public function sanitize_advanced_options($input): array
    {
        $sanitized = [];
        $sanitized['enable_attachments'] = !empty($input['enable_attachments']);
        $sanitized['fallback_enabled'] = !empty($input['fallback_enabled']);
        $sanitized['webhook_test_mode'] = !empty($input['webhook_test_mode']);
        $sanitized['skip_domain_match'] = !empty($input['skip_domain_match']);
        $sanitized['disable_signup_form_css'] = !empty($input['disable_signup_form_css']);
        $sanitized['verbose_webhook_logs'] = !empty($input['verbose_webhook_logs']);
        $sanitized['maileroo_domain_id'] = isset($input['maileroo_domain_id']) && (int) $input['maileroo_domain_id'] > 0
            ? (int) $input['maileroo_domain_id']
            : 0;

        if (isset($input['max_attachment_size_mb'])) {
            $sanitized['max_attachment_size'] = max(1, min(25, \floatval($input['max_attachment_size_mb']))) * 1048576;
        } else {
            $sanitized['max_attachment_size'] = 5242880;
        }

        if (isset($input['fallback_threshold'])) {
            $sanitized['fallback_threshold'] = max(1, min(10, \intval($input['fallback_threshold'])));
        } else {
            $sanitized['fallback_threshold'] = 3;
        }

        return $sanitized;
    }

    /**
     * Sanitize verification settings
     */
    public function sanitize_verification_settings($input): array
    {
        return [
            'verify_wordpress_registration'  => !empty($input['verify_wordpress_registration']),
            'verify_woocommerce_registration' => !empty($input['verify_woocommerce_registration']),
            'enable_batch_reverification'    => !empty($input['enable_batch_reverification']),
            'delete_undeliverable_users'     => !empty($input['delete_undeliverable_users']),
            'verify_contact_form'            => !empty($input['verify_contact_form']),
        ];
    }

    /**
     * Sanitize contact form settings
     */
    public function sanitize_contact_form_settings($input): array
    {
        $sanitized = [];

        $sanitized['from_name'] = sanitize_text_field($input['from_name'] ?? '');

        if (isset($input['subject_options'])) {
            // Input may be a newline-separated string (WP Settings API / options.php)
            // or an already-processed array (direct update_option() call from ContactForms save).
            $raw = \is_array($input['subject_options'])
                ? $input['subject_options']
                : array_filter(array_map('trim', explode("\n", $input['subject_options'])));
            $sanitized['subject_options'] = array_values(array_map('sanitize_text_field', $raw));
        } else {
            $sanitized['subject_options'] = ['General Inquiry', 'Support', 'Sales', 'Partnership', 'Other'];
        }

        $sanitized['admin_notification_email'] = isset($input['admin_notification_email'])
            ? sanitize_email($input['admin_notification_email'])
            : get_option('admin_email');

        $sanitized['auto_responder_enabled'] = !empty($input['auto_responder_enabled']);

        $sanitized['auto_responder_message'] = isset($input['auto_responder_message'])
            ? wp_kses_post($input['auto_responder_message'])
            : 'Thanks for contacting us, we will be in contact with you shortly.';

        $sanitized['weekly_summary_enabled'] = !empty($input['weekly_summary_enabled']);

        $weekly_summary_email = $input['weekly_summary_email'] ?? null;
        $sanitized['weekly_summary_email'] = \is_string($weekly_summary_email)
            ? \DpemailWP\Forms\WeeklySummary::normalize_recipients($weekly_summary_email)
            : '';

        $weekly_day = (int) ($input['weekly_summary_day'] ?? 1);
        $sanitized['weekly_summary_day'] = \in_array($weekly_day, range(1, 7), true) ? $weekly_day : 1;

        $weekly_time = $input['weekly_summary_time'] ?? '05:00';
        $sanitized['weekly_summary_time'] = preg_match('/^\d{2}:\d{2}$/', $weekly_time) ? $weekly_time : '05:00';

        return $sanitized;
    }

    /**
     * Sanitize Zeruh API key (with encryption)
     */
    public function sanitize_zeruh_api_key($input)
    {
        // If the input is the masked placeholder, don't update
        if ($input === '********************') {
            return get_option('dpemail_zeruh_api_key');
        }

        // If empty, delete the option
        if (empty($input)) {
            delete_option('dpemail_zeruh_api_key');
            return '';
        }

        // Sanitize and encrypt the API key
        $sanitized = sanitize_text_field($input);

        // Encrypt before storing
        $encrypted = Encryption::encrypt($sanitized);

        return $encrypted;
    }

    /**
     * Sanitize Zeruh API endpoint
     */
    public function sanitize_zeruh_api_endpoint($input): string
    {
        // If empty, use default
        if (empty($input)) {
            return 'https://api.zeruh.com/v1';
        }

        // Parse the URL to extract just the base
        $parsed = parse_url((string) $input);

        if (!$parsed || empty($parsed['host'])) {
            add_settings_error(
                'dpemail_zeruh_api_endpoint',
                'invalid_url',
                __('Invalid Zeruh API endpoint URL. Using default.', 'dp-email-newsletter'),
            );
            return 'https://api.zeruh.com/v1';
        }

        // Reconstruct clean base URL without query parameters
        $scheme = empty($parsed['scheme']) ? 'https' : $parsed['scheme'];
        $host = $parsed['host'];
        $path = empty($parsed['path']) ? '' : $parsed['path'];

        // Remove /verify or any endpoint-specific paths
        $path = preg_replace('#/(verify|account)(\?.*)?$#', '', $path);

        // Remove any embedded URL from the path (catches doubled base URL, e.g. /v1https://...)
        $path = preg_replace('#https?://.*$#i', '', (string) $path);

        // Remove trailing slash
        $path = rtrim((string) $path, '/');

        // Build clean URL
        $sanitized = $scheme . '://' . $host . $path;

        // Validate final URL
        if (!filter_var($sanitized, FILTER_VALIDATE_URL)) {
            add_settings_error(
                'dpemail_zeruh_api_endpoint',
                'invalid_url',
                __('Invalid Zeruh API endpoint URL. Using default.', 'dp-email-newsletter'),
            );
            return 'https://api.zeruh.com/v1';
        }

        return $sanitized;
    }

    /**
     * Sanitize Turnstile secret key (with encryption)
     */
    public function sanitize_turnstile_secret_key($input)
    {
        // If the input is the masked placeholder, don't update
        if ($input === '********************') {
            return get_option('dpemail_turnstile_secret_key');
        }

        // If empty, delete the option
        if (empty($input)) {
            delete_option('dpemail_turnstile_secret_key');
            return '';
        }

        // Sanitize and encrypt the secret key
        $sanitized = sanitize_text_field($input);

        // Encrypt before storing
        $encrypted = Encryption::encrypt($sanitized);

        return $encrypted;
    }

    public function render_campaign_report_section(): void
    {
        echo '<p>' . esc_html__('Send an automated performance summary to nominated email addresses after each newsletter campaign completes.', 'dp-email-newsletter') . '</p>';
    }

    public function render_campaign_report_enabled_field(): void
    {
        $settings = get_option('dpemail_report_settings', []);
        $enabled  = !empty($settings['campaign_report_enabled']);
        ?>
        <label>
            <input type="checkbox" name="dpemail_report_settings[campaign_report_enabled]" value="1" <?php checked($enabled); ?>>
            <?php esc_html_e('Email a campaign report after each newsletter is sent', 'dp-email-newsletter'); ?>
        </label>
        <?php
    }

    public function render_campaign_report_emails_field(): void
    {
        $settings = get_option('dpemail_report_settings', []);
        $emails   = $settings['campaign_report_emails'] ?? '';
        ?>
        <textarea name="dpemail_report_settings[campaign_report_emails]"
                  rows="3" cols="50"
                  class="large-text"
                  placeholder="editor@example.com, manager@example.com"><?php echo esc_textarea($emails); ?></textarea>
        <p class="description"><?php esc_html_e('Comma-separated list of email addresses to receive the report.', 'dp-email-newsletter'); ?></p>
        <?php
    }

    public function render_campaign_report_delay_field(): void
    {
        $settings = get_option('dpemail_report_settings', []);
        $delay    = (int) ($settings['campaign_report_delay_hours'] ?? 24);
        $options  = [1 => '1 hour', 6 => '6 hours', 24 => '24 hours', 48 => '48 hours'];
        ?>
        <select name="dpemail_report_settings[campaign_report_delay_hours]">
            <?php foreach ($options as $hours => $label): ?>
                <option value="<?php echo $hours; ?>" <?php selected($delay, $hours); ?>><?php echo esc_html($label); ?></option>
            <?php endforeach; ?>
        </select>
        <p class="description"><?php esc_html_e('How long to wait after send completion before dispatching the report (allows time for opens and clicks to accumulate).', 'dp-email-newsletter'); ?></p>
        <?php
    }

    public function sanitize_report_settings(array $input): array
    {
        return [
            'campaign_report_enabled'      => !empty($input['campaign_report_enabled']) ? 1 : 0,
            'campaign_report_emails'       => sanitize_textarea_field($input['campaign_report_emails'] ?? ''),
            'campaign_report_delay_hours'  => \in_array((int) ($input['campaign_report_delay_hours'] ?? 24), [1, 6, 24, 48], true)
                                              ? (int) $input['campaign_report_delay_hours']
                                              : 24,
        ];
    }

    // -------------------------------------------------------------------------
    // Engagement Settings
    // -------------------------------------------------------------------------

    public function render_engagement_weights_field(): void
    {
        $s = EngagementSettings::get();
        $w = $s['weights'];
        $key = EngagementSettings::OPTION_KEY;

        $rows = [
            'human_open'     => __('Human open (is_bot = 0)', 'dp-email-newsletter'),
            'human_click'    => __('Human click (is_bot = 0)', 'dp-email-newsletter'),
            'bounce'         => __('Hard bounce', 'dp-email-newsletter'),
            'spam_complaint' => __('Spam complaint', 'dp-email-newsletter'),
            'unsubscribe'    => __('Unsubscribe', 'dp-email-newsletter'),
        ];

        echo '<table class="widefat striped" style="max-width:500px">';
        echo '<thead><tr><th>' . __('Event', 'dp-email-newsletter') . '</th><th style="width:120px">' . __('Points', 'dp-email-newsletter') . '</th></tr></thead><tbody>';
        foreach ($rows as $field => $label) {
            $val = isset($w[$field]) ? (int) $w[$field] : 0;
            echo '<tr><td>' . esc_html($label) . '</td><td>';
            echo '<input type="number" name="' . esc_attr("{$key}[weights][{$field}]") . '" value="' . esc_attr($val) . '" class="small-text" step="1" min="-100" max="100" />';
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    public function render_engagement_thresholds_field(): void
    {
        $s = EngagementSettings::get();
        $t = $s['thresholds'];
        $key = EngagementSettings::OPTION_KEY;

        $rows = [
            'high'   => __('High (≥)', 'dp-email-newsletter'),
            'medium' => __('Medium (≥)', 'dp-email-newsletter'),
            'low'    => __('Low (≥)', 'dp-email-newsletter'),
        ];

        echo '<table class="widefat striped" style="max-width:400px">';
        echo '<thead><tr><th>' . __('Tier', 'dp-email-newsletter') . '</th><th style="width:120px">' . __('Min score', 'dp-email-newsletter') . '</th></tr></thead><tbody>';
        foreach ($rows as $field => $label) {
            $val = isset($t[$field]) ? (int) $t[$field] : 0;
            echo '<tr><td>' . esc_html($label) . '</td><td>';
            echo '<input type="number" name="' . esc_attr("{$key}[thresholds][{$field}]") . '" value="' . esc_attr($val) . '" class="small-text" step="1" min="-100" max="1000" />';
            echo '</td></tr>';
        }
        echo '<tr><td>' . __('Poor (below Low)', 'dp-email-newsletter') . '</td><td><em>' . __('automatic', 'dp-email-newsletter') . '</em></td></tr>';
        echo '</tbody></table>';
    }

    public function render_engagement_bounds_field(): void
    {
        $s   = EngagementSettings::get();
        $b   = $s['bounds'];
        $key = EngagementSettings::OPTION_KEY;

        echo '<label>' . __('Floor', 'dp-email-newsletter') . ' ';
        echo '<input type="number" name="' . esc_attr("{$key}[bounds][floor]") . '" value="' . esc_attr((int) $b['floor']) . '" class="small-text" step="1" min="-1000" max="0" />';
        echo '</label>&nbsp;&nbsp;&nbsp;';
        echo '<label>' . __('Cap', 'dp-email-newsletter') . ' ';
        echo '<input type="number" name="' . esc_attr("{$key}[bounds][cap]") . '" value="' . esc_attr((int) $b['cap']) . '" class="small-text" step="1" min="1" max="10000" />';
        echo '</label>';
    }

    public function sanitize_engagement_settings($input): array
    {
        $defaults = EngagementSettings::defaults();
        $out      = $defaults;

        $weight_fields = array_keys($defaults['weights']);
        foreach ($weight_fields as $field) {
            if (isset($input['weights'][$field])) {
                $out['weights'][$field] = (int) $input['weights'][$field];
            }
        }

        foreach (['high', 'medium', 'low'] as $tier) {
            if (isset($input['thresholds'][$tier])) {
                $out['thresholds'][$tier] = (int) $input['thresholds'][$tier];
            }
        }

        if (isset($input['bounds']['floor'])) {
            $out['bounds']['floor'] = min(0, (int) $input['bounds']['floor']);
        }
        if (isset($input['bounds']['cap'])) {
            $out['bounds']['cap'] = max(1, (int) $input['bounds']['cap']);
        }

        return $out;
    }

    public function handle_recalculate_engagement(): void
    {
        check_ajax_referer('dpemail_recalculate_engagement', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied.', 'dp-email-newsletter'));
        }

        global $wpdb;

        $subscribers_table = TableResolver::get('subscribers');
        $events_table      = TableResolver::get('events');

        $w_open   = EngagementSettings::weight('human_open');
        $w_click  = EngagementSettings::weight('human_click');
        $w_bounce = EngagementSettings::weight('bounce');
        $floor    = EngagementSettings::floor();
        $cap      = EngagementSettings::cap();

        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$subscribers_table} s
                JOIN (
                    SELECT
                        recipient,
                        GREATEST(%d, LEAST(%d,
                            (SUM(CASE WHEN event_type = 'opened'  AND is_bot = 0 THEN 1 ELSE 0 END) * %d) +
                            (SUM(CASE WHEN event_type = 'clicked' AND is_bot = 0 THEN 1 ELSE 0 END) * %d) +
                            (SUM(CASE WHEN event_type = 'bounced'              THEN 1 ELSE 0 END) * %d)
                        )) AS new_score
                    FROM {$events_table}
                    GROUP BY recipient
                ) e ON e.recipient = s.email
                SET s.engagement_score = e.new_score",
                $floor,
                $cap,
                $w_open,
                $w_click,
                $w_bounce,
            ),
        );

        // Zero out subscribers with no event history
        $wpdb->query(
            "UPDATE {$subscribers_table} s
            LEFT JOIN (SELECT DISTINCT recipient FROM {$events_table}) e ON e.recipient = s.email
            SET s.engagement_score = 0
            WHERE e.recipient IS NULL AND s.engagement_score != 0",
        );

        wp_send_json_success([
            'message' => \sprintf(
                __('Done. %d subscriber scores updated from event history.', 'dp-email-newsletter'),
                (int) $updated,
            ),
        ]);
    }
}
