<?php

declare(strict_types=1);

namespace DpemailWP\Utils;

/**
 * Shared transactional email header and footer builder.
 *
 * Reads global design settings (dpemail_wp_settings) and returns
 * email-safe HTML. Used by ContactForm and WeeklySummary so the
 * logic lives in one place.
 */
class EmailTemplate
{
    public static function transactional_header(): string
    {
        $settings      = get_option('dpemail_wp_settings', []);
        $header_type   = $settings['default_header_type']             ?? 'text';
        $logo_url      = $settings['default_logo_url']                ?? '';
        $logo_height   = \intval($settings['default_logo_max_height'] ?? 60);
        $logo_align    = \in_array($settings['default_logo_alignment'] ?? 'center', ['left', 'center', 'right'], true)
                         ? ($settings['default_logo_alignment'] ?? 'center')
                         : 'center';
        $bg_color      = ThemeTokens::global()->get('header_background');
        $text_color    = ThemeTokens::global()->get('header_text');
        $text_size     = \intval($settings['default_header_text_size'] ?? 24);
        $site_name     = get_bloginfo('name');

        $show_logo = \in_array($header_type, ['logo', 'logo_text'], true) && $logo_url !== '';
        $show_text = \in_array($header_type, ['text', 'logo_text'], true) || !$show_logo;

        $align_map = [
            'left'   => ['align' => 'left',   'margin' => '0 auto 0 0'],
            'center' => ['align' => 'center', 'margin' => '0 auto'],
            'right'  => ['align' => 'right',  'margin' => '0 0 0 auto'],
        ];
        $align_data = $align_map[$logo_align];

        $logo_margin_bottom = $show_text ? '10px' : '0';

        $logo_html = '';
        if ($show_logo) {
            $logo_html = \sprintf(
                '<table role="presentation" border="0" cellspacing="0" cellpadding="0" align="%s" style="border-collapse:collapse;margin:%s;margin-bottom:%s;">
                    <tr><td style="padding:0;">
                        <img src="%s" alt="%s" style="display:block;max-height:%dpx;width:auto;height:auto;border:0;outline:none;text-decoration:none;" />
                    </td></tr>
                </table>',
                esc_attr($align_data['align']),
                esc_attr($align_data['margin']),
                esc_attr($logo_margin_bottom),
                esc_url($logo_url),
                esc_attr($site_name),
                $logo_height,
            );
        }

        $text_html = '';
        if ($show_text) {
            $text_html = \sprintf(
                '<h1 style="margin:0;font-size:%dpx;font-weight:bold;color:%s;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,sans-serif;">%s</h1>',
                $text_size,
                esc_attr($text_color),
                esc_html($site_name),
            );
        }

        return \sprintf(
            '<div style="background-color:%s;padding:24px 30px;text-align:%s;border-bottom:1px solid #eee;">%s%s</div>',
            esc_attr($bg_color),
            esc_attr($logo_align),
            $logo_html,
            $text_html,
        );
    }

    public static function transactional_footer(): string
    {
        $settings   = get_option('dpemail_wp_settings', []);
        $bg_color   = ThemeTokens::global()->get('footer_background');
        $text_color = ThemeTokens::global()->get('footer_text');
        $text_size  = \intval($settings['default_footer_text_size'] ?? 12);
        $site_name  = get_bloginfo('name');
        $site_url   = home_url();

        $address_parts = [];
        if (!empty($settings['store_address_line'])) {
            $address_parts[] = $settings['store_address_line'];
        }
        $city_state_zip = array_filter([
            $settings['store_city']     ?? '',
            $settings['store_state']    ?? '',
            $settings['store_postcode'] ?? '',
        ]);
        if ($city_state_zip !== []) {
            $address_parts[] = implode(', ', $city_state_zip);
        }
        $address = implode(' &bull; ', $address_parts);

        $address_html = $address !== ''
            ? \sprintf('<p style="margin:4px 0 0;font-size:%dpx;color:%s;">%s</p>', $text_size, esc_attr($text_color), $address)
            : '';

        return \sprintf(
            '<div style="background-color:%s;padding:20px 30px;text-align:center;border-top:1px solid #eee;">
                <p style="margin:0;font-size:%dpx;color:%s;">
                    <a href="%s" style="color:%s;text-decoration:none;font-weight:600;">%s</a>
                </p>%s
            </div>',
            esc_attr($bg_color),
            $text_size,
            esc_attr($text_color),
            esc_url($site_url),
            esc_attr($text_color),
            esc_html($site_name),
            $address_html,
        );
    }
}
