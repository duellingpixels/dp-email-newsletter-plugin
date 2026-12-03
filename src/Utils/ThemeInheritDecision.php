<?php

declare(strict_types=1);

namespace DpemailWP\Utils;

/**
 * The upgrade-time inheritance decision, kept pure so it is testable without a database.
 *
 * One global all-or-nothing decision, not per-token. Per-token migration produces
 * partial restyling — a custom button preserved while backgrounds start tracking the
 * theme — which cannot be reconciled with a byte-identical guarantee.
 */
final class ThemeInheritDecision
{
    /**
     * The values the settings pickers display, which is what an untouched save
     * persisted. Sources: Settings.php:2722-2911.
     *
     * @var array<string,string>
     */
    public const LEGACY_DEFAULTS = [
        'default_text_color' => '#333333',
        'default_background_color' => '#ffffff',
        'default_button_background_color' => '#0073aa',
        'default_button_text_color' => '#ffffff',
        'default_header_background_color' => '#ffffff',
        'default_header_text_color' => '#333333',
        'default_footer_background_color' => '#f8f9fa',
        'default_footer_text_color' => '#666666',
        'default_body_background_color' => '#f4f4f4',
    ];

    /**
     * @param  array<string,mixed> $settings the raw dpemail_wp_settings option
     * @return array<string,bool>  token => inherits
     */
    public static function decide(array $settings): array
    {
        $untouched = true;

        foreach (self::LEGACY_DEFAULTS as $key => $default) {
            // A missing key is compared as though it holds its displayed default:
            // that is what the picker would have shown and what the email used.
            $saved = $settings[$key] ?? $default;

            if (!\is_string($saved) || strtolower($saved) !== strtolower($default)) {
                $untouched = false;
                break;
            }
        }

        $flags = [];
        foreach (ThemeTokens::TOKENS as $token) {
            $flags[$token] = $untouched;
        }

        return $flags;
    }
}
