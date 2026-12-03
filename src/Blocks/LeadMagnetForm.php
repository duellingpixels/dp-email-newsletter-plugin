<?php

declare(strict_types=1);

namespace DpemailWP\Blocks;

class LeadMagnetForm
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

        register_block_type('dpemail/lead-magnet-form', [
            'attributes' => [
                'showTitle'      => ['type' => 'boolean', 'default' => true],
                'title'          => ['type' => 'string',  'default' => 'Download the white paper'],
                'description'    => ['type' => 'string',  'default' => ''],
                'buttonText'     => ['type' => 'string',  'default' => 'Get the download'],
                'showFirstName'  => ['type' => 'boolean', 'default' => true],
                'showPhone'      => ['type' => 'boolean', 'default' => false],
                'showSubscribe'  => ['type' => 'boolean', 'default' => true],
                'subscribeLabel' => ['type' => 'string',  'default' => 'Subscribe me to the newsletter'],
                'doubleOptIn'    => ['type' => 'boolean', 'default' => false],
                'fileId'         => ['type' => 'number',  'default' => 0],
                'fileName'       => ['type' => 'string',  'default' => ''],
                'fileUrl'        => ['type' => 'string',  'default' => ''],
                'emailSubject'   => ['type' => 'string',  'default' => ''],
                'emailIntro'     => ['type' => 'string',  'default' => ''],
                'downloadTags'   => ['type' => 'string',  'default' => ''],
                'linkExpiryDays' => ['type' => 'number',  'default' => 7],
            ],
            'render_callback' => $this->render(...),
        ]);
    }

    /**
     * @param array<string,mixed> $attributes
     */
    public function render(array $attributes, string $content): string
    {
        $handler = new \DpemailWP\Forms\LeadMagnetForm();
        // Pass the current post id so the handler can resolve the file server-side.
        $attributes['block_post_id'] = (int) get_the_ID();
        return $handler->render_from_block($attributes);
    }

    public function enqueue_editor_assets(): void
    {
        $plugin_root = \dirname(__DIR__, 2);
        $script_path = $plugin_root . '/blocks/lead-magnet-form/index.js';
        $script_url  = plugin_dir_url($plugin_root . '/dp-email-newsletter.php') . 'blocks/lead-magnet-form/index.js';

        if (!file_exists($script_path)) {
            return;
        }

        // Required for wp.blockEditor.MediaUpload (the file picker).
        wp_enqueue_media();

        wp_enqueue_script(
            'dpemail-lead-magnet-form-block-editor',
            $script_url,
            ['wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n'],
            (string) filemtime($script_path),
            true,
        );

        $style_path = $plugin_root . '/blocks/lead-magnet-form/editor.css';
        if (file_exists($style_path)) {
            wp_enqueue_style(
                'dpemail-lead-magnet-form-block-editor',
                plugin_dir_url($plugin_root . '/dp-email-newsletter.php') . 'blocks/lead-magnet-form/editor.css',
                [],
                (string) filemtime($style_path),
            );
        }
    }
}
