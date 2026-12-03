<?php

declare(strict_types=1);

namespace DpemailWP\Blocks;

class ContactForm
{
    public function __construct()
    {
        add_action('init', $this->register_block(...));
        add_action('enqueue_block_editor_assets', $this->enqueue_editor_assets(...));
    }

    public function register_block(): void
    {
        if (!\function_exists('register_block_type')) {
            return;
        }

        register_block_type('dpemail/contact-form', [
            'attributes' => [
                'title'            => ['type' => 'string',  'default' => 'Contact Us'],
                'showTitle'        => ['type' => 'boolean', 'default' => true],
                'buttonText'       => ['type' => 'string',  'default' => 'Send Message'],
                'successMessage'   => ['type' => 'string',  'default' => "Thank you! We'll be in touch shortly."],
                'webhookUrl'         => ['type' => 'string',  'default' => ''],
                'notificationEmails' => ['type' => 'string',  'default' => ''],
                'blockId'            => ['type' => 'string',  'default' => ''],
                'fields'           => ['type' => 'array',   'default' => [], 'items' => ['type' => 'object']],
                'enableUrlPrefill' => ['type' => 'boolean', 'default' => false],
                'enableTurnstile'  => ['type' => 'boolean', 'default' => true],
            ],
            'render_callback' => $this->render(...),
        ]);
    }

    public function render(array $attributes, string $content): string
    {
        $handler = new \DpemailWP\Forms\ContactForm();
        ob_start();
        $handler->render_from_block($attributes);
        return (string) ob_get_clean();
    }

    public function enqueue_editor_assets(): void
    {
        $plugin_root  = \dirname(__DIR__, 2);
        $script_path  = $plugin_root . '/blocks/contact-form/index.js';
        $script_url   = plugin_dir_url($plugin_root . '/dp-email-newsletter.php') . 'blocks/contact-form/index.js';

        if (!file_exists($script_path)) {
            return;
        }

        wp_enqueue_script(
            'dpemail-contact-form-block-editor',
            $script_url,
            ['wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-api-fetch'],
            (string) filemtime($script_path),
            true,
        );

        $turnstile = new \DpemailWP\Api\TurnstileVerifier();

        wp_localize_script('dpemail-contact-form-block-editor', 'dpemailContactFormBlock', [
            'defaultFields'      => $this->get_default_fields(),
            'restUrl'            => rest_url('dpemail/v1/contact-form-field-names'),
            'nonce'              => wp_create_nonce('wp_rest'),
            'turnstileConfigured' => $turnstile->is_configured(),
        ]);

        $style_path = $plugin_root . '/blocks/contact-form/editor.css';
        if (file_exists($style_path)) {
            wp_enqueue_style(
                'dpemail-contact-form-block-editor',
                plugin_dir_url($plugin_root . '/dp-email-newsletter.php') . 'blocks/contact-form/editor.css',
                [],
                (string) filemtime($style_path),
            );
        }
    }

    public function get_default_fields(): array
    {
        return [
            ['id' => 'built_in:first_name',      'kind' => 'built_in', 'name' => 'first_name',      'label' => 'First Name',                  'type' => 'text',     'required' => true,  'enabled' => true, 'placeholder' => '', 'options' => [], 'value' => ''],
            ['id' => 'built_in:last_name',        'kind' => 'built_in', 'name' => 'last_name',        'label' => 'Last Name',                   'type' => 'text',     'required' => true,  'enabled' => true, 'placeholder' => '', 'options' => [], 'value' => ''],
            ['id' => 'built_in:email',            'kind' => 'built_in', 'name' => 'email',            'label' => 'Email Address',               'type' => 'email',    'required' => true,  'enabled' => true, 'placeholder' => '', 'options' => [], 'value' => ''],
            ['id' => 'built_in:phone',            'kind' => 'built_in', 'name' => 'phone',            'label' => 'Phone Number',                'type' => 'tel',      'required' => false, 'enabled' => true, 'placeholder' => '', 'options' => [], 'value' => ''],
            ['id' => 'built_in:company',          'kind' => 'built_in', 'name' => 'company',          'label' => 'Company/Organization',        'type' => 'text',     'required' => false, 'enabled' => true, 'placeholder' => '', 'options' => [], 'value' => ''],
            ['id' => 'built_in:subject',          'kind' => 'built_in', 'name' => 'subject',          'label' => 'Subject',                     'type' => 'select',   'required' => false, 'enabled' => true, 'placeholder' => '', 'options' => ['General Inquiry', 'Support', 'Sales', 'Partnership', 'Other'], 'value' => ''],
            ['id' => 'built_in:message',          'kind' => 'built_in', 'name' => 'message',          'label' => 'Message',                     'type' => 'textarea', 'required' => true,  'enabled' => true, 'placeholder' => '', 'options' => [], 'value' => ''],
            ['id' => 'built_in:newsletter_optin', 'kind' => 'built_in', 'name' => 'newsletter_optin', 'label' => 'Subscribe to our newsletter', 'type' => 'checkbox', 'required' => false, 'enabled' => true, 'placeholder' => '', 'options' => [], 'value' => ''],
        ];
    }
}
