<?php

declare(strict_types=1);

namespace DpemailWP\Admin;

/**
 * Editor UX enhancements for the dpemail_newsletter custom post type.
 *
 * Currently provides:
 *  - Canvas width constraint matching the configured email width
 *
 * Extension points (added in later M1 tasks):
 *  - Preheader character counter (M1.8)
 *  - In-editor Send Test Email sidebar panel (M1.9)
 *  - Plain-text preview modal (M1.10)
 */
class NewsletterEditorEnhancements
{
    public const POST_TYPE = 'dpemail_newsletter';

    public function register_hooks(): void
    {
        add_action('enqueue_block_editor_assets', $this->enqueue_editor_assets(...));
        add_action('wp_ajax_dpemail_plain_text_preview', $this->handle_plain_text_preview(...));
    }

    /**
     * AJAX handler for the plain-text preview modal.
     *
     * Called from the editor sidebar's "Preview Plain Text" button. Renders the
     * newsletter's plain text output exactly as SendQueue would produce it,
     * appending a placeholder for the unsubscribe line (which is added per-recipient
     * at send time and can't be pre-rendered here).
     */
    public function handle_plain_text_preview(): void
    {
        if (!check_ajax_referer('dpemail_newsletter_preview', 'nonce', false)) {
            wp_send_json_error(__('Security check failed', 'dp-email-newsletter'));
        }

        $post_id = isset($_POST['post_id']) ? (int) $_POST['post_id'] : 0;
        if ($post_id <= 0 || !current_user_can('edit_post', $post_id)) {
            wp_send_json_error(__('Permission denied', 'dp-email-newsletter'));
        }

        $post_type = new \DpemailWP\Newsletter\PostType();
        $plain_text = $post_type->generate_newsletter_plain_text($post_id);

        // Append a placeholder so users can see where the unsubscribe link will land.
        $plain_text .= "\n\n" . __('Unsubscribe: [unique per-recipient link appended at send time]', 'dp-email-newsletter');

        wp_send_json_success(['preview' => $plain_text]);
    }

    public function enqueue_editor_assets(): void
    {
        $screen = \function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->post_type !== self::POST_TYPE) {
            return;
        }

        $settings = get_option('dpemail_wp_settings', []);
        $email_width = \is_array($settings) && !empty($settings['default_email_width'])
            ? (int) $settings['default_email_width']
            : 600;

        wp_enqueue_style(
            'dpemail-editor-enhancements',
            DPEMAIL_WP_URL . 'assets/css/newsletter-editor-enhancements.css',
            [],
            DPEMAIL_WP_VERSION,
        );

        // Inject the dynamic width as a CSS custom property so the stylesheet can
        // reference it without needing a second file per value.
        wp_add_inline_style(
            'dpemail-editor-enhancements',
            \sprintf(':root { --dpemail-email-width: %dpx; }', $email_width),
        );

        wp_enqueue_script(
            'dpemail-editor-enhancements',
            DPEMAIL_WP_URL . 'assets/js/newsletter-editor-enhancements.js',
            ['wp-plugins', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-i18n'],
            DPEMAIL_WP_VERSION,
            true,
        );

        wp_localize_script('dpemail-editor-enhancements', 'dpemailEditor', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'testEmailNonce' => wp_create_nonce('dpemail_test_email'),
            'previewNonce' => wp_create_nonce('dpemail_newsletter_preview'),
            'preheaderMaxLength' => 100,
            'defaultTestRecipient' => $this->resolve_default_test_recipient(),
        ]);
    }

    private function resolve_default_test_recipient(): string
    {
        $health = get_option('dpemail_health_check_settings', []);
        if (\is_array($health) && !empty($health['test_email'])) {
            return (string) $health['test_email'];
        }
        return (string) get_option('admin_email');
    }
}
