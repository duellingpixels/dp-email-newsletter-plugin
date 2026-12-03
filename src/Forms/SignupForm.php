<?php

declare(strict_types=1);

namespace DpemailWP\Forms;

use DpemailWP\Api\TurnstileVerifier;
use DpemailWP\Services\EmailServiceFactory;
use DpemailWP\Subscriber\Manager;
use DpemailWP\Utils\Logger;
use DpemailWP\Utils\MetaKeys;

class SignupForm
{
    private \DpemailWP\Utils\Logger $logger;
    private \DpemailWP\Subscriber\Manager $subscriber_manager;
    private \DpemailWP\Api\TurnstileVerifier $turnstile;

    // Form compliance settings for different regions
    private array $compliance_requirements = [
        'gdpr' => [
            'double_opt_in' => true,
            'explicit_consent' => true,
            'privacy_policy_required' => true,
            'data_processing_notice' => true,
            'right_to_withdraw' => true,
        ],
        'can_spam' => [
            'double_opt_in' => false,
            'explicit_consent' => false,
            'privacy_policy_required' => false,
            'physical_address_required' => true,
            'clear_sender_info' => true,
        ],
        'casl' => [ // Canada
            'double_opt_in' => true,
            'explicit_consent' => true,
            'privacy_policy_required' => true,
            'purpose_statement' => true,
        ],
        'spam_act' => [ // Australia
            'double_opt_in' => true,
            'explicit_consent' => true,
            'clear_sender_info' => true,
            'unsubscribe_required' => true,
        ],
    ];

    public function __construct()
    {
        $this->logger = new Logger();
        $this->subscriber_manager = new Manager();
        $this->turnstile = new TurnstileVerifier();

        // Register hooks
        add_action('init', $this->init(...));
        add_action('wp_ajax_dpemail_signup_form', $this->handle_form_submission(...));
        add_action('wp_ajax_nopriv_dpemail_signup_form', $this->handle_form_submission(...));
        add_action('wp_ajax_emailit_signup_form', $this->handle_form_submission(...));
        add_action('wp_ajax_nopriv_emailit_signup_form', $this->handle_form_submission(...));

        // Shortcode support — dpemail_* canonical, emailit_* legacy alias
        add_shortcode('dpemail_signup_form', $this->render_shortcode(...));
        add_shortcode('emailit_signup_form', $this->render_shortcode(...));

        // AJAX for double opt-in confirmation
        add_action('wp_ajax_dpemail_confirm_subscription', [$this, 'handle_confirmation']);
        add_action('wp_ajax_nopriv_dpemail_confirm_subscription', [$this, 'handle_confirmation']);

        // Add rewrite rules for confirmation links
        add_action('init', $this->add_rewrite_rules(...));
        add_action('template_redirect', $this->handle_confirmation_page(...));

        // Handle confirmation via query parameters
        add_action('init', $this->handle_confirmation_query(...));
    }

    public function init(): void
    {
        // Register Gutenberg block
        $this->register_block();

        // Enqueue assets
        add_action('wp_enqueue_scripts', $this->enqueue_frontend_assets(...));
        add_action('enqueue_block_editor_assets', $this->enqueue_editor_assets(...));

        // Late priority so it runs after every enqueue path for the handle
        // (wp_enqueue_scripts above AND the block-config 'style' registration).
        add_action('wp_enqueue_scripts', $this->maybe_dequeue_frontend_styles(...), 100);
    }

    /**
     * Optionally hand all signup-form styling to the theme.
     *
     * Frontend only: the editor stylesheet keeps the Gutenberg preview styled,
     * and the form's JS (validation/AJAX) is functional, not cosmetic, so it
     * stays. Deregistering (not just dequeuing) also stops the block's
     * registered 'style' handle from re-enqueuing at render time. The inline
     * --dpemail-* variables keep printing so theme CSS can opt in to the
     * block's Style panel values.
     */
    public function maybe_dequeue_frontend_styles(): void
    {
        $advanced = get_option('dpemail_advanced_options', []);
        if (empty($advanced['disable_signup_form_css'])) {
            return;
        }

        wp_dequeue_style('dpemail-signup-form');
        wp_deregister_style('dpemail-signup-form');
    }

    /**
     * Register the Gutenberg block
     */
    public function register_block(): void
    {
        if (!\function_exists('register_block_type')) {
            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('DpemailWP: register_block_type function not available');
            }
            return;
        }

        $this->logger->debug('Registering signup form block');

        // Build shared config — attributes defined once, reused for both registrations.
        $config = [
            'attributes' => [
                'showTitle' => [
                    'type' => 'boolean',
                    'default' => true,
                ],
                'title' => [
                    'type' => 'string',
                    'default' => __('Newsletter Signup', 'dp-email-newsletter'),
                ],
                'description' => [
                    'type' => 'string',
                    'default' => '',
                ],
                'buttonText' => [
                    'type' => 'string',
                    'default' => __('Subscribe', 'dp-email-newsletter'),
                ],
                'layout' => [
                    'type' => 'string',
                    'default' => 'stacked',
                ],
                'primaryColor' => [
                    'type' => 'string',
                    'default' => '#007cba',
                ],
                'showFirstName' => [
                    'type' => 'boolean',
                    'default' => true,
                ],
                'showLastName' => [
                    'type' => 'boolean',
                    'default' => true,
                ],
                'showPhone' => [
                    'type' => 'boolean',
                    'default' => false,
                ],
                'doubleOptIn' => [
                    'type' => 'boolean',
                    'default' => true,
                ],
                'enableUrlPrefill' => [
                    'type' => 'boolean',
                    'default' => false,
                ],
                'showDataProcessingNotice' => [
                    'type' => 'boolean',
                    'default' => true,
                ],
                'showWithdrawalNotice' => [
                    'type' => 'boolean',
                    'default' => true,
                ],
                'showPrivacyCheckbox' => [
                    'type' => 'boolean',
                    'default' => true,
                ],
            ],
            'render_callback' => $this->render_block(...),
            'editor_script' => 'dpemail-signup-form-editor',
            'editor_style' => 'dpemail-signup-form-editor',
            'style' => 'dpemail-signup-form',
        ];

        // Canonical block
        register_block_type('dpemail/signup-form', $config);

        // Legacy alias — existing <!-- wp:emailit/signup-form --> markup keeps
        // rendering and editing; hidden from the inserter so it can't be added anew.
        $legacy_config = $config;
        $legacy_config['supports'] = array_merge($legacy_config['supports'] ?? [], ['inserter' => false]); // @phpstan-ignore nullCoalesce.offset
        register_block_type('emailit/signup-form', $legacy_config);
    }

    /**
     * Render block callback
     */
    public function render_block($attributes)
    {

        // Ensure we have valid attributes
        if (!\is_array($attributes)) {
            $attributes = [];
        }

        // Apply defaults for missing attributes
        $attributes = wp_parse_args($attributes, [
            'showFirstName' => true,
            'showLastName' => true,
            'showPhone' => false,
            'doubleOptIn' => true,
            'title' => __('Newsletter Signup', 'dp-email-newsletter'),
            'buttonText' => __('Subscribe', 'dp-email-newsletter'),
            'layout' => 'stacked',
            'primaryColor' => '#007cba',
        ]);

        // Build fields array based on toggles in logical order
        $fields = [];

        if ($attributes['showFirstName']) {
            $fields[] = 'first_name';
        }
        if ($attributes['showLastName']) {
            $fields[] = 'last_name';
        }

        $fields[] = 'email'; // Email is always required

        if ($attributes['showPhone']) {
            $fields[] = 'phone';
        }

        $fields[] = 'privacy'; // Privacy is always required

        // Convert Gutenberg attributes to our format
        $settings = [
            'show_title' => $attributes['showTitle'] ?? true,
            'title' => $attributes['title'] ?? __('Newsletter Signup', 'dp-email-newsletter'),
            'description' => $attributes['description'] ?? '',
            'fields' => $fields,
            'required_fields' => ['email'],
            'layout' => $attributes['layout'] ?? 'stacked',
            'compliance' => $attributes['compliance'] ?? 'gdpr',
            'double_opt_in'     => $attributes['doubleOptIn']      ?? true,
            'button_text'       => $attributes['buttonText']        ?? __('Subscribe', 'dp-email-newsletter'),
            'enable_url_prefill'          => $attributes['enableUrlPrefill']          ?? false,
            'show_data_processing_notice' => $attributes['showDataProcessingNotice'] ?? true,
            'show_withdrawal_notice'      => $attributes['showWithdrawalNotice']      ?? true,
            'show_privacy_checkbox'       => $attributes['showPrivacyCheckbox']       ?? true,
            'success_message' => '',
            'confirmation_message' => '',
            'privacy_text' => '',
            'privacy_url' => get_privacy_policy_url(),
            'terms_url' => '',
            'tags' => '',
            'redirect_url' => '',
            'style' => [
                'primary_color' => $attributes['primaryColor'] ?? '#007cba',
                'background_color' => '#ffffff',
                'text_color' => '#333333',
                'border_color' => '#dddddd',
                'border_radius' => '4px',
                'border_width' => '1px',
                'padding' => '20px',
                'shadow' => '0 2px 10px rgba(0,0,0,0.1)',
                'font_size' => '16px',
                'field_spacing' => '15px',
            ],
            'class' => trim('wp-block-dpemail-signup-form ' . ($attributes['className'] ?? '')),
        ];

        return $this->render_form($settings);
    }

    /**
     * Enqueue editor assets
     */
    public function enqueue_editor_assets(): void
    {
        $script_path = plugin_dir_path(__DIR__) . '../blocks/signup-form/index-simple.js';
        $script_url = plugin_dir_url(__DIR__) . '../blocks/signup-form/index-simple.js';

        if (file_exists($script_path)) {
            wp_enqueue_script(
                'dpemail-signup-form-editor',
                $script_url,
                ['wp-blocks', 'wp-element', 'wp-editor', 'wp-components', 'wp-i18n'],
                filemtime($script_path),
                true,
            );
        }

        $editor_style_path = plugin_dir_path(__DIR__) . '../blocks/signup-form/editor.css';
        $editor_style_url = plugin_dir_url(__DIR__) . '../blocks/signup-form/editor.css';

        if (file_exists($editor_style_path)) {
            wp_enqueue_style(
                'dpemail-signup-form-editor',
                $editor_style_url,
                ['wp-edit-blocks'],
                filemtime($editor_style_path),
            );
        }

        $style_path = plugin_dir_path(__DIR__) . '../blocks/signup-form/style.css';
        $style_url = plugin_dir_url(__DIR__) . '../blocks/signup-form/style.css';

        if (file_exists($style_path)) {
            wp_enqueue_style(
                'dpemail-signup-form',
                $style_url,
                [],
                filemtime($style_path),
            );
        }
    }

    /**
     * Enqueue frontend assets
     */
    public function enqueue_frontend_assets(): void
    {
        // Always enqueue: the form can appear in widget areas, FSE template parts, or footer
        // blocks where $post->post_content doesn't contain the block, making has_block() checks
        // unreliable. The JS uses defer + footer placement so there is no render-blocking cost.
        $plugin_dir = plugin_dir_path(\dirname(__FILE__, 2));
        $plugin_url = plugin_dir_url(\dirname(__FILE__, 2));

        $js_path = $plugin_dir . 'assets/js/signup-form.js';
        $css_path = $plugin_dir . 'assets/css/signup-form.css';

        if (file_exists($js_path)) {
            wp_enqueue_script(
                'dpemail-signup-form',
                $plugin_url . 'assets/js/signup-form.js',
                ['jquery'],
                filemtime($js_path),
                ['strategy' => 'defer', 'in_footer' => true],
            );
        }

        if (file_exists($css_path)) {
            wp_enqueue_style(
                'dpemail-signup-form',
                $plugin_url . 'assets/css/signup-form.css',
                [],
                filemtime($css_path),
            );
        }

        // Localize script for AJAX with provider-aware data
        $selected_provider = EmailServiceFactory::get_selected_provider();
        $provider_options = EmailServiceFactory::get_provider_options();
        $provider_display_name = $provider_options[$selected_provider]['display_name'] ?? ucfirst($selected_provider);

        wp_localize_script('dpemail-signup-form', 'newsletterSignup', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('dpemail_signup_form'),
            'provider' => $selected_provider,
            'providerName' => $provider_display_name,
            'strings' => [
                'required_field' => __('This field is required', 'dp-email-newsletter'),
                'invalid_email' => __('Please enter a valid email address', 'dp-email-newsletter'),
                'invalid_phone' => __('Please enter a valid phone number', 'dp-email-newsletter'),
                'privacy_required' => __('You must accept the privacy policy to continue', 'dp-email-newsletter'),
                'success_message' => __('Thank you for subscribing!', 'dp-email-newsletter'),
                'confirmation_sent' => __('Please check your email to confirm your subscription', 'dp-email-newsletter'),
                'error_message' => __('An error occurred. Please try again.', 'dp-email-newsletter'),
                'already_subscribed' => __('This email address is already subscribed', 'dp-email-newsletter'),
            ],
        ]);
    }

    /**
     * Render shortcode
     */
    public function render_shortcode($atts)
    {

        // Ensure we have valid attributes
        if (!\is_array($atts)) {
            $atts = [];
        }

        $atts = shortcode_atts([
            'fields' => 'first_name,last_name,email,privacy',
            'layout' => 'stacked',
            'style' => 'default',
            'compliance' => 'gdpr',
            'list_id' => '',
            'tags' => '',
            'redirect_url' => '',
            'button_text' => __('Subscribe', 'dp-email-newsletter'),
            'title' => __('Newsletter Signup', 'dp-email-newsletter'),
            'description' => '',
            'privacy_text' => '',
            'class' => 'emailit-shortcode-form',
        ], $atts, 'emailit_signup_form');

        // Convert fields string to array
        if (\is_string($atts['fields'])) {
            $atts['fields'] = explode(',', $atts['fields']);
            $atts['fields'] = array_map('trim', $atts['fields']);
        }

        return $this->render_form($atts);
    }

    /**
     * Render signup form
     */
    public function render_form($settings = []): string|false
    {
        try {
            $default_settings = [
                'fields' => ['first_name', 'last_name', 'email', 'privacy'],
                'layout' => 'stacked',
                'compliance' => 'gdpr',
                'button_text' => __('Subscribe', 'dp-email-newsletter'),
                'show_title' => true,
                'title' => __('Newsletter Signup', 'dp-email-newsletter'),
                'description' => '',
                'privacy_text' => '',
                'privacy_url' => get_privacy_policy_url(),
                'terms_url' => '',
                'double_opt_in' => true,
                'required_fields' => ['email'],
                'success_message' => '',
                'confirmation_message' => '',
                'class' => '',
                'show_data_processing_notice' => true,
                'show_withdrawal_notice' => true,
                'show_privacy_checkbox' => true,
                'style' => [
                    'primary_color' => '#007cba',
                    'background_color' => '#ffffff',
                    'text_color' => '#333333',
                    'border_color' => '#dddddd',
                    'border_radius' => '4px',
                    'border_width' => '1px',
                    'padding' => '20px',
                    'shadow' => '0 2px 10px rgba(0,0,0,0.1)',
                    'font_size' => '16px',
                    'field_spacing' => '15px',
                ],
            ];

            $settings = wp_parse_args($settings, $default_settings);

            // Convert string fields to array if needed
            if (\is_string($settings['fields'])) {
                $settings['fields'] = explode(',', $settings['fields']);
            }

            // Track form view with WP-Tao
            $this->track_form_view($settings);

            // Get compliance requirements
            $compliance = $this->get_compliance_settings($settings['compliance']);

            $uniq = uniqid();
            $form_id = 'dpemail-signup-' . $uniq;            // canonical id
            $legacy_id_class = 'emailit-signup-' . $uniq;    // legacy token preserved as a class

            ob_start();
            ?>
        <div class="<?php echo esc_attr($this->cls('signup-form-wrapper')); ?> <?php echo esc_attr($settings['class']); ?>"
             data-layout="<?php echo esc_attr($settings['layout']); ?>"
             data-compliance="<?php echo esc_attr($settings['compliance']); ?>"
             <?php if (!empty($settings['enable_url_prefill'])) {
                 echo 'data-url-prefill="1"';
             } ?>>


            <?php if (($settings['show_title'] ?? true) && !empty($settings['title'])): ?>
                <h3 class="<?php echo esc_attr($this->cls('form-title')); ?>"><?php echo esc_html($settings['title']); ?></h3>
            <?php endif; ?>

            <?php if (!empty($settings['description'])): ?>
                <p class="<?php echo esc_attr($this->cls('form-description')); ?>"><?php echo wp_kses_post($settings['description']); ?></p>
            <?php endif; ?>

            <form id="<?php echo esc_attr($form_id); ?>"
                  class="<?php echo esc_attr($this->cls('signup-form', 'layout-' . $settings['layout']) . ' ' . $legacy_id_class); ?>"
                  method="post"
                  data-settings="<?php echo esc_attr(wp_json_encode(array_diff_key($settings, ['style' => null]))); ?>">

                <?php wp_nonce_field('dpemail_signup_form', 'dpemail_signup_nonce'); ?>
                <input type="hidden" name="dpemail_signup_config" value="<?php echo esc_attr(self::sign_config($settings)); ?>">

                <div class="<?php echo esc_attr($this->cls('form-fields')); ?>">
                    <?php $this->render_form_fields($settings['fields'], $settings, $compliance); ?>
                </div>

                <?php if (!empty($compliance['data_processing_notice']) && ($settings['show_data_processing_notice'] ?? true)): ?>
                    <div class="<?php echo esc_attr($this->cls('data-notice')); ?>">
                        <p class="<?php echo esc_attr($this->cls('legal-text')); ?>">
                            <?php echo wp_kses_post($this->get_data_processing_notice($settings)); ?>
                        </p>
                    </div>
                <?php endif; ?>

                <?php if ($this->turnstile->is_configured()): ?>
                    <div class="<?php echo esc_attr($this->cls('turnstile-container')); ?>">
                        <?php echo $this->turnstile->render_widget(['theme' => 'light']); ?>
                    </div>
                <?php endif; ?>

                <div class="<?php echo esc_attr($this->cls('form-actions')); ?>">
                    <button type="submit" class="<?php echo esc_attr($this->cls('submit-btn')); ?>">
                        <span class="<?php echo esc_attr($this->cls('btn-text')); ?>"><?php echo esc_html($settings['button_text']); ?></span>
                        <span class="<?php echo esc_attr($this->cls('btn-loading')); ?>" style="display: none;">
                            <span class="<?php echo esc_attr($this->cls('spinner')); ?>"></span>
                            <?php _e('Please wait...', 'dp-email-newsletter'); ?>
                        </span>
                    </button>
                </div>

                <div class="<?php echo esc_attr($this->cls('form-messages')); ?>"></div>

                <?php if (!empty($compliance['right_to_withdraw']) && ($settings['show_withdrawal_notice'] ?? true)): ?>
                    <p class="<?php echo esc_attr($this->cls('withdrawal-notice')); ?>">
                        <?php _e('You can unsubscribe at any time by clicking the link in our emails.', 'dp-email-newsletter'); ?>
                    </p>
                <?php endif; ?>

            </form>

            <?php $this->render_inline_styles($settings['style'], $form_id); ?>
        </div>
        <?php

            return ob_get_clean();
        } catch (\Exception $e) {
            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('DpemailWP: Error rendering form: ' . $e->getMessage());
            }
            return '<div class="' . esc_attr($this->cls('form-error')) . '"><p>' . __('Error loading signup form. Please try again later.', 'dp-email-newsletter') . '</p></div>';
        }
    }

    /**
     * Render form fields
     */
    private function render_form_fields($fields, $settings, array $compliance): void
    {
        $available_fields = [
            'first_name' => [
                'label' => __('First Name', 'dp-email-newsletter'),
                'type' => 'text',
                'required' => false,
                'placeholder' => __('Enter your first name', 'dp-email-newsletter'),
            ],
            'last_name' => [
                'label' => __('Last Name', 'dp-email-newsletter'),
                'type' => 'text',
                'required' => false,
                'placeholder' => __('Enter your last name', 'dp-email-newsletter'),
            ],
            'email' => [
                'label' => __('Email Address', 'dp-email-newsletter'),
                'type' => 'email',
                'required' => true,
                'placeholder' => __('Enter your email address', 'dp-email-newsletter'),
            ],
            'phone' => [
                'label' => __('Phone Number', 'dp-email-newsletter'),
                'type' => 'tel',
                'required' => false,
                'placeholder' => __('Enter your phone number', 'dp-email-newsletter'),
            ],
        ];

        foreach ($fields as $field_name) {
            if (isset($available_fields[$field_name])) {
                $field = $available_fields[$field_name];
                $this->render_field($field_name, $field, $settings);
            }
        }

        // Privacy policy field (required for GDPR, but can be disabled via block settings)
        if (($settings['show_privacy_checkbox'] ?? true) && (\in_array('privacy', $fields, true) || !empty($compliance['privacy_policy_required']))) {
            $this->render_privacy_field($settings, $compliance);
        }

        // Terms and conditions field
        if (\in_array('terms', $fields, true) && !empty($settings['terms_url'])) {
            $this->render_terms_field($settings);
        }
    }

    /**
     * Render individual field
     */
    private function render_field(string $field_name, array $field, $settings): void
    {
        $required = $field['required'] || \in_array($field_name, $settings['required_fields'] ?? [], true);
        ?>
        <div class="<?php echo esc_attr($this->cls('field-group', 'field-' . $field_name)); ?>">
            <label for="dpemail_<?php echo esc_attr($field_name); ?>" class="<?php echo esc_attr($this->cls('field-label')); ?>">
                <?php echo esc_html($field['label']); ?>
                <?php if ($required): ?>
                    <span class="<?php echo esc_attr($this->cls('required')); ?>">*</span>
                <?php endif; ?>
            </label>
            <input type="<?php echo esc_attr($field['type']); ?>"
                   id="dpemail_<?php echo esc_attr($field_name); ?>"
                   name="<?php echo esc_attr($field_name); ?>"
                   class="<?php echo esc_attr($this->cls('field-input')); ?>"
                   placeholder="<?php echo esc_attr($field['placeholder']); ?>"
                   <?php echo $required ? 'required' : ''; ?>
                   autocomplete="<?php echo esc_attr($this->get_autocomplete($field_name)); ?>" />
            <div class="<?php echo esc_attr($this->cls('field-error')); ?>"></div>
        </div>
        <?php
    }

    /**
     * Render privacy policy field
     */
    private function render_privacy_field($settings, array $compliance): void
    {
        $privacy_url = $settings['privacy_url'] ?? get_privacy_policy_url();
        $privacy_text = $settings['privacy_text'] ?? $this->get_default_privacy_text($privacy_url, $compliance);
        ?>
        <div class="<?php echo esc_attr($this->cls('field-group', 'field-privacy')); ?>">
            <label class="<?php echo esc_attr($this->cls('checkbox-label')); ?>">
                <input type="checkbox"
                       id="dpemail_privacy"
                       name="privacy_consent"
                       value="1"
                       class="<?php echo esc_attr($this->cls('checkbox-input')); ?>"
                       required />
                <span class="<?php echo esc_attr($this->cls('checkbox-text')); ?>">
                    <?php echo wp_kses_post($privacy_text); ?>
                    <span class="<?php echo esc_attr($this->cls('required')); ?>">*</span>
                </span>
            </label>
            <div class="<?php echo esc_attr($this->cls('field-error')); ?>"></div>
        </div>
        <?php
    }

    /**
     * Render terms and conditions field
     */
    private function render_terms_field(array $settings): void
    {
        $terms_url = $settings['terms_url'];
        ?>
        <div class="<?php echo esc_attr($this->cls('field-group', 'field-terms')); ?>">
            <label class="<?php echo esc_attr($this->cls('checkbox-label')); ?>">
                <input type="checkbox"
                       id="dpemail_terms"
                       name="terms_consent"
                       value="1"
                       class="<?php echo esc_attr($this->cls('checkbox-input')); ?>"
                       required />
                <span class="<?php echo esc_attr($this->cls('checkbox-text')); ?>">
                    <?php printf(
                        __('I agree to the <a href="%s" target="_blank" rel="noopener">Terms and Conditions</a>', 'dp-email-newsletter'),
                        esc_url($terms_url),
                    ); ?>
                    <span class="<?php echo esc_attr($this->cls('required')); ?>">*</span>
                </span>
            </label>
            <div class="<?php echo esc_attr($this->cls('field-error')); ?>"></div>
        </div>
        <?php
    }

    /**
     * Get autocomplete attributes for fields
     */
    private function get_autocomplete(string $field_name): string
    {
        $autocomplete_map = [
            'first_name' => 'given-name',
            'last_name' => 'family-name',
            'email' => 'email',
            'phone' => 'tel',
        ];

        return $autocomplete_map[$field_name] ?? 'off';
    }

    /**
     * Get compliance settings for region
     */
    private function get_compliance_settings($region)
    {
        return $this->compliance_requirements[$region] ?? $this->compliance_requirements['gdpr'];
    }

    /**
     * Get default privacy text
     */
    private function get_default_privacy_text($privacy_url, array $compliance)
    {
        if (!empty($compliance['explicit_consent'])) {
            $text = __('I consent to receive marketing emails and understand that I can unsubscribe at any time.', 'dp-email-newsletter');
        } else {
            $text = __('I agree to receive marketing emails.', 'dp-email-newsletter');
        }

        if ($privacy_url) {
            $text .= ' ' . \sprintf(
                __('View our <a href="%s" target="_blank" rel="noopener">Privacy Policy</a>.', 'dp-email-newsletter'),
                esc_url($privacy_url),
            );
        }

        return $text;
    }

    /**
     * Get data processing notice
     */
    private function get_data_processing_notice($settings)
    {
        $notice = __('Your personal data will be used to support your experience throughout this website, to manage access to your account, and for other purposes described in our privacy policy.', 'dp-email-newsletter');

        if (!empty($settings['privacy_url'])) {
            $notice .= ' ' . \sprintf(
                __('<a href="%s" target="_blank" rel="noopener">Learn more about how we use your data</a>.', 'dp-email-newsletter'),
                esc_url($settings['privacy_url']),
            );
        }

        return $notice;
    }

    /**
     * Emit dual-convention class names: "emailit-foo dpemail-foo".
     * Legacy first — existing theme CSS targeting .emailit-* keeps matching;
     * the plugin stylesheet targets .dpemail-* (which finally matches too).
     */
    private function cls(string ...$names): string
    {
        $out = [];
        foreach ($names as $name) {
            $out[] = "emailit-{$name} dpemail-{$name}";
        }
        return implode(' ', $out);
    }

    /**
     * Render inline styles for form customization
     */
    private function render_inline_styles($style, string $form_id): void
    {
        // Ensure we have a valid style array
        if (!\is_array($style)) {
            // Use default styles if string passed
            $style = [
                'primary_color' => '#007cba',
                'background_color' => '#ffffff',
                'text_color' => '#333333',
                'border_color' => '#dddddd',
                'border_radius' => '4px',
                'border_width' => '1px',
                'padding' => '20px',
                'shadow' => '0 2px 10px rgba(0,0,0,0.1)',
                'font_size' => '16px',
                'field_spacing' => '15px',
            ];
        }

        // Set defaults for any missing keys
        $defaults = [
            'primary_color' => '#007cba',
            'background_color' => '#ffffff',
            'text_color' => '#333333',
            'border_color' => '#dddddd',
            'border_radius' => '4px',
            'border_width' => '1px',
            'padding' => '20px',
            'shadow' => '0 2px 10px rgba(0,0,0,0.1)',
            'font_size' => '16px',
            'field_spacing' => '15px',
        ];

        $style = wp_parse_args($style, $defaults);
        ?>
        <style>
        #<?php echo esc_attr($form_id); ?> {
            --dpemail-primary-color: <?php echo esc_attr($style['primary_color']); ?>;
            --dpemail-background-color: <?php echo esc_attr($style['background_color']); ?>;
            --dpemail-text-color: <?php echo esc_attr($style['text_color']); ?>;
            --dpemail-border-color: <?php echo esc_attr($style['border_color']); ?>;
            --dpemail-border-radius: <?php echo esc_attr($style['border_radius']); ?>;
            --dpemail-border-width: <?php echo esc_attr($style['border_width']); ?>;
            --dpemail-padding: <?php echo esc_attr($style['padding']); ?>;
            --dpemail-shadow: <?php echo esc_attr($style['shadow']); ?>;
            --dpemail-font-size: <?php echo esc_attr($style['font_size']); ?>;
            --dpemail-field-spacing: <?php echo esc_attr($style['field_spacing']); ?>;
        }
        </style>
        <?php
    }

    /**
     * The settings the submission handler acts on, taken from what the site owner saved
     * for this form (block attributes or shortcode attributes).
     *
     * @param array<string,mixed> $settings Settings as passed to render_form().
     * @return array<string,mixed>
     */
    public static function server_config(array $settings): array
    {
        return [
            'double_opt_in'         => !\array_key_exists('double_opt_in', $settings) || !empty($settings['double_opt_in']),
            'tags'                  => (string) ($settings['tags'] ?? ''),
            'success_message'       => (string) ($settings['success_message'] ?? ''),
            'confirmation_message'  => (string) ($settings['confirmation_message'] ?? ''),
            'redirect_url'          => (string) ($settings['redirect_url'] ?? ''),
            'compliance'            => (string) ($settings['compliance'] ?? 'gdpr'),
            'show_privacy_checkbox' => !\array_key_exists('show_privacy_checkbox', $settings) || !empty($settings['show_privacy_checkbox']),
        ];
    }

    /**
     * Signed copy of server_config() for the hidden dpemail_signup_config field.
     *
     * @param array<string,mixed> $settings
     */
    public static function sign_config(array $settings): string
    {
        return SignedConfig::pack('signup', self::server_config($settings));
    }

    /**
     * Read the signed config back from a submission. Null means the token is missing or
     * was changed, and the submission must be refused.
     *
     * @return array<string,mixed>|null
     */
    public static function verify_config(string $token): ?array
    {
        $config = SignedConfig::unpack('signup', $token);

        return $config === null ? null : self::server_config($config);
    }

    /**
     * Does this signup have to be confirmed by email before the address becomes active?
     *
     * Yes when the form uses double opt-in. Also yes, whatever the form says, when the
     * address is already on file with a status other than pending or lead (unsubscribed,
     * bounced and so on): only the owner of the address can bring it back.
     *
     * @param string|null $existing_status Status of the existing subscriber row, null if none.
     */
    public static function requires_confirmation(bool $double_opt_in, ?string $existing_status): bool
    {
        return $double_opt_in || self::keeps_existing_status($existing_status);
    }

    /**
     * True when an existing subscriber row must be left as it is until the address is confirmed.
     */
    public static function keeps_existing_status(?string $existing_status): bool
    {
        return $existing_status !== null && !\in_array($existing_status, ['', 'pending', 'lead'], true);
    }

    /**
     * Handle form submission
     */
    public function handle_form_submission(): void
    {
        // Verify nonce
        $nonce_value = isset($_POST['dpemail_signup_nonce'])
            ? sanitize_text_field(wp_unslash($_POST['dpemail_signup_nonce']))
            : (isset($_POST['emailit_signup_nonce']) ? sanitize_text_field(wp_unslash($_POST['emailit_signup_nonce'])) : '');
        if (!wp_verify_nonce($nonce_value, 'dpemail_signup_form') && !wp_verify_nonce($nonce_value, 'emailit_signup_form')) {
            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('DpemailWP: Nonce verification failed');
            }
            wp_send_json_error(__('Security check failed', 'dp-email-newsletter'));
        }

        // Per-IP rate limit (see RateLimiter; adjust with the dpemail_form_rate_limit filter)
        if (!RateLimiter::allow('signup')) {
            wp_send_json_error(RateLimiter::message());
        }

        // Verify Turnstile token if configured
        if ($this->turnstile->is_configured()) {
            $turnstile_token = isset($_POST['cf-turnstile-response']) ? sanitize_text_field(wp_unslash($_POST['cf-turnstile-response'])) : '';
            $remote_ip = $this->get_client_ip();

            if (empty($turnstile_token)) {
                if (\defined('WP_DEBUG') && WP_DEBUG) {
                    error_log('DpemailWP: Turnstile token missing');
                }
                wp_send_json_error(__('Captcha verification required. Please try again.', 'dp-email-newsletter'));
            }

            $verification = $this->turnstile->verify_token($turnstile_token, $remote_ip);

            if (!$verification['success']) {
                if (\defined('WP_DEBUG') && WP_DEBUG) {
                    $error_codes = implode(', ', $verification['error_codes']);
                    error_log('DpemailWP: Turnstile verification failed: ' . $error_codes);
                }
                wp_send_json_error(__('Captcha verification failed. Please try again.', 'dp-email-newsletter'));
            }
        }

        // Sanitize input
        $data = $this->sanitize_form_data($_POST);

        // Form settings come from the signed copy printed with the form (see sign_config()),
        // which holds what the site owner saved. The request's editable `settings` field is
        // ignored, so a visitor cannot switch off confirmation or choose tags.
        $config_token = isset($_POST['dpemail_signup_config']) ? sanitize_text_field(wp_unslash((string) $_POST['dpemail_signup_config'])) : '';
        $settings = self::verify_config($config_token);
        if ($settings === null) {
            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('DpemailWP: SignupForm config signature missing or invalid');
            }
            wp_send_json_error(__('Invalid form configuration. Please refresh the page and try again.', 'dp-email-newsletter'));
        }

        $validation = $this->validate_form_data($data, $settings);

        if (!$validation['valid']) {
            wp_send_json_error($validation['errors']);
        }

        // Check if email already exists
        try {
            $existing_subscriber = $this->subscriber_manager->get_subscriber_by_email($data['email']);
        } catch (\Exception $e) {
            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('DpemailWP: Error checking existing subscriber: ' . $e->getMessage());
            }
            wp_send_json_error(__('Database error occurred. Please try again.', 'dp-email-newsletter'));
        }

        if ($existing_subscriber && $existing_subscriber->status === 'active') {
            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('DpemailWP: Email already subscribed');
            }
            wp_send_json_error(__('This email address is already subscribed to our newsletter.', 'dp-email-newsletter'));
        }

        $compliance_region = $settings['compliance'] ?? 'gdpr';
        $compliance = $this->get_compliance_settings($compliance_region);

        $existing_status    = $existing_subscriber ? (string) ($existing_subscriber->status ?? '') : null;
        $needs_confirmation = self::requires_confirmation($settings['double_opt_in'], $existing_status);

        // An address that is on file as unsubscribed (or bounced and so on) keeps its record
        // exactly as it is. It only gets a confirmation email, and the confirmation link is
        // what makes it active again.
        if ($existing_subscriber && self::keeps_existing_status($existing_status)) {
            $this->send_confirmation_email($existing_subscriber->id, $data);

            wp_send_json_success([
                'message' => empty($settings['confirmation_message'])
                    ? __('Thank you for signing up! Please check your email to confirm your subscription.', 'dp-email-newsletter')
                    : $settings['confirmation_message'],
                'type' => 'confirmation_required',
            ]);
        }

        try {
            // Create or update subscriber
            $subscriber_data = [
                'email' => $data['email'],
                'first_name' => $data['first_name'] ?? '',
                'last_name' => $data['last_name'] ?? '',
                'phone' => $data['phone'] ?? '',
                'status' => $needs_confirmation ? 'pending' : 'active',
                'source' => 'signup_form',
                'ip_address' => $this->get_client_ip(),
                'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_USER_AGENT'])) : '',
                'consent_date' => current_time('mysql'),
                'consent_method' => 'form_submission',
                'privacy_consent' => !empty($data['privacy_consent']),
                'terms_consent' => !empty($data['terms_consent']),
            ];

            if ($existing_subscriber) {
                // Update existing subscriber
                $result = $this->subscriber_manager->update_subscriber($existing_subscriber->id, $subscriber_data);
                $subscriber_id = $existing_subscriber->id;
                if (\defined('WP_DEBUG') && WP_DEBUG) {
                    error_log('DpemailWP: Update result: ' . ($result ? 'success' : 'failed'));
                }
            } else {
                // Create new subscriber using create_or_update_subscriber
                $subscriber_id = $this->subscriber_manager->create_or_update_subscriber($data['email'], $subscriber_data);
                $result = $subscriber_id !== false;
                if (\defined('WP_DEBUG') && WP_DEBUG) {
                    error_log('DpemailWP: Create result - Subscriber ID: ' . $subscriber_id . ', Success: ' . ($result ? 'yes' : 'no'));
                }
            }

            if (!$result) {
                if (\defined('WP_DEBUG') && WP_DEBUG) {
                    error_log('DpemailWP: Failed to save subscriber data');
                }
                throw new \Exception(__('Failed to save subscriber data', 'dp-email-newsletter'));
            }

            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('DpemailWP: Subscriber saved successfully. ID: ' . $subscriber_id);
            }

            // Track form submission with WP-Tao
            $this->track_form_submission($data, $subscriber_id, $needs_confirmation);

            // Add tags if specified (TODO: implement add_subscriber_tag method)
            if (!empty($settings['tags'])) {
                $tags = array_map('trim', explode(',', (string) $settings['tags']));
                foreach ($tags as $tag_name) {
                    // For now, store tags as meta data until add_subscriber_tag method is implemented
                    if (method_exists($this->subscriber_manager, 'add_subscriber_tag')) {
                        $this->subscriber_manager->add_subscriber_tag($subscriber_id, $tag_name);
                    } elseif (method_exists($this->subscriber_manager, 'update_subscriber_meta')) {
                        // Store as metadata as fallback
                        $this->subscriber_manager->update_subscriber_meta($subscriber_id, 'signup_tags', $settings['tags']);
                    }
                }
            }

            // Handle double opt-in
            if ($needs_confirmation) {
                $this->send_confirmation_email($subscriber_id, $data);

                $confirmation_message = empty($settings['confirmation_message'])
                    ? __('Thank you for signing up! Please check your email to confirm your subscription.', 'dp-email-newsletter')
                    : $settings['confirmation_message'];

                wp_send_json_success([
                    'message' => $confirmation_message,
                    'type' => 'confirmation_required',
                ]);
            } else {
                // Single opt-in - immediately active
                $success_message = empty($settings['success_message'])
                    ? __('Thank you for subscribing! You are now signed up for our newsletter.', 'dp-email-newsletter')
                    : $settings['success_message'];

                $raw_redirect = esc_url_raw($settings['redirect_url'] ?? '');
                $safe_redirect = $raw_redirect ? wp_validate_redirect($raw_redirect, '') : '';

                wp_send_json_success([
                    'message' => $success_message,
                    'type' => 'subscribed',
                    'redirect_url' => $safe_redirect,
                ]);
            }

        } catch (\Exception $e) {
            $this->logger->error('Signup form submission failed', [
                'error' => $e->getMessage(),
                'email' => $data['email'],
                'ip' => $this->get_client_ip(),
            ]);

            wp_send_json_error(__('An error occurred while processing your subscription. Please try again.', 'dp-email-newsletter'));
        }
    }

    /**
     * Sanitize form data
     */
    private function sanitize_form_data(array $data): array
    {
        return [
            'first_name' => sanitize_text_field($data['first_name'] ?? ''),
            'last_name' => sanitize_text_field($data['last_name'] ?? ''),
            'email' => sanitize_email($data['email'] ?? ''),
            'phone' => sanitize_text_field($data['phone'] ?? ''),
            'privacy_consent' => !empty($data['privacy_consent']),
            'terms_consent' => !empty($data['terms_consent']),
        ];
    }

    /**
     * Validate form data
     */
    private function validate_form_data($data, array $settings = []): array
    {
        $errors = [];

        // Email validation
        if (empty($data['email'])) {
            $errors['email'] = __('Email address is required', 'dp-email-newsletter');
        } elseif (!is_email($data['email'])) {
            $errors['email'] = __('Please enter a valid email address', 'dp-email-newsletter');
        }

        // Phone validation (if provided)
        if (!empty($data['phone']) && !$this->validate_phone($data['phone'])) {
            $errors['phone'] = __('Please enter a valid phone number', 'dp-email-newsletter');
        }

        // Privacy consent validation (skipped when privacy checkbox is hidden)
        if (($settings['show_privacy_checkbox'] ?? true) && !$data['privacy_consent']) {
            $errors['privacy_consent'] = __('You must accept the privacy policy to continue', 'dp-email-newsletter');
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
        ];
    }

    /**
     * Validate phone number
     */
    private function validate_phone($phone): int|false
    {
        // Basic phone validation - numbers, spaces, dashes, parentheses, plus
        return preg_match('/^[\+]?[0-9\s\-\(\)]{7,20}$/', (string) $phone);
    }

    /**
     * Send confirmation email for double opt-in
     */
    private function send_confirmation_email($subscriber_id, array $data): void
    {
        $confirmation_token = wp_generate_password(32, false);

        // Store confirmation token
        $update_result = $this->subscriber_manager->update_subscriber($subscriber_id, [
            'confirmation_token' => $confirmation_token,
        ]);
        if (\defined('WP_DEBUG') && WP_DEBUG) {
            error_log('DpemailWP: Token update result: ' . ($update_result ? 'success' : 'failed'));
        }

        // Newly generated links use the canonical dpemail_confirm action.
        // The handler also accepts the legacy emailit_confirm value so links in
        // already-sent emails keep working.
        $confirmation_url = add_query_arg([
            'action' => 'dpemail_confirm',
            'token' => $confirmation_token,
            'email' => rawurlencode((string) $data['email']),
        ], home_url());

        // Get plugin email settings
        $plugin_settings = get_option('dpemail_wp_settings', []);
        $from_name = $plugin_settings['default_from_name'] ?? get_bloginfo('name');
        $from_email = $plugin_settings['default_from_email'] ?? get_option('admin_email');

        $subject = \sprintf(__('Please confirm your subscription to %s', 'dp-email-newsletter'), $from_name);

        $first_name = !empty($data['first_name']) ? $data['first_name'] : __('Subscriber', 'dp-email-newsletter');

        $message = $this->load_email_template('signup-confirmation', [
            'header'           => $this->build_transactional_header(),
            'footer'           => $this->build_transactional_footer(),
            'title'            => esc_html(\sprintf(__('Confirm your subscription to %s', 'dp-email-newsletter'), $from_name)),
            'first_name'       => esc_html($first_name),
            'confirmation_url' => esc_url($confirmation_url),
            'button_text'      => esc_html(__('Confirm My Subscription', 'dp-email-newsletter')),
        ]);

        // Set proper headers with plugin email settings
        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            \sprintf('From: %s <%s>', $from_name, $from_email),
            \sprintf('Reply-To: %s <%s>', $from_name, $from_email),
        ];

        $email_sent = wp_mail($data['email'], $subject, $message, $headers);

        if ($email_sent) {
            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('DpemailWP: Confirmation email sent successfully');
            }
            $this->logger->info('Confirmation email sent', [
                'subscriber_id' => $subscriber_id,
                'from_name' => $from_name,
                'from_email' => $from_email,
            ]);
        } else {
            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('DpemailWP: Failed to send confirmation email');
            }
            $this->logger->error('Failed to send confirmation email', [
                'subscriber_id' => $subscriber_id,
                'email' => $data['email'],
                'from_name' => $from_name,
                'from_email' => $from_email,
            ]);
        }
    }

    private function build_transactional_header(): string
    {
        return \DpemailWP\Utils\EmailTemplate::transactional_header();
    }

    private function build_transactional_footer(): string
    {
        return \DpemailWP\Utils\EmailTemplate::transactional_footer();
    }

    /**
     * Load an email template with theme-override support.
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
            get_stylesheet_directory() . '/dp-email-newsletter/emails/' . $filename,
            get_template_directory() . '/dp-email-newsletter/emails/' . $filename,
            DPEMAIL_WP_PATH . 'templates/emails/' . $filename,
        ];

        $html = '';
        foreach ($paths as $path) {
            if (file_exists($path)) {
                $html = (string) file_get_contents($path);
                break;
            }
        }

        if ($html === '') {
            return '';
        }

        $search  = array_map(fn($k) => '{{' . $k . '}}', array_keys($vars));
        $replace = array_values($vars);

        return str_replace($search, $replace, $html);
    }

    /**
     * Add rewrite rules for confirmation pages
     */
    public function add_rewrite_rules(): void
    {
        add_rewrite_rule(
            '^emailit/confirm/([^/]+)/([^/]+)/?$',
            'index.php?dpemail_action=confirm&token=$matches[1]&email=$matches[2]',
            'top',
        );
        add_rewrite_rule(
            '^emailit/unsubscribe/([^/]+)/([^/]+)/?$',
            'index.php?dpemail_action=unsubscribe&token=$matches[1]&email=$matches[2]',
            'top',
        );

        add_rewrite_tag('%dpemail_action%', '([^&]+)');
        add_rewrite_tag('%token%', '([^&]+)');
        add_rewrite_tag('%email%', '([^&]+)');
    }

    /**
     * AJAX handler for double opt-in confirmation (wp_ajax_dpemail_confirm_subscription).
     */
    public function handle_confirmation(): void
    {
        global $wpdb;

        if (!check_ajax_referer('dpemail_confirm_subscription', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed.', 'dp-email-newsletter')], 403);
        }

        if (isset($_POST['token'])) {
            $token_source = sanitize_text_field(wp_unslash($_POST['token']));
        } elseif (isset($_GET['token'])) {
            $token_source = sanitize_text_field(wp_unslash($_GET['token']));
        } else {
            $token_source = '';
        }

        if (isset($_POST['email'])) {
            $email_source = sanitize_text_field(wp_unslash($_POST['email']));
        } elseif (isset($_GET['email'])) {
            $email_source = sanitize_text_field(wp_unslash($_GET['email']));
        } else {
            $email_source = '';
        }

        $token = $token_source;
        $email = sanitize_email(rawurldecode($email_source));

        if (empty($token) || empty($email)) {
            wp_send_json_error(['message' => __('Invalid confirmation link.', 'dp-email-newsletter')]);
        }

        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');

        $subscriber = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $subscribers_table WHERE email = %s AND confirmation_token = %s AND status = 'pending'",
            $email,
            $token,
        ));

        if (!$subscriber) {
            wp_send_json_error(['message' => __('Invalid or expired confirmation link.', 'dp-email-newsletter')]);
        }

        $result = $this->subscriber_manager->update_subscriber($subscriber->id, [
            'status'             => 'active',
            'confirmed_at'       => current_time('mysql'),
            'confirmation_token' => null,
        ]);

        if ($result) {
            $this->logger->info('Subscription confirmed via AJAX', ['subscriber_id' => $subscriber->id]);
            $this->track_confirmation($subscriber);
            wp_send_json_success(['message' => __('Your subscription has been confirmed! Thank you for joining our newsletter.', 'dp-email-newsletter')]);
        } else {
            wp_send_json_error(['message' => __('An error occurred while confirming your subscription.', 'dp-email-newsletter')]);
        }
    }

    /**
     * Handle confirmation via query parameters
     */
    public function handle_confirmation_query(): void
    {
        $query_action = isset($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : '';

        // Check if this is a confirmation request.
        // dpemail_confirm is canonical for new links; emailit_confirm is the
        // legacy value still present in already-sent emails.
        if ($query_action === 'dpemail_confirm' || $query_action === 'emailit_confirm') {
            $token_param = isset($_GET['token']) ? sanitize_text_field(wp_unslash($_GET['token'])) : '';
            $email_param = isset($_GET['email']) ? sanitize_text_field(wp_unslash($_GET['email'])) : '';
            $token = $token_param;
            $email = sanitize_email(rawurldecode($email_param));

            if (empty($token) || empty($email)) {
                if (\defined('WP_DEBUG') && WP_DEBUG) {
                    error_log('DpemailWP: Invalid confirmation parameters');
                }
                $this->show_confirmation_result(false, __('Invalid confirmation link', 'dp-email-newsletter'));
                return;
            }

            $this->process_confirmation($token, $email);
            return;
        }

        // Check if this is an unsubscribe request via query action.
        // dpemail_unsubscribe is canonical for new links; emailit_unsubscribe is
        // the legacy value still present in already-sent emails.
        if ($query_action === 'dpemail_unsubscribe' || $query_action === 'emailit_unsubscribe') {
            $token_param = isset($_GET['token']) ? sanitize_text_field(wp_unslash($_GET['token'])) : '';
            $email_param = isset($_GET['email']) ? sanitize_text_field(wp_unslash($_GET['email'])) : '';
            $token = $token_param;
            $email = sanitize_email(rawurldecode($email_param));

            if (empty($token) || empty($email)) {
                $this->show_unsubscribe_result(false, __('Invalid unsubscribe link', 'dp-email-newsletter'));
                return;
            }

            $this->process_unsubscribe($token, $email);
        }
    }

    /**
     * Handle confirmation page (rewrite rules)
     */
    public function handle_confirmation_page(): void
    {
        $action = get_query_var('dpemail_action');

        if ($action === 'confirm') {
            $token = get_query_var('token');
            $email = rawurldecode(get_query_var('email'));

            if (empty($token) || ($email === '' || $email === '0')) {
                $this->show_confirmation_result(false, __('Invalid confirmation link', 'dp-email-newsletter'));
                return;
            }

            $this->process_confirmation($token, $email);
            return;
        }

        if ($action === 'unsubscribe') {
            $token = get_query_var('token');
            $email = rawurldecode(get_query_var('email'));

            if (empty($token) || ($email === '' || $email === '0')) {
                $this->show_unsubscribe_result(false, __('Invalid unsubscribe link', 'dp-email-newsletter'));
                return;
            }

            $this->process_unsubscribe($token, $email);
        }
    }

    /**
     * Whether this request may actually mutate subscription state.
     *
     * RFC 8058 One-Click: we advertise `List-Unsubscribe-Post:
     * List-Unsubscribe=One-Click`, and conforming mail providers act on it with
     * a POST. Corporate security gateways (Mimecast, Proofpoint, Defender)
     * instead prefetch every URL in a message with GET/HEAD — so a GET that
     * unsubscribes silently removes people who never asked to leave.
     *
     * Anything that is not an explicit POST is treated as a prefetch and must
     * be inert.
     */
    public static function unsubscribe_is_one_click(?string $request_method): bool
    {
        return strtoupper(trim((string) $request_method)) === 'POST';
    }

    /**
     * Confirmation form rendered for non-POST unsubscribe requests.
     *
     * The action URL keeps the original query string (the request handlers read
     * token/email from there); the hidden fields are a fallback for setups that
     * strip it.
     */
    public static function render_unsubscribe_confirm_form(string $action_url, string $email_param, string $token): string
    {
        return '<form method="post" action="' . esc_url($action_url) . '">'
            . '<input type="hidden" name="email" value="' . esc_attr($email_param) . '">'
            . '<input type="hidden" name="token" value="' . esc_attr($token) . '">'
            . '<button type="submit" class="confirm-unsub">'
            . esc_html(__('Yes, unsubscribe me', 'dp-email-newsletter'))
            . '</button>'
            . '</form>';
    }

    /**
     * Process unsubscribe request
     */
    private function process_unsubscribe($token, $email): void
    {
        // Normalize email (handles base64 in links)
        $email_decoded = base64_decode((string) $email, true);
        $email_normalized = ($email_decoded !== false && $email_decoded !== '') ? $email_decoded : $email;

        // Validate token
        $expected = wp_hash($email_normalized . 'unsubscribe');
        if (!hash_equals($expected, $token)) {
            $this->show_unsubscribe_result(false, __('Invalid or expired unsubscribe link', 'dp-email-newsletter'));
            return;
        }

        // Only an explicit POST may mutate state. Link scanners prefetch the
        // List-Unsubscribe URL with GET; answering those with a confirmation
        // page keeps them from unsubscribing people who never asked to leave.
        if (!self::unsubscribe_is_one_click($_SERVER['REQUEST_METHOD'] ?? null)) {
            $this->show_unsubscribe_confirm((string) $email, (string) $token);
            return;
        }

        // Find subscriber and mark as unsubscribed
        $subscriber = $this->subscriber_manager->get_subscriber_by_email($email_normalized);
        if ($subscriber) {
            $updated = $this->subscriber_manager->update_subscriber($subscriber->id, [
                'status' => 'unsubscribed',
                'unsubscribed_at' => current_time('mysql'),
            ]);
            if (!$updated) {
                $this->show_unsubscribe_result(false, __('Failed to update subscription status', 'dp-email-newsletter'));
                return;
            }
        } else {
            // If no subscriber row, try marking WP user meta (best-effort)
            $user = get_user_by('email', $email_normalized);
            if ($user) {
                update_user_meta($user->ID, MetaKeys::unsubscribed(), '1');
            }
        }

        // Fire hooks for downstream processing
        do_action('dpemail_unsubscribe_confirmed', $email_normalized);

        $this->show_unsubscribe_result(true, __('You have been unsubscribed. We’re sorry to see you go.', 'dp-email-newsletter'));
    }

    /**
     * Ask the visitor to confirm before unsubscribing.
     *
     * Reached on any non-POST request to the unsubscribe URL. The action URL is
     * rebuilt to match the link we sent, so the POST lands back on this handler
     * with the same token/email query args.
     */
    private function show_unsubscribe_confirm(string $email_param, string $token): void
    {
        $action_url = add_query_arg([
            'dpemail_action' => 'unsubscribe',
            'email' => $email_param,
            'token' => $token,
        ], home_url());

        $this->render_standalone_page(
            __('Confirm unsubscribe', 'dp-email-newsletter'),
            'success',
            __('Please confirm you want to stop receiving these emails.', 'dp-email-newsletter'),
            'unsubscribe',
            self::render_unsubscribe_confirm_form($action_url, $email_param, $token),
        );
    }

    /**
     * Show unsubscribe result page
     */
    private function show_unsubscribe_result(bool $success, $message): void
    {
        $title = $success ? __('Unsubscribed', 'dp-email-newsletter') : __('Unsubscribe Error', 'dp-email-newsletter');
        $status_class = $success ? 'success' : 'error';

        $this->render_standalone_page($title, $status_class, $message, 'unsubscribe');
    }

    /**
     * Process subscription confirmation
     */
    private function process_confirmation($token, $email): void
    {
        global $wpdb;

        // Check with token and pending status
        $subscriber = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . \DpemailWP\Database\TableResolver::get('subscribers') . "
             WHERE email = %s AND confirmation_token = %s AND status = 'pending'",
            $email,
            $token,
        ));

        // Also check without status filter (for diagnostic fallback)
        if (!$subscriber) {
            $subscriber = $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM ' . \DpemailWP\Database\TableResolver::get('subscribers') . '
                 WHERE email = %s AND confirmation_token = %s',
                $email,
                $token,
            ));
        }

        if (!$subscriber) {
            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('DpemailWP: No matching subscriber found for confirmation');
            }
            $this->show_confirmation_result(false, __('Invalid or expired confirmation link', 'dp-email-newsletter'));
            return;
        }

        // Activate subscriber
        $result = $this->subscriber_manager->update_subscriber($subscriber->id, [
            'status' => 'active',
            'confirmed_at' => current_time('mysql'),
            'confirmation_token' => null,
        ]);

        if (\defined('WP_DEBUG') && WP_DEBUG) {
            error_log('DpemailWP: Subscriber activation result: ' . ($result ? 'success' : 'failed'));
        }

        if ($result) {
            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('DpemailWP: Subscription confirmed successfully');
            }
            $this->logger->info('Subscription confirmed', [
                'subscriber_id' => $subscriber->id,
                'email' => $email,
            ]);

            // Track confirmation with WP-Tao
            $this->track_confirmation($subscriber);

            $this->show_confirmation_result(true, __('Your subscription has been confirmed! Thank you for joining our newsletter.', 'dp-email-newsletter'));
        } else {
            if (\defined('WP_DEBUG') && WP_DEBUG) {
                error_log('DpemailWP: Failed to activate subscriber');
            }
            $this->show_confirmation_result(false, __('An error occurred while confirming your subscription', 'dp-email-newsletter'));
        }
    }

    /**
     * Show confirmation result page
     */
    private function show_confirmation_result(bool $success, $message): void
    {
        $title = $success ? __('Subscription Confirmed', 'dp-email-newsletter') : __('Confirmation Error', 'dp-email-newsletter');
        $status_class = $success ? 'success' : 'error';

        $this->render_standalone_page($title, $status_class, $message, 'confirmation');
    }

    /**
     * Render a standalone HTML page for subscriber-facing actions (unsubscribe, confirmation).
     * Avoids wp_die() which leaks debug call-stacks when WP_DEBUG is enabled.
     */
    private function render_standalone_page(string $title, string $status_class, string $message, string $context, string $extra_html = ''): void
    {
        $site_name = get_bloginfo('name');
        $home_url = esc_url(home_url());
        $return_text = __('Return to homepage', 'dp-email-newsletter');
        $bg_color = $status_class === 'success' ? '#d4edda' : '#f8d7da';
        $text_color = $status_class === 'success' ? '#155724' : '#721c24';

        // Get the site logo
        $logo_html = '';
        $custom_logo_id = get_theme_mod('custom_logo');
        if ($custom_logo_id) {
            $logo_url = wp_get_attachment_image_url($custom_logo_id, 'medium');
            if ($logo_url) {
                $logo_html = '<img src="' . esc_url($logo_url) . '" alt="' . esc_attr($site_name) . '" class="site-logo">';
            }
        }

        header('Content-Type: text/html; charset=utf-8');
        if (!$status_class) {
            http_response_code(400);
        }

        echo '<!DOCTYPE html><html lang="' . esc_attr(get_bloginfo('language')) . '"><head>';
        echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
        echo '<title>' . esc_html($title) . ' — ' . esc_html($site_name) . '</title>';
        echo '<style>body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Oxygen,Ubuntu,sans-serif;display:flex;justify-content:center;align-items:center;min-height:100vh;margin:0;background:#f5f5f5;color:#333}.card{background:#fff;border-radius:8px;box-shadow:0 2px 10px rgba(0,0,0,.1);padding:40px;max-width:480px;text-align:center}.site-logo{max-height:60px;width:auto;margin-bottom:24px}h1{margin:0 0 16px;font-size:24px}.badge{display:inline-block;padding:8px 16px;border-radius:4px;margin-bottom:20px;font-size:14px}a.home{display:inline-block;margin-top:20px;color:#0073aa;text-decoration:none}a.home:hover{text-decoration:underline}</style>';
        echo '</head><body><div class="card">';
        echo $logo_html;
        echo '<div class="badge" style="background:' . $bg_color . ';color:' . $text_color . '">' . esc_html($title) . '</div>';
        echo '<p>' . esc_html($message) . '</p>';
        // Plugin-generated markup (e.g. the unsubscribe confirmation form),
        // already escaped at construction — never visitor input.
        echo $extra_html;
        echo '<a class="home" href="' . $home_url . '">' . esc_html($return_text) . '</a>';
        echo '</div></body></html>';
        exit;
    }

    /**
     * Get client IP address.
     *
     * REMOTE_ADDR only. Forwarded-for headers are not trusted because a visitor can
     * set them. Sites behind a trusted proxy use the dpemail_form_client_ip filter.
     */
    private function get_client_ip()
    {
        return RateLimiter::client_ip('signup');
    }

    /**
     * Track form view with WP-Tao
     */
    private function track_form_view($settings = []): void
    {
        if (!\function_exists('do_action') || !has_action('wptao_track_event')) {
            return;
        }

        do_action('wptao_track_event', 'pageview', [
            'title' => 'Newsletter Signup Form Viewed',
            'category' => 'newsletter',
            'tags' => ['form_view', 'newsletter_signup', $settings['compliance'] ?? 'gdpr'],
            'meta' => [
                'form_type' => 'signup_form',
                'layout' => $settings['layout'] ?? 'stacked',
                'compliance' => $settings['compliance'] ?? 'gdpr',
                'double_opt_in' => $settings['double_opt_in'] ?? true,
            ],
        ]);
    }

    /**
     * Track form submission with WP-Tao
     */
    private function track_form_submission($data, $subscriber_id, $double_opt_in = true): void
    {
        if (!\function_exists('do_action') || !has_action('wptao_track_event')) {
            return;
        }

        do_action('wptao_track_event', 'newsletter_signup', [
            'title' => 'Newsletter Signup Submitted',
            'value' => $data['email'],
            'category' => 'newsletter',
            'tags' => ['form_submission', 'newsletter_signup', $double_opt_in ? 'double_opt_in' : 'single_opt_in'],
            'meta' => [
                'form_type' => 'signup_form',
                'subscriber_id' => $subscriber_id,
                'double_opt_in' => $double_opt_in,
                'has_phone' => !empty($data['phone']),
            ],
            'user_data' => [
                'email' => $data['email'],
                'first_name' => $data['first_name'] ?? '',
                'last_name' => $data['last_name'] ?? '',
                'phone' => $data['phone'] ?? '',
            ],
        ]);
    }

    /**
     * Track confirmation click with WP-Tao
     */
    private function track_confirmation($subscriber): void
    {
        if (!\function_exists('do_action') || !has_action('wptao_track_event')) {
            return;
        }

        do_action('wptao_track_event', 'newsletter_confirmed', [
            'title' => 'Newsletter Subscription Confirmed',
            'value' => $subscriber->email,
            'category' => 'newsletter',
            'tags' => ['confirmation', 'newsletter_signup', 'double_opt_in_confirmed'],
            'meta' => [
                'subscriber_id' => $subscriber->id,
                'source' => $subscriber->source ?? 'signup_form',
            ],
            'user_data' => [
                'email' => $subscriber->email,
                'first_name' => $subscriber->first_name ?? '',
                'last_name' => $subscriber->last_name ?? '',
            ],
        ]);
    }
}
