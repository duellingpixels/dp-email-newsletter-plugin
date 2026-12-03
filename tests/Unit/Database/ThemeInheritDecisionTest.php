<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Database;

use DpemailWP\Utils\ThemeInheritDecision;
use DpemailWP\Utils\ThemeTokens;
use PHPUnit\Framework\TestCase;

final class ThemeInheritDecisionTest extends TestCase
{
    /** @return array<string,string> */
    private function legacyDefaults(): array
    {
        return [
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
    }

    public function test_all_defaults_enables_inheritance_for_every_token(): void
    {
        $flags = ThemeInheritDecision::decide($this->legacyDefaults());

        self::assertCount(\count(ThemeTokens::TOKENS), $flags);
        foreach (ThemeTokens::TOKENS as $token) {
            self::assertTrue($flags[$token], "Expected {$token} to inherit");
        }
    }

    public function test_one_customised_value_disables_inheritance_for_all_nine(): void
    {
        $settings = $this->legacyDefaults();
        $settings['default_button_background_color'] = '#c8102e';

        $flags = ThemeInheritDecision::decide($settings);

        foreach (ThemeTokens::TOKENS as $token) {
            self::assertFalse($flags[$token], "Expected {$token} not to inherit");
        }
    }

    public function test_missing_keys_are_compared_as_their_displayed_defaults(): void
    {
        $settings = $this->legacyDefaults();
        unset($settings['default_footer_text_color']);

        $flags = ThemeInheritDecision::decide($settings);

        self::assertTrue(
            $flags['footer_text'],
            'A partially populated option is not automatically customised'
        );
    }

    public function test_an_empty_option_counts_as_all_defaults(): void
    {
        $flags = ThemeInheritDecision::decide([]);

        self::assertTrue($flags['button_background']);
    }

    public function test_comparison_is_case_insensitive(): void
    {
        $settings = $this->legacyDefaults();
        $settings['default_button_background_color'] = '#0073AA';

        $flags = ThemeInheritDecision::decide($settings);

        self::assertTrue($flags['button_background']);
    }
}
