<?php

declare(strict_types=1);

namespace DpemailWP\Forms;

use DpemailWP\Api\TurnstileVerifier;
use DpemailWP\Subscriber\Manager;
use DpemailWP\Utils\Logger;

class LeadMagnetForm
{
    private Logger $logger;
    private Manager $subscriber_manager;
    private TurnstileVerifier $turnstile;
    private LeadMagnetTokenStore $tokens;

    public function __construct()
    {
        $this->logger = new Logger();
        $this->subscriber_manager = new Manager();
        $this->turnstile = new TurnstileVerifier();
        $this->tokens = new LeadMagnetTokenStore();

        add_action('init', $this->init(...));

        add_action('wp_ajax_dpemail_lead_magnet_form', $this->handle_form_submission(...));
        add_action('wp_ajax_nopriv_dpemail_lead_magnet_form', $this->handle_form_submission(...));
        add_action('wp_ajax_emailit_lead_magnet_form', $this->handle_form_submission(...));
        add_action('wp_ajax_nopriv_emailit_lead_magnet_form', $this->handle_form_submission(...));

        add_action('template_redirect', $this->handle_download_request(...));
    }

    public function init(): void
    {
        add_action('wp_enqueue_scripts', $this->enqueue_frontend_assets(...));
    }

    public function enqueue_frontend_assets(): void
    {
        global $post;
        $has_block = is_a($post, 'WP_Post') && str_contains($post->post_content, 'wp:dpemail/lead-magnet-form');
        if (!$has_block) {
            return;
        }

        $plugin_dir = plugin_dir_path(\dirname(__FILE__, 2));
        $plugin_url = plugin_dir_url(\dirname(__FILE__, 2));

        $js_path = $plugin_dir . 'assets/js/lead-magnet-form.js';
        $css_path = $plugin_dir . 'assets/css/lead-magnet-form.css';

        if (file_exists($js_path)) {
            wp_enqueue_script(
                'dpemail-lead-magnet-form',
                $plugin_url . 'assets/js/lead-magnet-form.js',
                ['jquery'],
                (string) filemtime($js_path),
                ['strategy' => 'defer', 'in_footer' => true],
            );
        }
        if (file_exists($css_path)) {
            wp_enqueue_style(
                'dpemail-lead-magnet-form',
                $plugin_url . 'assets/css/lead-magnet-form.css',
                [],
                (string) filemtime($css_path),
            );
        }

        wp_localize_script('dpemail-lead-magnet-form', 'dpemailLeadMagnet', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('dpemail_lead_magnet_form'),
            'strings'  => [
                'required_field' => __('Please enter your email address.', 'dp-email-newsletter'),
                'error_message'  => __('An error occurred. Please try again.', 'dp-email-newsletter'),
            ],
        ]);
    }

    /**
     * Decide delivery mode + the status to write, given the existing subscriber
     * (stdClass row or null) and the block's doubleOptIn flag.
     *
     * Lead-magnet rules (differ from SignupForm by design):
     *  - An ACTIVE subscriber always gets immediate delivery and is never demoted.
     *  - A new or non-active (pending/unconfirmed) email honours doubleOptIn.
     *
     * @return array{mode:'immediate'|'gated', status:'active'|'pending'}
     */
    public static function resolve_delivery(?object $existing, bool $double_opt_in): array
    {
        if ($existing && ($existing->status ?? '') === 'active') {
            return ['mode' => 'immediate', 'status' => 'active'];
        }
        if ($double_opt_in) {
            return ['mode' => 'gated', 'status' => 'pending'];
        }
        return ['mode' => 'immediate', 'status' => 'active'];
    }

    /**
     * Decide the MARKETING status to persist for a lead-magnet submission.
     *
     * Independent of download gating (see resolve_delivery): the subscribe
     * checkbox is the consent signal, doubleOptIn only gates the download.
     * Rules:
     *  - An ACTIVE subscriber is never demoted.
     *  - Ticking the box is explicit consent: upgrade to 'active' (or 'pending'
     *    when doubleOptIn, so the email-confirm step promotes to 'active').
     *  - No tick: never resurrect or demote an existing standing
     *    (pending/unsubscribed/bounced/inactive are preserved); a new row or an
     *    existing non-marketing 'lead' becomes 'lead' (excluded from all sends).
     */
    public static function resolve_marketing_status(?object $existing, bool $subscribed, bool $double_opt_in): string
    {
        $current = $existing->status ?? '';

        if ($current === 'active') {
            return 'active';
        }

        if ($subscribed) {
            return $double_opt_in ? 'pending' : 'active';
        }

        if (\in_array($current, ['pending', 'unsubscribed', 'bounced', 'inactive'], true)) {
            return $current;
        }

        return 'lead';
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
     * @param array<string,string> $vars
     */
    private function load_email_template(string $name, array $vars): string
    {
        $filename = $name . '.html';
        $paths = [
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

        $search = array_map(fn($k): string => '{{' . $k . '}}', array_keys($vars));
        $replace = array_values($vars);

        return str_replace($search, $replace, $html);
    }

    /**
     * Block render callback entry. Returns the form markup.
     * @param array<string,mixed> $attributes
     */
    public function render_from_block(array $attributes): string
    {
        $file_id = isset($attributes['fileId']) ? (int) $attributes['fileId'] : 0;

        if ($file_id <= 0) {
            return '<div class="dpemail-lead-magnet-form-error"><p>'
                . esc_html__('This download is not configured yet.', 'dp-email-newsletter')
                . '</p></div>';
        }

        $settings = [
            'show_title'      => $attributes['showTitle'] ?? true,
            'title'           => $attributes['title'] ?? __('Download the white paper', 'dp-email-newsletter'),
            'description'     => $attributes['description'] ?? '',
            'button_text'     => $attributes['buttonText'] ?? __('Get the download', 'dp-email-newsletter'),
            'show_first_name' => $attributes['showFirstName'] ?? true,
            'show_phone'      => $attributes['showPhone'] ?? false,
            'show_subscribe'  => $attributes['showSubscribe'] ?? true,
            'subscribe_label' => $attributes['subscribeLabel'] ?? __('Subscribe me to the newsletter', 'dp-email-newsletter'),
            'double_opt_in'   => $attributes['doubleOptIn'] ?? false,
            'block_post_id'   => isset($attributes['block_post_id']) ? (int) $attributes['block_post_id'] : (int) get_the_ID(),
            'file_id'         => $file_id,
        ];

        return $this->render_form($settings);
    }

    /**
     * @param array<string,mixed> $settings
     */
    public function render_form(array $settings): string
    {
        $form_id = 'dpemail-lead-magnet-' . uniqid();
        ob_start();
        ?>
        <div class="dpemail-lead-magnet-form-wrapper">
            <?php if (($settings['show_title'] ?? true) && !empty($settings['title'])): ?>
                <h3 class="dpemail-lm-title"><?php echo esc_html($settings['title']); ?></h3>
            <?php endif; ?>
            <?php if (!empty($settings['description'])): ?>
                <p class="dpemail-lm-description"><?php echo wp_kses_post($settings['description']); ?></p>
            <?php endif; ?>

            <form id="<?php echo esc_attr($form_id); ?>" class="dpemail-lead-magnet-form" method="post">
                <input type="hidden" name="dpemail_block_post_id" value="<?php echo esc_attr((string) ($settings['block_post_id'] ?? 0)); ?>">
                <input type="hidden" name="dpemail_file_id" value="<?php echo esc_attr((string) ($settings['file_id'] ?? 0)); ?>">
                <input type="hidden" name="double_opt_in" value="<?php echo esc_attr($settings['double_opt_in'] ? '1' : '0'); ?>">

                <?php if (!empty($settings['show_first_name'])): ?>
                    <p class="dpemail-lm-field">
                        <label><?php esc_html_e('First name', 'dp-email-newsletter'); ?>
                            <input type="text" name="first_name" />
                        </label>
                    </p>
                <?php endif; ?>

                <p class="dpemail-lm-field">
                    <label><?php esc_html_e('Email', 'dp-email-newsletter'); ?>
                        <input type="email" name="email" required />
                    </label>
                </p>

                <?php if (!empty($settings['show_phone'])): ?>
                    <p class="dpemail-lm-field">
                        <label><?php esc_html_e('Phone', 'dp-email-newsletter'); ?>
                            <input type="tel" name="phone" />
                        </label>
                    </p>
                <?php endif; ?>

                <?php if (!empty($settings['show_subscribe'])): ?>
                    <p class="dpemail-lm-field dpemail-lm-consent">
                        <label>
                            <input type="checkbox" name="subscribe" value="1" />
                            <?php echo esc_html($settings['subscribe_label']); ?>
                        </label>
                    </p>
                <?php endif; ?>

                <?php if ($this->turnstile->is_configured()): ?>
                    <div class="dpemail-lm-turnstile"><?php echo $this->turnstile->render_widget(['theme' => 'light']); ?></div>
                <?php endif; ?>

                <p class="dpemail-lm-actions">
                    <button type="submit" class="btn btn-primary dpemail-lm-submit"><?php echo esc_html($settings['button_text']); ?></button>
                </p>
                <div class="dpemail-lm-messages"></div>
            </form>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function sanitize_form_data(array $data): array
    {
        return [
            'first_name' => sanitize_text_field($data['first_name'] ?? ''),
            'email'      => sanitize_email($data['email'] ?? ''),
            'phone'      => sanitize_text_field($data['phone'] ?? ''),
            'subscribe'  => !empty($data['subscribe']),
        ];
    }

    /**
     * @param array<string,mixed> $data
     * @return array{valid:bool, errors:array<string,string>}
     */
    private function validate_form_data(array $data): array
    {
        $errors = [];
        if (empty($data['email'])) {
            $errors['email'] = __('Email address is required', 'dp-email-newsletter');
        } elseif (!is_email($data['email'])) {
            $errors['email'] = __('Please enter a valid email address', 'dp-email-newsletter');
        }
        return ['valid' => $errors === [], 'errors' => $errors];
    }

    /**
     * Resolve the lead-magnet block's attributes from the referenced post,
     * matching the submitted file id. Prevents a client from requesting an
     * arbitrary attachment: only files configured in a published lead-magnet
     * block on that post are deliverable.
     *
     * @return array<string,mixed>|null
     */
    private function get_block_attributes_from_post(int $post_id, int $file_id): ?array
    {
        $post = get_post($post_id);
        if (!$post || !\function_exists('parse_blocks')) {
            return null;
        }
        // The requested file is still validated against a real lead-magnet block
        // on this post AND against a live attachment, so the status gate only
        // governs who may resolve a non-live page: 'publish' and 'private' pages
        // are deliverable to anyone, while drafts/pending/scheduled/previews
        // resolve only for users who can edit the post (so editors can test the
        // form before publishing).
        $is_live = \in_array($post->post_status, ['publish', 'private'], true);
        if (!$is_live && !current_user_can('edit_post', $post->ID)) {
            return null;
        }
        return $this->find_lead_magnet_block(parse_blocks($post->post_content), $file_id);
    }

    /**
     * Recursively search a parsed block tree (including innerBlocks) for a
     * lead-magnet block whose fileId matches. parse_blocks() only returns
     * top-level blocks, so a form placed inside a layout container (Columns,
     * Group, Cover, Row) lives in a parent block's innerBlocks and must be
     * found by descending the tree.
     *
     * @param array<int,array<string,mixed>> $blocks
     * @return array<string,mixed>|null
     */
    private function find_lead_magnet_block(array $blocks, int $file_id): ?array
    {
        foreach ($blocks as $block) {
            if (($block['blockName'] ?? '') === 'dpemail/lead-magnet-form'
                && (int) ($block['attrs']['fileId'] ?? 0) === $file_id) {
                return $block['attrs'];
            }
            if (!empty($block['innerBlocks'])) {
                $found = $this->find_lead_magnet_block($block['innerBlocks'], $file_id);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    public function handle_form_submission(): void
    {
        if (!check_ajax_referer('dpemail_lead_magnet_form', 'nonce', false)) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh and try again.', 'dp-email-newsletter')]);
        }

        // Per-IP rate limit (see RateLimiter; adjust with the dpemail_form_rate_limit filter)
        if (!RateLimiter::allow('lead_magnet')) {
            wp_send_json_error(['message' => RateLimiter::message()]);
        }

        if ($this->turnstile->is_configured()) {
            $token = isset($_POST['cf-turnstile-response']) ? sanitize_text_field(wp_unslash($_POST['cf-turnstile-response'])) : '';
            if (empty($token) || !$this->turnstile->verify_token($token, $this->get_client_ip())['success']) {
                wp_send_json_error(['message' => __('Captcha verification failed. Please try again.', 'dp-email-newsletter')]);
            }
        }

        $data = $this->sanitize_form_data($_POST);
        $validation = $this->validate_form_data($data);
        if (!$validation['valid']) {
            wp_send_json_error(['errors' => $validation['errors']]);
        }

        // Resolve the file SERVER-SIDE from the referenced post (never trust the client's file id alone).
        $block_post_id = isset($_POST['dpemail_block_post_id']) ? absint($_POST['dpemail_block_post_id']) : 0;
        $file_id = isset($_POST['dpemail_file_id']) ? absint($_POST['dpemail_file_id']) : 0;
        $block_attrs = $block_post_id ? $this->get_block_attributes_from_post($block_post_id, $file_id) : null;

        if (!$block_attrs || $file_id <= 0 || !wp_get_attachment_url($file_id)) {
            wp_send_json_error(['message' => __('This download is not configured correctly.', 'dp-email-newsletter')]);
        }

        $double_opt_in = !empty($block_attrs['doubleOptIn']);
        $tags = isset($block_attrs['downloadTags']) ? (string) $block_attrs['downloadTags'] : '';
        $expiry_days = isset($block_attrs['linkExpiryDays']) ? (int) $block_attrs['linkExpiryDays'] : 7;
        $expires = $expiry_days > 0 ? time() + ($expiry_days * DAY_IN_SECONDS) : 0;

        $existing = null;
        try {
            $existing = $this->subscriber_manager->get_subscriber_by_email($data['email']);
        } catch (\Exception) {
            wp_send_json_error(['message' => __('Database error occurred. Please try again.', 'dp-email-newsletter')]);
        }

        $delivery = self::resolve_delivery($existing, $double_opt_in);

        // Marketing consent comes from the subscribe checkbox, and only counts
        // when the block actually shows it (hidden checkbox => no consent UI =>
        // not subscribed). Download gating stays governed by resolve_delivery().
        // Legacy/default: a block saved before this attribute existed has no
        // showSubscribe key, so default to true (checkbox shown).
        $show_subscribe = $block_attrs['showSubscribe'] ?? true;
        $subscribed = $show_subscribe && !empty($data['subscribe']);
        $marketing_status = self::resolve_marketing_status($existing, $subscribed, $double_opt_in);

        $subscriber_data = [
            'email'      => $data['email'],
            'first_name' => $data['first_name'] ?? '',
            'phone'      => $data['phone'] ?? '',
            'status'     => $marketing_status,
            'source'     => 'lead_magnet',
            'ip_address' => $this->get_client_ip(),
        ];

        if ($subscribed) {
            // Explicit consent: record it.
            $subscriber_data['privacy_consent'] = 1;
            $subscriber_data['consent_date']    = current_time('mysql');
            $subscriber_data['consent_method']  = 'lead_magnet_form';
        } elseif (!$existing || ($existing->status ?? '') === 'lead') {
            // New or existing 'lead' row, no consent: record the explicit no-consent
            // flag but never write consent timestamps. (An existing row with any
            // other/null status falls through below: its consent record is left
            // untouched.)
            $subscriber_data['privacy_consent'] = 0;
        }
        // Existing non-lead + unticked: status is preserved by resolve_marketing_status,
        // and consent fields are intentionally omitted so they are not overwritten.

        if ($existing) {
            $this->subscriber_manager->update_subscriber($existing->id, $subscriber_data);
            $subscriber_id = (int) $existing->id;
        } else {
            $subscriber_id = (int) $this->subscriber_manager->create_or_update_subscriber($data['email'], $subscriber_data);
        }

        if ($subscriber_id <= 0) {
            $this->logger->error('Lead magnet: failed to save subscriber', ['email' => $data['email']]);
            wp_send_json_error(['message' => __('We could not process your request. Please try again.', 'dp-email-newsletter')]);
        }

        if ($tags !== '') {
            $this->subscriber_manager->update_subscriber_meta($subscriber_id, 'signup_tags', $tags);
        }

        $token = LeadMagnetTokenStore::generate_token();
        $record = [
            'subscriber_id' => $subscriber_id,
            'attachment_id' => $file_id,
            'expires'       => $expires,
            'created'       => time(),
            'downloaded_at' => null,
            'tags'          => $tags,
            'subscribed'    => $subscribed,
        ];

        if ($delivery['mode'] === 'gated') {
            $this->tokens->store($subscriber_id, LeadMagnetTokenStore::confirm_key($token), $record);
            $this->send_confirmation_email($subscriber_id, $data, $token);
            wp_send_json_success([
                'message' => __('Almost there — check your email to confirm and unlock your download.', 'dp-email-newsletter'),
            ]);
        }

        $this->tokens->store($subscriber_id, LeadMagnetTokenStore::download_key($token), $record);
        $this->send_delivery_email($subscriber_id, $data, $token, $block_attrs, $expires);
        wp_send_json_success([
            'message' => __('Check your email for your download link.', 'dp-email-newsletter'),
        ]);
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $block_attrs
     */
    private function send_delivery_email(int $subscriber_id, array $data, string $token, array $block_attrs, int $expires): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $from_name = sanitize_text_field($settings['default_from_name'] ?? get_bloginfo('name'));
        $from_email = sanitize_email($settings['default_from_email'] ?? get_option('admin_email'));

        $download_url = add_query_arg(['dpemail_download' => $token], home_url('/'));
        $first_name = empty($data['first_name']) ? __('there', 'dp-email-newsletter') : $data['first_name'];
        $expiry_notice = $expires > 0
            ? \sprintf(__('This link expires on %s.', 'dp-email-newsletter'), date_i18n(get_option('date_format'), $expires))
            : __('This link does not expire.', 'dp-email-newsletter');

        $subject = empty($block_attrs['emailSubject'])
            ? __('Your download is ready', 'dp-email-newsletter')
            : (string) $block_attrs['emailSubject'];

        $message = $this->load_email_template('lead-magnet-delivery', [
            'header'        => $this->build_transactional_header(),
            'footer'        => $this->build_transactional_footer(),
            'title'         => esc_html($subject),
            'first_name'    => esc_html($first_name),
            'intro'         => wp_kses_post(empty($block_attrs['emailIntro']) ? __('Thanks for your interest. Your download is ready below.', 'dp-email-newsletter') : $block_attrs['emailIntro']),
            'download_url'  => esc_url($download_url),
            'button_text'   => esc_html__('Download now', 'dp-email-newsletter'),
            'expiry_notice' => esc_html($expiry_notice),
        ]);

        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            \sprintf('From: %s <%s>', $from_name, $from_email),
            \sprintf('Reply-To: %s <%s>', $from_name, $from_email),
        ];

        if (!wp_mail($data['email'], $subject, $message, $headers)) {
            $this->logger->error('Lead magnet: delivery email failed', ['subscriber_id' => $subscriber_id]);
        }
    }

    /**
     * @param array<string,mixed> $data
     */
    private function send_confirmation_email(int $subscriber_id, array $data, string $token): void
    {
        $settings = get_option('dpemail_wp_settings', []);
        $from_name = sanitize_text_field($settings['default_from_name'] ?? get_bloginfo('name'));
        $from_email = sanitize_email($settings['default_from_email'] ?? get_option('admin_email'));

        $confirmation_url = add_query_arg(['dpemail_lm_confirm' => $token], home_url('/'));
        $first_name = empty($data['first_name']) ? __('there', 'dp-email-newsletter') : $data['first_name'];

        $subject = __('Confirm your email to unlock your download', 'dp-email-newsletter');
        $message = $this->load_email_template('lead-magnet-confirmation', [
            'header'           => $this->build_transactional_header(),
            'footer'           => $this->build_transactional_footer(),
            'title'            => esc_html($subject),
            'first_name'       => esc_html($first_name),
            'confirmation_url' => esc_url($confirmation_url),
            'button_text'      => esc_html__('Confirm &amp; download', 'dp-email-newsletter'),
        ]);

        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            \sprintf('From: %s <%s>', $from_name, $from_email),
            \sprintf('Reply-To: %s <%s>', $from_name, $from_email),
        ];

        if (!wp_mail($data['email'], $subject, $message, $headers)) {
            $this->logger->error('Lead magnet: confirmation email failed', ['subscriber_id' => $subscriber_id]);
        }
    }

    private function get_client_ip(): string
    {
        return isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR'])) : '';
    }

    public function handle_download_request(): void
    {
        $download = isset($_GET['dpemail_download']) ? sanitize_text_field(wp_unslash($_GET['dpemail_download'])) : '';
        $confirm  = isset($_GET['dpemail_lm_confirm']) ? sanitize_text_field(wp_unslash($_GET['dpemail_lm_confirm'])) : '';

        if ($download !== '') {
            $this->serve_download($download);
        } elseif ($confirm !== '') {
            $this->confirm_and_serve($confirm);
        }
    }

    private function serve_download(string $token): void
    {
        $hit = $this->tokens->find(LeadMagnetTokenStore::download_key($token));
        if (!$hit || !LeadMagnetTokenStore::is_valid($hit['record'])) {
            $this->render_standalone_page(
                __('Link expired or invalid', 'dp-email-newsletter'),
                'error',
                __('This download link is no longer valid. Please request the download again.', 'dp-email-newsletter'),
            );
        }

        $record = $hit['record'];
        $record['downloaded_at'] = time();
        $this->tokens->store($hit['subscriber_id'], LeadMagnetTokenStore::download_key($token), $record);

        $url = wp_get_attachment_url((int) $record['attachment_id']);
        if (!$url) {
            $this->render_standalone_page(
                __('File unavailable', 'dp-email-newsletter'),
                'error',
                __('The requested file could not be found. Please contact us.', 'dp-email-newsletter'),
            );
        }

        // Trusted attachment URL (not user input). Use wp_redirect, not wp_safe_redirect,
        // so offload/CDN hosts outside allowed_redirect_hosts are not silently dropped.
        wp_redirect($url, 302);
        exit;
    }

    private function confirm_and_serve(string $token): void
    {
        $confirm_key = LeadMagnetTokenStore::confirm_key($token);
        $hit = $this->tokens->find($confirm_key);

        // Idempotent repeat clicks: if already confirmed+promoted, fall through to the download record.
        if (!$hit) {
            $this->serve_download($token);
            return;
        }

        if (!LeadMagnetTokenStore::is_valid($hit['record'])) {
            $this->render_standalone_page(
                __('Link expired', 'dp-email-newsletter'),
                'error',
                __('This confirmation link has expired. Please request the download again.', 'dp-email-newsletter'),
            );
        }

        $record = $hit['record'];

        // Resolve the file BEFORE writing any state, so a missing attachment leaves the
        // confirm token intact and the user can retry once the file is restored.
        $url = wp_get_attachment_url((int) $record['attachment_id']);
        if (!$url) {
            $this->render_standalone_page(
                __('File unavailable', 'dp-email-newsletter'),
                'error',
                __('The requested file could not be found. Please contact us.', 'dp-email-newsletter'),
            );
        }

        // Delivery will succeed — now commit. Activate the subscriber WITHOUT touching the
        // shared confirmation_token column, promote the record, and drop the confirm row.
        // Promote to active only if the visitor consented. Legacy tokens predating
        // this flag default to true so in-flight confirmations complete as before.
        if ($record['subscribed'] ?? true) {
            $this->subscriber_manager->update_subscriber($hit['subscriber_id'], ['status' => 'active']);
        }
        $record['downloaded_at'] = time();
        $this->tokens->store($hit['subscriber_id'], LeadMagnetTokenStore::download_key($token), $record);
        $this->tokens->delete($confirm_key);

        wp_redirect($url, 302);
        exit;
    }

    private function render_standalone_page(string $title, string $status_class, string $message): void
    {
        $site_name = get_bloginfo('name');
        $home_url = esc_url(home_url());
        $bg_color = $status_class === 'success' ? '#d4edda' : '#f8d7da';
        $text_color = $status_class === 'success' ? '#155724' : '#721c24';

        header('Content-Type: text/html; charset=utf-8');
        if ($status_class === 'error') {
            http_response_code(410);
        }

        echo '<!DOCTYPE html><html lang="' . esc_attr(get_bloginfo('language')) . '"><head>';
        echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
        echo '<title>' . esc_html($title) . ' &mdash; ' . esc_html($site_name) . '</title>';
        echo '<style>body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;display:flex;justify-content:center;align-items:center;min-height:100vh;margin:0;background:#f5f5f5;color:#333}.card{background:#fff;border-radius:8px;box-shadow:0 2px 10px rgba(0,0,0,.1);padding:40px;max-width:480px;text-align:center}.badge{display:inline-block;padding:8px 16px;border-radius:4px;margin-bottom:20px;font-size:14px}a.home{display:inline-block;margin-top:20px;color:#0073aa;text-decoration:none}</style>';
        echo '</head><body><div class="card">';
        echo '<div class="badge" style="background:' . $bg_color . ';color:' . $text_color . '">' . esc_html($title) . '</div>';
        echo '<p>' . esc_html($message) . '</p>';
        echo '<a class="home" href="' . $home_url . '">' . esc_html__('Return to homepage', 'dp-email-newsletter') . '</a>';
        echo '</div></body></html>';
        exit;
    }
}
