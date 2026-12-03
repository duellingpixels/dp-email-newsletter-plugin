<?php

declare(strict_types=1);

namespace DpemailWP\Newsletter;

use DpemailWP\Services\EmailServiceFactory;
use DpemailWP\Utils\EmailStyleNormalizer;
use DpemailWP\Utils\ThemeTokens;

class Blocks
{
    public const DEFAULT_FOOTER_LEGAL_TEXT = 'You received this email because you are subscribed to our newsletter. {{UNSUBSCRIBE}}';

    public static function get_default_footer_legal_text(): string
    {
        $settings = get_option('dpemail_wp_settings', []);
        $text = $settings['default_footer_legal_text'] ?? '';
        return is_string($text) && $text !== '' ? $text : self::DEFAULT_FOOTER_LEGAL_TEXT;
    }

    public function __construct()
    {
        add_action('init', $this->register_blocks(...));
        add_action('enqueue_block_editor_assets', $this->enqueue_block_editor_assets(...));
        add_action('enqueue_block_assets', $this->enqueue_block_iframe_assets(...));
        add_action('rest_api_init', $this->register_rest_routes(...));
        add_filter('render_block', $this->apply_core_block_email_styles(...), 10, 2);
    }

    public function register_blocks(): void
    {
        // Get default settings for consistent defaults
        $settings = get_option('dpemail_wp_settings', []);

        // Register newsletter header block
        register_block_type('dpemail/newsletter-header', [
            'editor_script' => 'dpemail-newsletter-blocks',
            'render_callback' => $this->render_newsletter_header(...),
            'attributes' => [
                'headerType' => [
                    'type'    => 'string',
                    'default' => $settings['default_header_type'] ?? 'text',
                ],
                'logoUrl' => [
                    'type'    => 'string',
                    'default' => $settings['default_logo_url'] ?? '',
                ],
                'title' => [
                    'type' => 'string',
                    'default' => get_bloginfo('name'),
                ],
                'backgroundColor' => [
                    'type' => 'string',
                    'default' => ThemeTokens::global()->get('header_background'),
                ],
                'textColor' => [
                    'type' => 'string',
                    'default' => ThemeTokens::global()->get('header_text'),
                ],
                'textSize' => [
                    'type' => 'number',
                    'default' => $settings['default_header_text_size'] ?? 24,
                ],
                'logoMaxHeight' => ['type' => 'number', 'default' => $settings['default_logo_max_height'] ?? 60],
                'logoAlignment' => ['type' => 'string', 'default' => $settings['default_logo_alignment'] ?? 'center'],
                'padding' => ['type' => 'number', 'default' => 20],
                'marginTop' => ['type' => 'number', 'default' => 0],
                'marginBottom' => ['type' => 'number', 'default' => 0],
                'borderWidth' => ['type' => 'number', 'default' => 0],
                'borderColor' => ['type' => 'string', 'default' => '#000000'],
                'borderRadius' => ['type' => 'number', 'default' => 0],
                'shadowPreset' => ['type' => 'string', 'default' => 'none'],
            ],
        ]);

        // Register email-specific layout blocks
        register_block_type('dpemail/email-columns', [
            'editor_script' => 'dpemail-newsletter-blocks',
            'render_callback' => $this->render_email_columns(...),
            'attributes' => [
                'columns' => [
                    'type' => 'number',
                    'default' => 2,
                ],
                'columnGap' => [
                    'type' => 'number',
                    'default' => 20,
                ],
                'backgroundColor' => [
                    'type' => 'string',
                    'default' => 'transparent',
                ],
                'padding' => [
                    'type' => 'number',
                    'default' => 10,
                ],
                'marginTop' => ['type' => 'number', 'default' => 20],
                'marginBottom' => ['type' => 'number', 'default' => 20],
                'borderWidth' => ['type' => 'number', 'default' => 0],
                'borderColor' => ['type' => 'string', 'default' => '#000000'],
                'borderRadius' => ['type' => 'number', 'default' => 0],
                'shadowPreset' => ['type' => 'string', 'default' => 'none'],
            ],
        ]);

        register_block_type('dpemail/email-grid', [
            'editor_script' => 'dpemail-newsletter-blocks',
            'render_callback' => $this->render_email_grid(...),
            'attributes' => [
                'columns' => [
                    'type' => 'number',
                    'default' => 3,
                ],
                'gap' => [
                    'type' => 'number',
                    'default' => 15,
                ],
                'backgroundColor' => [
                    'type' => 'string',
                    'default' => 'transparent',
                ],
                'padding' => ['type' => 'number', 'default' => 15],
                'marginTop' => ['type' => 'number', 'default' => 20],
                'marginBottom' => ['type' => 'number', 'default' => 20],
                'borderWidth' => ['type' => 'number', 'default' => 0],
                'borderColor' => ['type' => 'string', 'default' => '#000000'],
                'borderRadius' => ['type' => 'number', 'default' => 0],
                'shadowPreset' => ['type' => 'string', 'default' => 'none'],
            ],
        ]);

        register_block_type('dpemail/email-container', [
            'editor_script' => 'dpemail-newsletter-blocks',
            'render_callback' => $this->render_email_container(...),
            'attributes' => [
                'backgroundColor' => [
                    'type' => 'string',
                    'default' => 'transparent',
                ],
                'padding' => [
                    'type' => 'number',
                    'default' => 20,
                ],
                'borderRadius' => [
                    'type' => 'number',
                    'default' => 0,
                ],
                'borderColor' => [
                    'type' => 'string',
                    'default' => 'transparent',
                ],
                'borderWidth' => [
                    'type' => 'number',
                    'default' => 0,
                ],
                'marginTop' => ['type' => 'number', 'default' => 20],
                'marginBottom' => ['type' => 'number', 'default' => 20],
                'shadowPreset' => ['type' => 'string', 'default' => 'none'],
            ],
        ]);

        // Register newsletter footer block
        register_block_type('dpemail/newsletter-footer', [
            'editor_script' => 'dpemail-newsletter-blocks',
            'render_callback' => $this->render_newsletter_footer(...),
            'attributes' => [
                'companyName' => [
                    'type' => 'string',
                    'default' => get_bloginfo('name'),
                ],
                'address' => [
                    'type' => 'string',
                    'default' => '',
                ],
                'websiteUrl' => [
                    'type' => 'string',
                    'default' => home_url(),
                ],
                'socialLinks' => [
                    'type' => 'array',
                    'default' => [],
                ],
                'backgroundColor' => [
                    'type' => 'string',
                    'default' => ThemeTokens::global()->get('footer_background'),
                ],
                'textColor' => [
                    'type' => 'string',
                    'default' => ThemeTokens::global()->get('footer_text'),
                ],
                'textSize' => [
                    'type' => 'number',
                    'default' => $settings['default_footer_text_size'] ?? 12,
                ],
                'padding' => ['type' => 'number', 'default' => 30],
                'marginTop' => ['type' => 'number', 'default' => 30],
                'marginBottom' => ['type' => 'number', 'default' => 0],
                'borderWidth' => ['type' => 'number', 'default' => 0],
                'borderColor' => ['type' => 'string', 'default' => '#000000'],
                'borderRadius' => ['type' => 'number', 'default' => 0],
                'shadowPreset' => ['type' => 'string', 'default' => 'none'],
                'legalText' => [
                    'type' => 'string',
                    'default' => '',
                ],
            ],
        ]);

        // Register newsletter button block
        register_block_type('dpemail/newsletter-button', [
            'editor_script' => 'dpemail-newsletter-blocks',
            'render_callback' => $this->render_newsletter_button(...),
            'attributes' => [
                'text' => [
                    'type' => 'string',
                    'default' => __('Click Here', 'dp-email-newsletter'),
                ],
                'url' => [
                    'type' => 'string',
                    'default' => '',
                ],
                'backgroundColor' => [
                    'type' => 'string',
                    'default' => ThemeTokens::global()->get('button_background'),
                ],
                'textColor' => [
                    'type' => 'string',
                    'default' => ThemeTokens::global()->get('button_text'),
                ],
                'borderRadius' => [
                    'type' => 'number',
                    'default' => 4,
                ],
                'alignment' => [
                    'type' => 'string',
                    'default' => 'center',
                ],
                'textSize' => [
                    'type' => 'number',
                    'default' => $settings['default_button_text_size'] ?? 14,
                ],
                'padding' => [
                    'type' => 'number',
                    'default' => $settings['default_button_padding'] ?? 12,
                ],
                'borderWidth' => [
                    'type' => 'number',
                    'default' => 0,
                ],
                'borderColor' => [
                    'type' => 'string',
                    'default' => '#000000',
                ],
                'marginTop' => ['type' => 'number', 'default' => 20],
                'marginBottom' => ['type' => 'number', 'default' => 20],
                'shadowPreset' => ['type' => 'string', 'default' => 'none'],
            ],
        ]);

        // Newsletter Menu Block
        register_block_type('dpemail/newsletter-menu', [
            'editor_script' => 'dpemail-newsletter-blocks',
            'render_callback' => $this->render_newsletter_menu(...),
            'attributes' => [
                'items' => [
                    'type' => 'array',
                    'default' => [],
                ],
                'alignment' => [
                    'type' => 'string',
                    'default' => 'center',
                ],
                'textColor' => [
                    'type' => 'string',
                    'default' => ThemeTokens::global()->get('text'),
                ],
                'linkColor' => [
                    'type' => 'string',
                    'default' => ThemeTokens::global()->get('link'),
                ],
                'fontSize' => [
                    'type' => 'number',
                    'default' => 14,
                ],
                'gap' => [
                    'type' => 'number',
                    'default' => 16,
                ],
                'padding' => ['type' => 'number', 'default' => 0],
                'marginTop' => ['type' => 'number', 'default' => 10],
                'marginBottom' => ['type' => 'number', 'default' => 10],
                'borderWidth' => ['type' => 'number', 'default' => 0],
                'borderColor' => ['type' => 'string', 'default' => '#000000'],
                'borderRadius' => ['type' => 'number', 'default' => 0],
                'shadowPreset' => ['type' => 'string', 'default' => 'none'],
            ],
        ]);

        // Register WooCommerce product blocks if WooCommerce is active
        if (class_exists('WooCommerce')) {
            $this->register_woocommerce_blocks();
        }
    }

    public function enqueue_block_editor_assets(): void
    {
        // Check if we're editing a newsletter
        global $post;
        if (!$post || $post->post_type !== PostType::POST_TYPE) {
            return;
        }

        wp_enqueue_script(
            'dpemail-newsletter-blocks',
            DPEMAIL_WP_URL . 'assets/js/newsletter-blocks.js',
            ['wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-hooks', 'wp-compose'],
            DPEMAIL_WP_VERSION,
            true,
        );

        // Pass data to JavaScript including default colors and provider info
        $settings = get_option('dpemail_wp_settings', []);
        $selected_provider = EmailServiceFactory::get_selected_provider();
        $provider_options = EmailServiceFactory::get_provider_options();
        $provider_display_name = $provider_options[$selected_provider]['display_name'] ?? ucfirst($selected_provider);

        wp_localize_script('dpemail-newsletter-blocks', 'newsletterBlocks', [
            'siteUrl' => home_url(),
            'siteName' => get_bloginfo('name'),
            'adminUrl' => admin_url(),
            'woocommerceActive' => class_exists('WooCommerce'),
            'nonce' => wp_create_nonce('wp_rest'),
            'restUrl' => rest_url('dpemail/v1/'),
            'provider' => $selected_provider,
            'providerName' => $provider_display_name,
            'defaults' => [
                'textColor' => ThemeTokens::global()->get('text'),
                'backgroundColor' => ThemeTokens::global()->get('content_background'),
                'buttonBackgroundColor' => ThemeTokens::global()->get('button_background'),
                'buttonTextColor' => ThemeTokens::global()->get('button_text'),
                'headerBackgroundColor' => ThemeTokens::global()->get('header_background'),
                'headerTextColor' => ThemeTokens::global()->get('header_text'),
                'footerBackgroundColor' => ThemeTokens::global()->get('footer_background'),
                'footerTextColor' => ThemeTokens::global()->get('footer_text'),
                'textSize' => $settings['default_text_size'] ?? 14,
                'buttonTextSize' => $settings['default_button_text_size'] ?? 14,
                'buttonPadding' => $settings['default_button_padding'] ?? 12,
                'headerTextSize' => $settings['default_header_text_size'] ?? 24,
                'footerTextSize' => $settings['default_footer_text_size'] ?? 12,
                'footerLegalText' => self::get_default_footer_legal_text(),
                'headerType'      => $settings['default_header_type'] ?? 'text',
                'logoUrl'         => $settings['default_logo_url'] ?? '',
                'logoMaxHeight'   => $settings['default_logo_max_height'] ?? 60,
                'logoAlignment'   => $settings['default_logo_alignment'] ?? 'center',
            ],
        ]);
    }

    /**
     * Enqueue assets for block iframe (editor preview)
     */
    public function enqueue_block_iframe_assets(): void
    {
        // Check if we're editing a newsletter
        global $post;
        if (!$post || $post->post_type !== PostType::POST_TYPE) {
            return;
        }

        // Only enqueue styles in iframe for block preview
        wp_enqueue_style(
            'dpemail-newsletter-blocks',
            DPEMAIL_WP_URL . 'assets/css/newsletter-blocks.css',
            [],
            DPEMAIL_WP_VERSION,
        );
    }

    /**
     * Apply email dimension/border/shadow styles to core blocks (Group, Heading, Paragraph)
     */
    public function apply_core_block_email_styles($block_content, $block)
    {
        $supported = ['core/group', 'core/heading', 'core/paragraph'];
        if (!\in_array($block['blockName'] ?? '', $supported, true)) {
            return $block_content;
        }

        $attrs = $block['attrs'] ?? [];
        $styles = [];

        $padding = isset($attrs['dpemailPadding']) ? \intval($attrs['dpemailPadding']) : 0;
        if ($padding !== 0) {
            $styles[] = 'padding: ' . $padding . 'px';
        }

        $mt = isset($attrs['dpemailMarginTop']) ? \intval($attrs['dpemailMarginTop']) : 0;
        if ($mt !== 0) {
            $styles[] = 'margin-top: ' . $mt . 'px';
        }

        $mb = isset($attrs['dpemailMarginBottom']) ? \intval($attrs['dpemailMarginBottom']) : 0;
        if ($mb !== 0) {
            $styles[] = 'margin-bottom: ' . $mb . 'px';
        }

        $bw = isset($attrs['dpemailBorderWidth']) ? \intval($attrs['dpemailBorderWidth']) : 0;
        if ($bw > 0) {
            $bc = $attrs['dpemailBorderColor'] ?? '#000000';
            $styles[] = 'border: ' . $bw . 'px solid ' . esc_attr($bc);
        }

        $br = isset($attrs['dpemailBorderRadius']) ? \intval($attrs['dpemailBorderRadius']) : 0;
        if ($br > 0) {
            $styles[] = 'border-radius: ' . $br . 'px';
        }

        $shadow = $attrs['dpemailShadowPreset'] ?? 'none';
        $shadow_map = [
            'small' => '0 1px 3px rgba(0,0,0,0.12)',
            'medium' => '0 2px 8px rgba(0,0,0,0.15)',
            'large' => '0 4px 16px rgba(0,0,0,0.2)',
        ];
        if (isset($shadow_map[$shadow])) {
            $styles[] = 'box-shadow: ' . $shadow_map[$shadow];
        }

        if ($styles === []) {
            return $block_content;
        }

        $style_str = implode('; ', $styles);

        return self::inject_root_style((string) $block_content, $style_str);
    }

    /**
     * Merge inline styles into a block's root element.
     *
     * Deliberately operates on the root opening tag only. The previous implementation
     * tested for `style="` anywhere in the block, so a paragraph containing a styled
     * child — a link, <strong>, <span> — took the "append" branch, whose pattern is
     * anchored to the root tag, matched nothing, and silently returned the content
     * unchanged. Leading whitespace, which render_block output routinely carries,
     * defeated the `^` anchor in the same way. Either case dropped the styles without
     * a trace.
     */
    private static function inject_root_style(string $content, string $style_str): string
    {
        if ($style_str === '' || trim($content) === '') {
            return $content;
        }

        // Root opening tag, tolerating leading whitespace.
        if (preg_match('/^(\s*)(<[a-z][a-z0-9]*\b)([^>]*?)(\/?>)/is', $content, $m) !== 1) {
            return $content;
        }

        [$whole, $lead, $open, $attrs, $close] = $m;

        if (preg_match('/\bstyle\s*=\s*"([^"]*)"/i', $attrs) === 1) {
            $newAttrs = preg_replace_callback(
                '/\bstyle\s*=\s*"([^"]*)"/i',
                static function (array $sm) use ($style_str): string {
                    $existing = trim($sm[1], "; \t\n\r");
                    return 'style="' . ($existing === '' ? $style_str : $existing . '; ' . $style_str) . '"';
                },
                $attrs,
                1
            ) ?? $attrs;
        } else {
            $newAttrs = rtrim($attrs) . ' style="' . $style_str . '"';
        }

        return $lead . $open . $newAttrs . $close . substr($content, \strlen($whole));
    }

    /**
     * Build shared dimension/border/shadow inline CSS from block attributes
     *
     * @param array $attributes Block attributes
     * @param array $skip       Style groups to skip: 'padding', 'border'
     * @return string CSS string (with leading space) or empty string
     */
    private function get_dimension_border_shadow_styles($attributes, array $skip = []): string
    {
        $parts = [];

        if (!\in_array('padding', $skip, true) && isset($attributes['padding'])) {
            $parts[] = 'padding: ' . \intval($attributes['padding']) . 'px';
        }

        $mt = isset($attributes['marginTop']) ? \intval($attributes['marginTop']) : 0;
        if ($mt !== 0) {
            $parts[] = 'margin-top: ' . $mt . 'px';
        }

        $mb = isset($attributes['marginBottom']) ? \intval($attributes['marginBottom']) : 0;
        if ($mb !== 0) {
            $parts[] = 'margin-bottom: ' . $mb . 'px';
        }

        if (!\in_array('border', $skip, true)) {
            $bw = isset($attributes['borderWidth']) ? \intval($attributes['borderWidth']) : 0;
            if ($bw > 0) {
                $parts[] = 'border: ' . $bw . 'px solid ' . esc_attr($attributes['borderColor'] ?? '#000000');
            }

            $br = isset($attributes['borderRadius']) ? \intval($attributes['borderRadius']) : 0;
            if ($br > 0) {
                $parts[] = 'border-radius: ' . $br . 'px';
            }
        }

        $shadow_preset = $attributes['shadowPreset'] ?? 'none';
        $shadow_map = [
            'small' => '0 1px 3px rgba(0,0,0,0.12)',
            'medium' => '0 2px 8px rgba(0,0,0,0.15)',
            'large' => '0 4px 16px rgba(0,0,0,0.2)',
        ];
        if (isset($shadow_map[$shadow_preset])) {
            $parts[] = 'box-shadow: ' . $shadow_map[$shadow_preset];
        }

        return $parts !== [] ? ' ' . implode('; ', $parts) . ';' : '';
    }

    /**
     * Render newsletter header block
     */
    public function render_newsletter_header($attributes): string|false
    {
        $settings = get_option('dpemail_wp_settings', []);

        $header_type   = $attributes['headerType'] ?? ($settings['default_header_type'] ?? 'text');
        if (!\in_array($header_type, ['logo', 'text', 'logo_text'], true)) {
            $header_type = $settings['default_header_type'] ?? 'text';
        }
        $logo_url      = $attributes['logoUrl'] ?? '';
        if ($logo_url === '') {
            $logo_url = $settings['default_logo_url'] ?? '';
        }
        $title         = $attributes['title'] ?? get_bloginfo('name');
        $bg_color      = $attributes['backgroundColor'] ?? ThemeTokens::current()->get('header_background');
        $text_color    = $attributes['textColor'] ?? ThemeTokens::current()->get('header_text');
        $text_size     = $attributes['textSize'] ?? ($settings['default_header_text_size'] ?? 24);
        $padding       = isset($attributes['padding']) ? \intval($attributes['padding']) : 20;
        $logo_max_height = isset($attributes['logoMaxHeight']) ? \intval($attributes['logoMaxHeight']) : ($settings['default_logo_max_height'] ?? 60);
        $logo_alignment  = \in_array($attributes['logoAlignment'] ?? '', ['left', 'center', 'right'], true)
            ? $attributes['logoAlignment']
            : ($settings['default_logo_alignment'] ?? 'center');

        $extra_styles = $this->get_dimension_border_shadow_styles($attributes, ['padding']);

        $align_map = [
            'left'   => ['align' => 'left',   'margin' => '0 auto 0 0'],
            'center' => ['align' => 'center', 'margin' => '0 auto'],
            'right'  => ['align' => 'right',  'margin' => '0 0 0 auto'],
        ];
        $align_data = $align_map[$logo_alignment];

        $show_logo = \in_array($header_type, ['logo', 'logo_text'], true) && $logo_url !== '';
        $show_text = \in_array($header_type, ['text', 'logo_text'], true) || !$show_logo;

        ob_start();
        ?>
        <div class="dpemail-newsletter-header" style="background-color: <?php echo esc_attr($bg_color); ?>; color: <?php echo esc_attr($text_color); ?>; padding: <?php echo $padding; ?>px; text-align: <?php echo esc_attr($logo_alignment); ?>; border-bottom: 1px solid #eee;<?php echo $extra_styles; ?>">
            <?php if ($show_logo): ?>
                <table role="presentation" border="0" cellspacing="0" cellpadding="0" align="<?php echo esc_attr($align_data['align']); ?>" class="newsletter-logo-wrap" style="border-collapse: collapse; margin: <?php echo esc_attr($align_data['margin']); ?>; <?php echo $show_text ? 'margin-bottom: 10px;' : 'margin-bottom: 0;'; ?>">
                    <tr>
                        <td style="padding: 0;">
                            <img src="<?php echo esc_url($logo_url); ?>" alt="<?php echo esc_attr($title); ?>" data-dpemail-logo="1" style="display: block; max-height: <?php echo $logo_max_height; ?>px; width: auto; height: auto; border: 0; outline: none; text-decoration: none;" />
                        </td>
                    </tr>
                </table>
            <?php endif; ?>
            <?php if ($show_text): ?>
            <h1 class="newsletter-title" style="margin: 0; font-size: <?php echo \intval($text_size); ?>px; font-weight: bold; color: <?php echo esc_attr($text_color); ?>;">
                <?php echo esc_html($title); ?>
            </h1>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render newsletter footer block
     */
    public function render_newsletter_footer($attributes): string|false
    {
        $settings = get_option('dpemail_wp_settings', []);
        $company_name = $attributes['companyName'] ?? get_bloginfo('name');
        $address = $attributes['address'] ?? '';
        $website_url = $attributes['websiteUrl'] ?? home_url();

        // If no custom address provided, build address from store settings
        if (empty($address)) {
            $address_parts = [];
            if (!empty($settings['store_address_line'])) {
                $address_parts[] = $settings['store_address_line'];
            }

            $city_state_zip = [];
            if (!empty($settings['store_city'])) {
                $city_state_zip[] = $settings['store_city'];
            }
            if (!empty($settings['store_state'])) {
                $city_state_zip[] = $settings['store_state'];
            }
            if (!empty($settings['store_postcode'])) {
                $city_state_zip[] = $settings['store_postcode'];
            }

            if ($city_state_zip !== []) {
                $address_parts[] = implode(', ', $city_state_zip);
            }

            $address = implode("\n", $address_parts);
        }

        $social_links = $attributes['socialLinks'] ?? [];
        $bg_color = $attributes['backgroundColor'] ?? ThemeTokens::current()->get('footer_background');
        $text_color = $attributes['textColor'] ?? ThemeTokens::current()->get('footer_text');
        $text_size = $attributes['textSize'] ?? ($settings['default_footer_text_size'] ?? 12);
        $padding = isset($attributes['padding']) ? \intval($attributes['padding']) : 30;
        $extra_styles = $this->get_dimension_border_shadow_styles($attributes, ['padding']);

        ob_start();
        ?>
        <div class="dpemail-newsletter-footer" style="background-color: <?php echo esc_attr($bg_color); ?>; color: <?php echo esc_attr($text_color); ?>; padding: <?php echo $padding; ?>px; text-align: center; border-top: 1px solid #eee; font-size: <?php echo \intval($text_size); ?>px;<?php echo $extra_styles; ?>">

            <?php if (!empty($social_links)): ?>
                <div class="newsletter-social-links" style="margin-bottom: 20px;">
                    <?php foreach ($social_links as $link): ?>
                        <?php if (!empty($link['url']) && !empty($link['platform'])): ?>
                            <a href="<?php echo esc_url($link['url']); ?>" style="display: inline-block; margin: 0 10px; color: <?php echo esc_attr($text_color); ?>; text-decoration: none;">
                                <?php echo esc_html($link['platform']); ?>
                            </a>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="newsletter-company-info">
                <p style="margin: 0 0 10px 0; font-weight: bold; font-size: <?php echo \intval($text_size); ?>px; color: <?php echo esc_attr($text_color); ?>;">
                    <?php if ($website_url): ?>
                        <a href="<?php echo esc_url($website_url); ?>" style="color: <?php echo esc_attr($text_color); ?>; text-decoration: none;">
                            <?php echo esc_html($company_name); ?>
                        </a>
                    <?php else: ?>
                        <?php echo esc_html($company_name); ?>
                    <?php endif; ?>
                </p>

                <?php if ($address): ?>
                    <p style="margin: 0 0 15px 0; font-size: <?php echo \intval($text_size); ?>px; color: <?php echo esc_attr($text_color); ?>;">
                        <?php echo nl2br(esc_html($address)); ?>
                    </p>
                <?php endif; ?>
            </div>

            <div class="newsletter-legal-links" style="font-size: <?php echo \intval($text_size - 2); ?>px; margin-top: 20px;">
                <p style="margin: 0; color: <?php echo esc_attr($text_color); ?>;">
                    <?php
                    $legal_text_raw = isset($attributes['legalText']) && is_string($attributes['legalText']) && trim($attributes['legalText']) !== ''
                        ? $attributes['legalText']
                        : self::get_default_footer_legal_text();
                    $unsub_anchor = '<a href="{{UNSUBSCRIBE_URL}}" style="color: ' . esc_attr($text_color) . ';">' . esc_html__('Unsubscribe', 'dp-email-newsletter') . '</a>';
                    $legal_text_escaped = esc_html($legal_text_raw);
                    if (str_contains($legal_text_escaped, '{{UNSUBSCRIBE}}')) {
                        echo str_replace('{{UNSUBSCRIBE}}', $unsub_anchor, $legal_text_escaped);
                    } else {
                        echo $legal_text_escaped . ' ' . $unsub_anchor;
                    }
                    ?>
                </p>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render newsletter button block
     */
    public function render_newsletter_button($attributes): string|false
    {
        $settings = get_option('dpemail_wp_settings', []);
        $text = $attributes['text'] ?? __('Click Here', 'dp-email-newsletter');
        $url = $attributes['url'] ?? '';
        $bg_color = $attributes['backgroundColor'] ?? null;
        if (!$bg_color || $bg_color === '#0073aa') {
            $bg_color = ThemeTokens::current()->get('button_background');
        }

        $text_color = $attributes['textColor'] ?? null;
        if (!$text_color || $text_color === '#ffffff') {
            $text_color = ThemeTokens::current()->get('button_text');
        }
        $border_radius = $attributes['borderRadius'] ?? 4;
        $alignment = $attributes['alignment'] ?? 'center';
        $text_size = $attributes['textSize'] ?? null;
        if (!$text_size || $text_size === 14) {
            $text_size = $settings['default_button_text_size'] ?? 14;
        }

        $padding = $attributes['padding'] ?? null;
        if (!$padding || $padding === 12) {
            $padding = $settings['default_button_padding'] ?? 12;
        }
        $border_width = isset($attributes['borderWidth']) ? \intval($attributes['borderWidth']) : 0;
        $border_color = $attributes['borderColor'] ?? '#000000';
        $align_style = match ($alignment) {
            'left' => 'text-align: left;',
            'right' => 'text-align: right;',
            default => 'text-align: center;',
        };

        ob_start();
        ?>
        <?php
        $btn_margin_top = isset($attributes['marginTop']) ? \intval($attributes['marginTop']) : 20;
        $btn_margin_bottom = isset($attributes['marginBottom']) ? \intval($attributes['marginBottom']) : 20;
        $btn_shadow = $this->get_dimension_border_shadow_styles($attributes, ['padding', 'border']);
        ?>
        <div class="dpemail-newsletter-button" style="margin-top: <?php echo $btn_margin_top; ?>px; margin-bottom: <?php echo $btn_margin_bottom; ?>px; <?php echo $align_style; ?><?php echo $btn_shadow; ?>">
            <a href="<?php echo esc_url($url); ?>" style="display: inline-block; background-color: <?php echo esc_attr($bg_color); ?>; color: <?php echo esc_attr($text_color); ?>; padding: <?php echo \intval($padding); ?>px <?php echo \intval($padding * 2); ?>px; text-decoration: none; border-radius: <?php echo \intval($border_radius); ?>px; font-weight: bold; font-size: <?php echo \intval($text_size); ?>px; <?php echo $border_width > 0 ? 'border: ' . $border_width . 'px solid ' . esc_attr($border_color) . ';' : 'border: none;'; ?>"><?php echo wp_kses($text, ['strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 'br' => [], 'span' => ['style' => true]]); ?></a>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render newsletter menu block as inline list of links
     */
    public function render_newsletter_menu($attributes): string|false
    {
        $items = \is_array($attributes['items'] ?? []) ? $attributes['items'] : [];
        $alignment = $attributes['alignment'] ?? 'center';
        $text_color = $attributes['textColor'] ?? '#333333';
        $link_color = $attributes['linkColor'] ?? '#0073aa';
        $font_size = isset($attributes['fontSize']) ? \intval($attributes['fontSize']) : 14;
        $gap = isset($attributes['gap']) ? \intval($attributes['gap']) : 16;

        if (empty($items)) {
            return '';
        }

        $align_style = 'text-align: ' . ($alignment === 'left' || $alignment === 'right' ? $alignment : 'center') . ';';
        $gap_style = 'margin: 0 ' . \intval($gap / 2) . 'px;';

        ob_start();
        ?>
        <?php
        $menu_padding = isset($attributes['padding']) ? \intval($attributes['padding']) : 0;
        $menu_extra = $this->get_dimension_border_shadow_styles($attributes, ['padding']);
        ?>
        <div class="dpemail-newsletter-menu" style="<?php echo $align_style; ?> font-size: <?php echo $font_size; ?>px; color: <?php echo esc_attr($text_color); ?>;<?php if ($menu_padding !== 0) {
            echo ' padding: ' . $menu_padding . 'px;';
        } ?><?php echo $menu_extra; ?>">
            <?php foreach ($items as $item): if (empty($item['label']) || empty($item['url'])) {
                continue;
            } ?>
                <span style="display: inline-block; <?php echo $gap_style; ?>">
                    <a href="<?php echo esc_url($item['url']); ?>" style="color: <?php echo esc_attr($link_color); ?>; text-decoration: none;"><?php echo esc_html($item['label']); ?></a>
                </span>
            <?php endforeach; ?>
        </div>
        <?php
            return ob_get_clean();
    }

    /**
     * Render email columns block - generates table-based layout
     */
    public function render_email_columns($attributes, $content = '')
    {
        $columns = $attributes['columns'] ?? 2;
        $column_gap = $attributes['columnGap'] ?? 20;
        $bg_color = $attributes['backgroundColor'] ?? 'transparent';
        $padding = isset($attributes['padding']) ? \intval($attributes['padding']) : 10;

        // Process the inner content and convert WordPress columns to email-safe tables
        $inner_content = do_blocks($content);

        // Convert WordPress columns HTML to email-safe table layout
        $inner_content = $this->convert_wp_columns_to_email_tables($inner_content, $column_gap, $padding);
        // Apply image alignment/size rules and cover conversions for email
        $inner_content = $this->postprocess_email_html($inner_content);
        // Ensure Gutenberg text alignment and font sizes are inlined for column content
        $inner_content = $this->inline_text_styles($inner_content);

        // If no columns structure found, wrap in our email table
        if (!str_contains((string) $inner_content, 'dpemail-converted-columns')) {
            $column_width = (100 / $columns) . '%';
            $cell_padding = ($column_gap / 2) . 'px';

            ob_start();
            ?>
            <?php $col_extra = $this->get_dimension_border_shadow_styles($attributes, ['padding']); ?>
            <table class="dpemail-email-columns" style="width: 100%; border-collapse: collapse; background-color: <?php echo esc_attr($bg_color); ?>;<?php echo $col_extra ?: ' margin: 20px 0;'; ?>" cellpadding="0" cellspacing="0">
                <tr>
                    <td style="padding: <?php echo $padding; ?>px;">
                        <?php echo $inner_content; ?>
                    </td>
                </tr>
            </table>
            <?php
            return ob_get_clean();
        }

        return $inner_content;
    }

    /**
     * Convert WordPress columns HTML to email-safe table layout
     */
    private function convert_wp_columns_to_email_tables($content, $column_gap, int $padding)
    {
        // Look for WordPress columns structure
        if (!str_contains((string) $content, 'wp-block-columns')) {
            return $content;
        }

        // Use DOMDocument to parse and convert the columns
        $dom = new \DOMDocument();
        $dom->loadHTML(mb_encode_numericentity($content, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8'), LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

        $xpath = new \DOMXPath($dom);
        $columnBlocks = $xpath->query('//div[contains(@class, "wp-block-columns")]');

        foreach ($columnBlocks as $columnBlock) {
            // Get individual columns
            $individualColumns = $xpath->query('.//div[contains(@class, "wp-block-column")]', $columnBlock);

            if ($individualColumns->length > 0) {
                // Create table structure with responsive adjustments
                $table = $dom->createElement('table');
                $table->setAttribute('class', 'dpemail-converted-columns');

                // Adjust max-width and layout based on column count
                $max_width = $individualColumns->length >= 3 ? '100%' : '600px';
                $table_style = "width: 100%; max-width: {$max_width}; border-collapse: collapse; margin: 20px auto; table-layout: fixed;";

                $table->setAttribute('style', $table_style);
                $table->setAttribute('cellpadding', '0');
                $table->setAttribute('cellspacing', '0');
                $table->setAttribute('role', 'presentation');

                $tr = $dom->createElement('tr');
                $table->appendChild($tr);

                // Calculate optimal column widths for email clients
                $column_count = $individualColumns->length;
                $column_widths = $this->get_email_column_widths($column_count);

                // Adjust cell padding based on column count for better spacing
                if ($column_count >= 3) {
                    $cell_padding = max(3, ($column_gap / 3)) . 'px'; // Reduced padding for 3+ columns
                } else {
                    $cell_padding = max(5, ($column_gap / 2)) . 'px'; // Normal padding for 1-2 columns
                }

                $column_index = 0;
                foreach ($individualColumns as $column) {
                    $td = $dom->createElement('td');

                    // Use optimized widths and email-safe styling
                    $td_style =
                        'width: ' . $column_widths[$column_index] . '; ' .
                        'max-width: ' . $column_widths[$column_index] . '; ' .
                        'vertical-align: top; ' .
                        'padding: ' . $padding . 'px ' . $cell_padding . '; ' .
                        'box-sizing: border-box; ' .
                        'word-wrap: break-word; ' .
                        'overflow-wrap: break-word; ' .
                        'font-size: 14px; ' .
                        'line-height: 1.4;';

                    $td->setAttribute('style', $td_style);
                    $td->setAttribute('valign', 'top'); // Outlook fallback

                    // Move column content to td
                    while ($column->firstChild) {
                        $td->appendChild($column->firstChild);
                    }

                    $tr->appendChild($td);
                    $column_index++;
                }

                // Replace the original columns block with our table
                $columnBlock->parentNode->replaceChild($table, $columnBlock);
            }
        }

        $result = $dom->saveHTML();

        // Only remove empty tbody elements, preserve content
        $result = preg_replace('/<tbody[^>]*>\s*<\/tbody>/', '', $result);

        return $result;
    }

    /**
     * Get optimized column widths for email clients
     */
    private function get_email_column_widths($column_count): array
    {
        switch ($column_count) {
            case 1:
                return ['100%'];
            case 2:
                return ['50%', '50%'];
            case 3:
                // 3 columns: optimized for better display without squashing
                return ['32%', '32%', '32%'];
            case 4:
                // 4 columns: even narrower for better email client compatibility
                return ['24%', '24%', '24%', '24%'];
            default:
                // Fallback for any other number
                $width = floor(96 / $column_count); // Use 96% total to leave space for padding
                $widths = array_fill(0, $column_count, $width . '%');
                return $widths;
        }
    }

    /**
     * Render email grid block - generates table-based grid layout.
     *
     * Each inner block becomes its own table cell; a new row starts after every
     * $columns cells. Short final rows are padded with empty cells so column
     * widths stay consistent across rows.
     */
    public function render_email_grid($attributes, $content = '', ?\WP_Block $block = null): string|false
    {
        $columns = max(1, (int) ($attributes['columns'] ?? 3));
        $gap = $attributes['gap'] ?? 15;
        $bg_color = $attributes['backgroundColor'] ?? 'transparent';

        $column_width = (100 / $columns) . '%';
        $cell_padding = ($gap / 2) . 'px';

        // Render each child block separately so it can be placed in its own cell.
        $items = [];
        $inner_blocks = $block->parsed_block['innerBlocks'] ?? null;
        if (\is_array($inner_blocks) && $inner_blocks !== []) {
            foreach ($inner_blocks as $inner_block) {
                $items[] = $this->prepare_grid_item_html((string) render_block($inner_block));
            }
        } elseif (trim((string) $content) !== '') {
            // No block object (legacy caller): keep the content in a single cell
            // rather than repeating it once per column.
            $items[] = $this->prepare_grid_item_html((string) do_blocks($content));
        }

        $rows = $items === [] ? [] : array_chunk($items, $columns);

        ob_start();
        ?>
        <?php $grid_extra = $this->get_dimension_border_shadow_styles($attributes); ?>
        <table class="dpemail-email-grid" role="presentation" style="width: 100%; border-collapse: collapse; table-layout: fixed; background-color: <?php echo esc_attr($bg_color); ?>;<?php echo $grid_extra ?: ' margin: 20px 0;'; ?>" cellpadding="0" cellspacing="0">
            <?php foreach ($rows as $row): ?>
            <tr>
                <?php for ($i = 0; $i < $columns; $i++): ?>
                <td style="width: <?php echo esc_attr($column_width); ?>; vertical-align: top; padding: <?php echo esc_attr($cell_padding); ?>; text-align: center;">
                    <?php if (isset($row[$i])): ?>
                    <div class="email-grid-item">
                        <?php echo $row[$i]; ?>
                    </div>
                    <?php endif; ?>
                </td>
                <?php endfor; ?>
            </tr>
            <?php endforeach; ?>
        </table>
        <?php
        return ob_get_clean();
    }

    /**
     * Apply the email image/text inlining passes to one grid cell's HTML.
     * Empty cells are returned as-is: the DOM passes reject an empty document.
     */
    private function prepare_grid_item_html(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        // Apply image alignment/size rules and cover conversions for email
        $html = $this->postprocess_email_html($html);
        // Ensure Gutenberg text alignment and font sizes are inlined for grid content
        $html = $this->inline_text_styles($html);

        return (string) $html;
    }

    /**
     * Render email container block - generates table-based container
     */
    public function render_email_container($attributes, $content = ''): string|false
    {
        $bg_color = $attributes['backgroundColor'] ?? 'transparent';
        $padding = $attributes['padding'] ?? 20;
        $border_radius = $attributes['borderRadius'] ?? 0;
        $border_color = $attributes['borderColor'] ?? 'transparent';
        $border_width = $attributes['borderWidth'] ?? 0;

        $border_style = '';
        if ($border_width > 0) {
            $border_style = "border: {$border_width}px solid {$border_color};";
        }

        // Process inner content
        $inner_content = do_blocks($content);
        // Apply image alignment/size rules and cover conversions for email
        $inner_content = $this->postprocess_email_html($inner_content);
        // Ensure Gutenberg text alignment and font sizes are inlined for container content
        $inner_content = $this->inline_text_styles($inner_content);

        ob_start();
        ?>
        <?php $ctr_extra = $this->get_dimension_border_shadow_styles($attributes, ['padding', 'border']); ?>
        <table class="dpemail-email-container" style="width: 100%; border-collapse: collapse; background-color: <?php echo esc_attr($bg_color); ?>; <?php echo esc_attr($border_style); ?> border-radius: <?php echo esc_attr($border_radius); ?>px;<?php echo $ctr_extra ?: ' margin: 20px 0;'; ?>" cellpadding="0" cellspacing="0">
            <tr>
                <td style="padding: <?php echo esc_attr($padding); ?>px;">
                    <?php echo $inner_content; ?>
                </td>
            </tr>
        </table>
        <?php
        return ob_get_clean();
    }

    /**
     * Post-process rendered HTML to enforce email-safe image alignment/sizing and convert unsupported blocks
     */
    private function postprocess_email_html($html): string|array|null
    {
        // An emptied layout block passes '' here; loadHTML('') throws on PHP 8.
        if (trim((string) $html) === '') {
            return '';
        }
        $dom = new \DOMDocument();
        // Suppress errors from malformed HTML fragments
        libxml_use_internal_errors(true);
        $dom->loadHTML(mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8'), LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();

        $this->apply_image_alignment_and_size($dom);
        $this->apply_text_alignment($dom);
        $this->convert_cover_blocks_to_email_safe($dom);

        $result = $dom->saveHTML();
        // Remove empty tbody artifacts
        $result = preg_replace('/<tbody[^>]*>\s*<\/tbody>/', '', $result);
        return $result;
    }

    /** Inline Gutenberg text alignment and font-size classes inside dynamic layouts */
    private function inline_text_styles($html): string|array|int|float|false|null
    {
        if (!$html) {
            return $html;
        }
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML(mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8'), LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();

        $xpath = new \DOMXPath($dom);
        $nodes = $xpath->query('//*[@class]');

        $fontMap = [
            'small' => '13px',
            'medium' => '16px',
            'large' => '24px',
            'x-large' => '32px',
            'xx-large' => '48px',
        ];

        foreach ($nodes as $node) {
            $class = ' ' . trim($node->getAttribute('class')) . ' ';
            $style = $node->getAttribute('style');
            if (str_contains($class, ' has-text-align-center ') && stripos((string) $style, 'text-align') === false) {
                $style = EmailStyleNormalizer::appendDeclaration($style, 'text-align: center;');
            } elseif (str_contains($class, ' has-text-align-right ') && stripos((string) $style, 'text-align') === false) {
                $style = EmailStyleNormalizer::appendDeclaration($style, 'text-align: right;');
            } elseif (str_contains($class, ' has-text-align-left ') && stripos((string) $style, 'text-align') === false) {
                $style = EmailStyleNormalizer::appendDeclaration($style, 'text-align: left;');
            }
            if (preg_match('/has-([a-z\-]+)-font-size/i', $class, $m)) {
                $token = strtolower($m[1]);
                if (isset($fontMap[$token]) && stripos((string) $style, 'font-size') === false) {
                    $style = EmailStyleNormalizer::appendDeclaration($style, 'font-size: ' . $fontMap[$token] . ';');
                }
            }
            if ($style !== $node->getAttribute('style')) {
                $node->setAttribute('style', trim((string) $style));
            }
        }

        $result = $dom->saveHTML();
        return preg_replace('/<tbody[^>]*>\s*<\/tbody>/', '', $result);
    }

    /**
     * Apply alignment (left/center/right/full/wide) and size classes to inline styles for images
     */
    private function apply_image_alignment_and_size(\DOMDocument $dom): void
    {
        $xpath = new \DOMXPath($dom);
        $figures = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " wp-block-image ")]');
        foreach ($figures as $figure) {
            // Determine alignment from classes
            $class = $figure->getAttribute('class');
            $textAlign = '';
            if (str_contains((string) $class, 'aligncenter')) {
                $textAlign = 'center';
            }
            if (str_contains((string) $class, 'alignright')) {
                $textAlign = 'right';
            }
            if (str_contains((string) $class, 'alignleft')) {
                $textAlign = 'left';
            }
            if (str_contains((string) $class, 'alignfull')) {
                $textAlign = 'center';
            }
            if (str_contains((string) $class, 'alignwide')) {
                $textAlign = 'center';
            }

            if ($textAlign !== '' && $textAlign !== '0') {
                $newStyle = trim((string) $figure->getAttribute('style'));
                if ($newStyle !== '' && !str_ends_with($newStyle, ';')) {
                    $newStyle .= ';';
                }
                if (stripos((string) $newStyle, 'text-align') === false) {
                    $newStyle .= ' text-align: ' . $textAlign . ';';
                }
                if (stripos((string) $newStyle, 'margin') === false) {
                    $newStyle .= ' margin: 0;';
                }
                $figure->setAttribute('style', trim((string) $newStyle));
            }

            // Find img inside
            $img = $xpath->query('.//img', $figure)->item(0);
            if ($img) {
                // Terminate the existing declaration before appending to it. Without this,
                // an author style of "width: 200px" became "width: 200px height: auto;" —
                // invalid CSS, so the parser dropped the width and the image fell back to
                // full size. Only visible once author widths stopped being overridden.
                $imgStyle = trim((string) $img->getAttribute('style'));
                if ($imgStyle !== '' && !str_ends_with($imgStyle, ';')) {
                    $imgStyle .= ';';
                }

                // Always ensure responsive
                if (stripos((string) $imgStyle, 'height') === false) {
                    $imgStyle .= ' height: auto;';
                }
                if (stripos((string) $imgStyle, 'display') === false) {
                    $imgStyle .= ' display: inline-block;';
                }
                if (stripos((string) $imgStyle, 'margin') === false) {
                    $imgStyle .= ' margin: 0;';
                }

                // An explicit width — set by resizing the image in the editor, as either
                // an inline style or the width attribute — must win. Appending
                // 'width: 100%' from the size class overrode it and stretched every
                // resized image back to the full column.
                $widthAttr = $img instanceof \DOMElement ? $img->getAttribute('width') : '';
                $hasOwnWidth = preg_match('/(?:^|;)\s*width\s*:/i', (string) $imgStyle) === 1
                    || ($widthAttr !== '' && $widthAttr !== '0');

                // Size classes. These cap the image; they must not force it to fill.
                if ($hasOwnWidth) {
                    if (stripos((string) $imgStyle, 'max-width') === false) {
                        $imgStyle .= ' max-width: 100%;';
                    }
                } elseif (str_contains((string) $class, 'size-thumbnail')) {
                    $imgStyle .= ' max-width: 150px; width: 100%;';
                } elseif (str_contains((string) $class, 'size-medium')) {
                    $imgStyle .= ' max-width: 300px; width: 100%;';
                } elseif (str_contains((string) $class, 'size-large')) {
                    $imgStyle .= ' max-width: 1024px; width: 100%;';
                } elseif (str_contains((string) $class, 'size-full') || str_contains((string) $class, 'alignfull') || str_contains((string) $class, 'alignwide')) {
                    $imgStyle .= ' width: 100%; max-width: 100%;';
                } elseif (stripos((string) $imgStyle, 'max-width') === false) {
                    // Default safe behavior
                    $imgStyle .= ' max-width: 100%;';
                }

                $img->setAttribute('style', trim((string) $imgStyle));
            }
        }
    }

    /**
     * Apply text alignment based on Gutenberg classes to headings and common text elements
     */
    private function apply_text_alignment(\DOMDocument $dom): void
    {
        $xpath = new \DOMXPath($dom);
        $nodes = $xpath->query('//*[contains(@class, "has-text-align-center") or contains(@class, "has-text-align-right") or contains(@class, "has-text-align-left")]');
        foreach ($nodes as $node) {
            $class = $node->getAttribute('class');
            $align = '';
            if (str_contains((string) $class, 'has-text-align-center')) {
                $align = 'center';
            } elseif (str_contains((string) $class, 'has-text-align-right')) {
                $align = 'right';
            } elseif (str_contains((string) $class, 'has-text-align-left')) {
                $align = 'left';
            }
            if ($align !== '' && $align !== '0') {
                $style = $node->getAttribute('style');
                if (stripos((string) $style, 'text-align') === false) {
                    $node->setAttribute('style', EmailStyleNormalizer::appendDeclaration((string) $style, 'text-align: ' . $align . ';'));
                }
            }
        }
    }

    /**
     * Convert core/cover blocks to a simple email-safe structure (image + inner content)
     */
    private function convert_cover_blocks_to_email_safe(\DOMDocument $dom): void
    {
        $xpath = new \DOMXPath($dom);
        $covers = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " wp-block-cover ")]');
        foreach ($covers as $cover) {
            $style = $cover->getAttribute('style');
            $bgUrl = '';
            if ($style && preg_match('/background-image\s*:\s*url\(([^)]+)\)/i', (string) $style, $m)) {
                $bgUrl = trim($m[1], '\"\'');
            }

            // Create email-safe wrapper table
            $table = $dom->createElement('table');
            $table->setAttribute('width', '100%');
            $table->setAttribute('cellpadding', '0');
            $table->setAttribute('cellspacing', '0');
            $table->setAttribute('role', 'presentation');
            $table->setAttribute('style', 'width: 100%; border-collapse: collapse; margin: 20px 0;');

            $tr = $dom->createElement('tr');
            $td = $dom->createElement('td');
            $td->setAttribute('style', 'text-align: center;');

            if ($bgUrl !== '' && $bgUrl !== '0') {
                $img = $dom->createElement('img');
                $img->setAttribute('src', $bgUrl);
                $img->setAttribute('style', 'width: 100%; height: auto; display: block;');
                $td->appendChild($img);
            }

            // Move inner content below the image
            $inner = $xpath->query('.//*[contains(@class, "wp-block-cover__inner-container")]', $cover)->item(0);
            if ($inner) {
                // Wrap inner content
                $innerWrapper = $dom->createElement('div');
                $innerWrapper->setAttribute('style', 'padding: 15px; text-align: center;');
                while ($inner->firstChild) {
                    $innerWrapper->appendChild($inner->firstChild);
                }
                $td->appendChild($innerWrapper);
            }

            $tr->appendChild($td);
            $table->appendChild($tr);

            // Replace original cover
            $cover->parentNode->replaceChild($table, $cover);
        }
    }

    /**
     * Register WooCommerce-specific blocks
     */
    private function register_woocommerce_blocks(): void
    {
        // Product Showcase Block
        register_block_type('dpemail/product-showcase', [
            'editor_script' => 'dpemail-newsletter-blocks',
            'render_callback' => $this->render_product_showcase(...),
            'attributes' => [
                'productId' => [
                    'type' => 'number',
                    'default' => 0,
                ],
                'productName' => [
                    'type' => 'string',
                    'default' => '',
                ],
                'productDescription' => [
                    'type' => 'string',
                    'default' => '',
                ],
                'productImage' => [
                    'type' => 'string',
                    'default' => '',
                ],
                'productPrice' => [
                    'type' => 'string',
                    'default' => '',
                ],
                'productUrl' => [
                    'type' => 'string',
                    'default' => '',
                ],
                'showPrice' => [
                    'type' => 'boolean',
                    'default' => true,
                ],
                'showButton' => [
                    'type' => 'boolean',
                    'default' => true,
                ],
                'buttonText' => [
                    'type' => 'string',
                    'default' => __('Shop Now', 'dp-email-newsletter'),
                ],
                'buttonTextColor' => [
                    'type' => 'string',
                    'default' => ThemeTokens::global()->get('button_text'),
                ],
                'buttonTextSize' => [
                    'type' => 'number',
                    'default' => $settings['default_button_text_size'] ?? 14,
                ],
                'buttonBackgroundColor' => [
                    'type' => 'string',
                    'default' => ThemeTokens::global()->get('button_background'),
                ],
                'priceColor' => [
                    'type' => 'string',
                    'default' => ThemeTokens::global()->get('text'),
                ],
                'backgroundColor' => [
                    'type' => 'string',
                    'default' => ThemeTokens::global()->get('content_background'),
                ],
            ],
        ]);

        // Product Grid Block
        register_block_type('dpemail/product-grid', [
            'editor_script' => 'dpemail-newsletter-blocks',
            'render_callback' => $this->render_product_grid(...),
            'attributes' => [
                'numberOfProducts' => [
                    'type' => 'number',
                    'default' => 4,
                ],
                'columns' => [
                    'type' => 'number',
                    'default' => 2,
                ],
                'category' => [
                    'type' => 'string',
                    'default' => '',
                ],
                'orderBy' => [
                    'type' => 'string',
                    'default' => 'date',
                ],
                'showPrice' => [
                    'type' => 'boolean',
                    'default' => true,
                ],
            ],
        ]);

        // Product Feature Block
        register_block_type('dpemail/product-feature', [
            'editor_script' => 'dpemail-newsletter-blocks',
            'render_callback' => $this->render_product_feature(...),
            'attributes' => [
                'productId' => [
                    'type' => 'number',
                    'default' => 0,
                ],
                'layout' => [
                    'type' => 'string',
                    'default' => 'side-by-side',
                ],
                'showDescription' => [
                    'type' => 'boolean',
                    'default' => true,
                ],
                'showPrice' => [
                    'type' => 'boolean',
                    'default' => true,
                ],
                'backgroundColor' => [
                    'type' => 'string',
                    'default' => ThemeTokens::global()->get('content_background'),
                ],
                'marginTop' => ['type' => 'number', 'default' => 20],
                'marginBottom' => ['type' => 'number', 'default' => 20],
                'borderWidth' => ['type' => 'number', 'default' => 0],
                'borderColor' => ['type' => 'string', 'default' => '#000000'],
                'borderRadius' => ['type' => 'number', 'default' => 8],
                'shadowPreset' => ['type' => 'string', 'default' => 'none'],
            ],
        ]);

        // Sale Banner Block
        register_block_type('dpemail/sale-banner', [
            'editor_script' => 'dpemail-newsletter-blocks',
            'render_callback' => $this->render_sale_banner(...),
            'attributes' => [
                'title' => [
                    'type' => 'string',
                    'default' => __('Special Offer!', 'dp-email-newsletter'),
                ],
                'subtitle' => [
                    'type' => 'string',
                    'default' => __('Limited time only', 'dp-email-newsletter'),
                ],
                'buttonText' => [
                    'type' => 'string',
                    'default' => __('Shop Sale', 'dp-email-newsletter'),
                ],
                'buttonUrl' => [
                    'type' => 'string',
                    'default' => '',
                ],
                'backgroundColor' => [
                    'type' => 'string',
                    'default' => '#e74c3c',
                ],
                'textColor' => [
                    'type' => 'string',
                    'default' => '#ffffff',
                ],
            ],
        ]);
    }

    /**
     * Render product showcase block
     */
    public function render_product_showcase($attributes): string|false
    {
        $settings = get_option('dpemail_wp_settings', []);
        $product_id = $attributes['productId'] ?? 0;
        $product_name = $attributes['productName'] ?? '';
        $product_description = $attributes['productDescription'] ?? '';
        $product_image = $attributes['productImage'] ?? '';
        $product_price = $attributes['productPrice'] ?? '';
        $product_url = $attributes['productUrl'] ?? '';
        $show_price = $attributes['showPrice'] ?? true;
        $show_button = $attributes['showButton'] ?? true;
        $button_text = $attributes['buttonText'] ?? __('Shop Now', 'dp-email-newsletter');
        // Use settings defaults if attribute is missing or matches old hardcoded defaults
        $button_text_color = $attributes['buttonTextColor'] ?? null;
        if (!$button_text_color || $button_text_color === '#ffffff') {
            $button_text_color = ThemeTokens::current()->get('button_text');
        }

        $button_text_size = $attributes['buttonTextSize'] ?? null;
        if (!$button_text_size || $button_text_size === 14) {
            $button_text_size = $settings['default_button_text_size'] ?? 14;
        }

        $button_bg_color = $attributes['buttonBackgroundColor'] ?? null;
        if (!$button_bg_color || $button_bg_color === '#0073aa') {
            $button_bg_color = ThemeTokens::current()->get('button_background');
        }
        $price_color = $attributes['priceColor'] ?? ThemeTokens::current()->get('text');
        $bg_color = $attributes['backgroundColor'] ?? ThemeTokens::current()->get('content_background');

        // If no product ID, show selection message
        if ($product_id <= 0) {
            return '<p>' . __('Please select a product to showcase.', 'dp-email-newsletter') . '</p>';
        }

        // Get product data from WooCommerce
        $product = wc_get_product($product_id);
        if (!$product) {
            return '<p>' . __('Product not found. Please select a different product.', 'dp-email-newsletter') . '</p>';
        }

        // Use fresh product data or stored attributes
        $product_name = $product_name ?: $product->get_name();
        $product_url = $product_url ?: get_permalink($product_id);
        $product_price = $product_price ?: $product->get_price_html();

        // Clean up the price HTML for email-friendly display
        if ($product_price && $product_price === $product->get_price_html()) {
            $product_price = $this->clean_price_html($product);
        }

        // Use the custom description from attributes (pre-filled from product short description when product is selected)

        // Get product image
        if (!$product_image) {
            $image_id = $product->get_image_id();
            $product_image = $image_id ? wp_get_attachment_image_url($image_id, 'large') : wc_placeholder_img_src();
        }

        // Fallback URL if not set
        if (!$product_url && $product_id > 0) {
            $product_url = get_permalink($product_id);
        }

        ob_start();
        ?>
        <?php
        $sc_padding = isset($attributes['padding']) ? \intval($attributes['padding']) : 20;
        $sc_extra = $this->get_dimension_border_shadow_styles($attributes, ['padding']);
        ?>
        <div class="dpemail-product-showcase" style="background-color: <?php echo esc_attr($bg_color); ?>; padding: <?php echo $sc_padding; ?>px; border: 1px solid #eee; text-align: center;<?php echo $sc_extra ?: ' margin: 20px 0; border-radius: 8px;'; ?>">
            <?php if ($product_image): ?>
                <div class="product-image" style="margin-bottom: 15px;">
                    <?php if ($product_url): ?>
                        <a href="<?php echo esc_url($product_url); ?>">
                            <img src="<?php echo esc_url($product_image); ?>" alt="<?php echo esc_attr($product_name); ?>"
                                 style="max-width: 100%; width: 100%; height: auto; display: block; margin: 0 auto;" />
                        </a>
                    <?php else: ?>
                        <img src="<?php echo esc_url($product_image); ?>" alt="<?php echo esc_attr($product_name); ?>"
                             style="max-width: 100%; width: 100%; height: auto; display: block; margin: 0 auto;" />
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <h3 style="margin: 0 0 10px 0; color: #333;">
                <?php if ($product_url): ?>
                    <a href="<?php echo esc_url($product_url); ?>" style="color: #333; text-decoration: none;">
                        <?php echo esc_html($product_name); ?>
                    </a>
                <?php else: ?>
                    <?php echo esc_html($product_name); ?>
                <?php endif; ?>
            </h3>

            <?php if ($product_description): ?>
                <p style="margin: 0 0 15px 0; color: #555; font-size: 14px; line-height: 1.5;">
                    <?php echo esc_html($product_description); ?>
                </p>
            <?php endif; ?>

            <?php if ($show_price && $product_price): ?>
                <div class="product-price" style="font-size: 18px; font-weight: bold; color: <?php echo esc_attr($price_color); ?>; margin-bottom: 15px;">
                    <?php echo wp_kses_post($product_price); ?>
                </div>
            <?php endif; ?>

            <?php if ($show_button && $product_url): ?>
                <div class="product-button">
                    <a href="<?php echo esc_url($product_url); ?>" style="display: inline-block; background-color: <?php echo esc_attr($button_bg_color); ?>; color: <?php echo esc_attr($button_text_color); ?>; font-size: <?php echo \intval($button_text_size); ?>px; padding: 12px 24px; text-decoration: none; border-radius: 4px; font-weight: bold;"><?php echo esc_html($button_text); ?></a>
                </div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render product grid block
     */
    public function render_product_grid($attributes): string|false
    {
        $number_of_products = $attributes['numberOfProducts'] ?? 4;
        $columns = $attributes['columns'] ?? 2;
        $category = $attributes['category'] ?? '';
        $order_by = $attributes['orderBy'] ?? 'date';
        $show_price = $attributes['showPrice'] ?? true;

        $args = [
            'post_type' => 'product',
            'posts_per_page' => $number_of_products,
            'orderby' => $order_by,
            'order' => 'DESC',
            'meta_query' => [
                [
                    'key' => '_visibility',
                    'value' => 'visible',
                    'compare' => '=',
                ],
            ],
        ];

        if ($category) {
            $args['tax_query'] = [
                [
                    'taxonomy' => 'product_cat',
                    'field' => 'slug',
                    'terms' => $category,
                ],
            ];
        }

        $products = get_posts($args);

        if (empty($products)) {
            return '<p>' . __('No products found.', 'dp-email-newsletter') . '</p>';
        }

        $column_width = 100 / $columns;

        ob_start();
        ?>
        <?php
        $pg_padding = isset($attributes['padding']) ? \intval($attributes['padding']) : 0;
        $pg_extra = $this->get_dimension_border_shadow_styles($attributes, ['padding']);
        ?>
        <div class="dpemail-product-grid" style="<?php if ($pg_padding !== 0) {
            echo 'padding: ' . $pg_padding . 'px; ';
        } ?><?php echo $pg_extra ?: 'margin: 20px 0;'; ?>">
            <table style="width: 100%; border-collapse: collapse;">
                <?php
                $i = 0;
        foreach ($products as $product_post) {
            if ($i % $columns === 0) {
                echo '<tr>';
            }

            $product = wc_get_product($product_post->ID);
            $product_url = get_permalink($product_post->ID);
            $image_id = $product->get_image_id();
            $image_url = $image_id ? wp_get_attachment_image_url($image_id, 'thumbnail') : wc_placeholder_img_src();
            ?>
                    <td style="width: <?php echo $column_width; ?>%; vertical-align: top; padding: 10px; text-align: center;">
                        <div class="product-item">
                            <div class="product-image" style="margin-bottom: 10px;">
                                <a href="<?php echo esc_url($product_url); ?>">
                                    <img src="<?php echo esc_url($image_url); ?>" alt="<?php echo esc_attr($product->get_name()); ?>"
                                         style="max-width: 100px; height: auto; display: block; margin: 0 auto;" />
                                </a>
                            </div>

                            <h4 style="margin: 0 0 5px 0; font-size: 14px;">
                                <a href="<?php echo esc_url($product_url); ?>" style="color: #333; text-decoration: none;">
                                    <?php echo esc_html($product->get_name()); ?>
                                </a>
                            </h4>

                            <?php if ($show_price): ?>
                                <div class="product-price" style="font-weight: bold; color: #e74c3c;">
                                    <?php echo $product->get_price_html(); ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </td>
                    <?php

            if (($i + 1) % $columns === 0 || $i === \count($products) - 1) {
                echo '</tr>';
            }
            $i++;
        }
        ?>
            </table>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render product feature block
     */
    public function render_product_feature($attributes): string|false
    {
        $product_id = $attributes['productId'] ?? 0;
        $layout = $attributes['layout'] ?? 'side-by-side';
        $show_description = $attributes['showDescription'] ?? true;
        $show_price = $attributes['showPrice'] ?? true;
        $bg_color = $attributes['backgroundColor'] ?? ThemeTokens::current()->get('content_background');
        $button_bg_color = ThemeTokens::current()->get('button_background');
        $button_text_color = ThemeTokens::current()->get('button_text');

        if (!$product_id) {
            return '<p>' . __('Please select a product to feature.', 'dp-email-newsletter') . '</p>';
        }

        $product = wc_get_product($product_id);
        if (!$product) {
            return '<p>' . __('Product not found.', 'dp-email-newsletter') . '</p>';
        }

        $product_url = get_permalink($product_id);
        $image_id = $product->get_image_id();
        $image_url = $image_id ? wp_get_attachment_image_url($image_id, 'large') : wc_placeholder_img_src();
        $description = $product->get_short_description() ?: wp_trim_words($product->get_description(), 30);

        ob_start();
        ?>
        <?php $pf_extra = $this->get_dimension_border_shadow_styles($attributes, ['padding']); ?>
        <div class="dpemail-product-feature" style="background-color: <?php echo esc_attr($bg_color); ?>; padding: 20px;<?php echo $pf_extra ?: ' margin: 20px 0; border-radius: 8px;'; ?>">
            <?php if ($layout === 'side-by-side'): ?>
                <table style="width: 100%; border-collapse: collapse;">
                    <tr>
                        <td style="width: 50%; vertical-align: top; padding-right: 20px;">
                            <img src="<?php echo esc_url($image_url); ?>" alt="<?php echo esc_attr($product->get_name()); ?>"
                                 style="max-width: 100%; height: auto; display: block;" />
                        </td>
                        <td style="width: 50%; vertical-align: top;">
                            <h2 style="margin: 0 0 15px 0; color: #333;">
                                <a href="<?php echo esc_url($product_url); ?>" style="color: #333; text-decoration: none;">
                                    <?php echo esc_html($product->get_name()); ?>
                                </a>
                            </h2>

                            <?php if ($show_price): ?>
                                <div class="product-price" style="font-size: 24px; font-weight: bold; color: #e74c3c; margin-bottom: 15px;">
                                    <?php echo $product->get_price_html(); ?>
                                </div>
                            <?php endif; ?>

                            <?php if ($show_description && $description): ?>
                                <p style="margin: 0 0 20px 0; line-height: 1.6; color: #555;">
                                    <?php echo esc_html($description); ?>
                                </p>
                            <?php endif; ?>

                            <a href="<?php echo esc_url($product_url); ?>" style="display: inline-block; background-color: <?php echo esc_attr($button_bg_color); ?>; color: <?php echo esc_attr($button_text_color); ?>; padding: 12px 24px; text-decoration: none; border-radius: 4px; font-weight: bold;"><?php _e('View Product', 'dp-email-newsletter'); ?></a>
                        </td>
                    </tr>
                </table>
            <?php else: ?>
                <div style="text-align: center;">
                    <img src="<?php echo esc_url($image_url); ?>" alt="<?php echo esc_attr($product->get_name()); ?>"
                         style="max-width: 100%; width: 100%; height: auto; display: block; margin: 0 auto 20px auto;" />

                    <h2 style="margin: 0 0 15px 0; color: #333;">
                        <a href="<?php echo esc_url($product_url); ?>" style="color: #333; text-decoration: none;">
                            <?php echo esc_html($product->get_name()); ?>
                        </a>
                    </h2>

                    <?php if ($show_price): ?>
                        <div class="product-price" style="font-size: 24px; font-weight: bold; color: #e74c3c; margin-bottom: 15px;">
                            <?php echo $product->get_price_html(); ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($show_description && $description): ?>
                        <p style="margin: 0 0 20px 0; line-height: 1.6; color: #555;">
                            <?php echo esc_html($description); ?>
                        </p>
                    <?php endif; ?>

                    <a href="<?php echo esc_url($product_url); ?>" style="display: inline-block; background-color: <?php echo esc_attr($button_bg_color); ?>; color: <?php echo esc_attr($button_text_color); ?>; padding: 12px 24px; text-decoration: none; border-radius: 4px; font-weight: bold;"><?php _e('View Product', 'dp-email-newsletter'); ?></a>
                </div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render sale banner block
     */
    public function render_sale_banner($attributes): string|false
    {
        $title = $attributes['title'] ?? __('Special Offer!', 'dp-email-newsletter');
        $subtitle = $attributes['subtitle'] ?? __('Limited time only', 'dp-email-newsletter');
        $button_text = $attributes['buttonText'] ?? __('Shop Sale', 'dp-email-newsletter');
        $button_url = $attributes['buttonUrl'] ?? '';
        $bg_color = $attributes['backgroundColor'] ?? '#e74c3c';
        $text_color = $attributes['textColor'] ?? '#ffffff';

        ob_start();
        ?>
        <?php
        $sb_padding = isset($attributes['padding']) ? \intval($attributes['padding']) : 30;
        $sb_extra = $this->get_dimension_border_shadow_styles($attributes, ['padding']);
        ?>
        <div class="dpemail-sale-banner" style="background-color: <?php echo esc_attr($bg_color); ?>; color: <?php echo esc_attr($text_color); ?>; padding: <?php echo $sb_padding; ?>px; text-align: center;<?php echo $sb_extra ?: ' margin: 20px 0; border-radius: 8px;'; ?>">
            <h2 style="margin: 0 0 10px 0; font-size: 28px; font-weight: bold; color: <?php echo esc_attr($text_color); ?>;">
                <?php echo esc_html($title); ?>
            </h2>

            <p style="margin: 0 0 20px 0; font-size: 16px; color: <?php echo esc_attr($text_color); ?>;">
                <?php echo esc_html($subtitle); ?>
            </p>

            <?php if ($button_url): ?>
                <a href="<?php echo esc_url($button_url); ?>"
                   style="display: inline-block; background-color: <?php echo esc_attr($text_color); ?>; color: <?php echo esc_attr($bg_color); ?>; padding: 15px 30px; text-decoration: none; border-radius: 4px; font-weight: bold; font-size: 16px;">
                    <?php echo esc_html($button_text); ?>
                </a>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Register REST API routes for product search
     */
    public function register_rest_routes(): void
    {
        if (!class_exists('WooCommerce')) {
            return;
        }

        register_rest_route('dpemail/v1', '/products/search', [
            'methods' => 'GET',
            'callback' => $this->search_products(...),
            'permission_callback' => $this->check_permissions(...),
            'args' => [
                'search' => [
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                'per_page' => [
                    'default' => 10,
                    'type' => 'integer',
                    'sanitize_callback' => 'absint',
                ],
            ],
        ]);
    }

    /**
     * Check permissions for REST API access
     */
    public function check_permissions()
    {
        return current_user_can('edit_posts');
    }

    /**
     * Search products via REST API
     */
    public function search_products($request)
    {
        $search_term = $request->get_param('search');
        $per_page = max(1, min(50, (int) $request->get_param('per_page')));

        if (\strlen((string) $search_term) < 2) {
            return new \WP_REST_Response([], 200);
        }

        $args = [
            'post_type' => 'product',
            'post_status' => 'publish',
            'posts_per_page' => $per_page,
            's' => $search_term,
        ];

        $products = get_posts($args);

        $results = [];

        foreach ($products as $product_post) {
            $product = wc_get_product($product_post->ID);
            if (!$product) {
                continue;
            }

            $image_id = $product->get_image_id();
            $image_url = $image_id ? wp_get_attachment_image_url($image_id, 'thumbnail') : '';

            $results[] = [
                'id' => $product->get_id(),
                'name' => $product->get_name(),
                'short_description' => $product->get_short_description(),
                'price_html' => $product->get_price_html(),
                'permalink' => get_permalink($product->get_id()),
                'images' => [
                    [
                        'src' => $image_url,
                        'alt' => $product->get_name(),
                    ],
                ],
            ];
        }

        return new \WP_REST_Response($results, 200);
    }

    /**
     * Clean up WooCommerce price HTML for email-friendly display
     */
    private function clean_price_html($product): string
    {
        if (!$product) {
            return '';
        }

        $regular_price = $product->get_regular_price();
        $sale_price = $product->get_sale_price();
        $currency_symbol = get_woocommerce_currency_symbol();

        if ($sale_price && $sale_price < $regular_price) {
            // Product is on sale - show both prices
            return '<span style="text-decoration: line-through; color: #999;">' . $currency_symbol . $regular_price . '</span> ' . $currency_symbol . $sale_price;
        }
        // Regular price only
        return $currency_symbol . $regular_price;
    }
}
