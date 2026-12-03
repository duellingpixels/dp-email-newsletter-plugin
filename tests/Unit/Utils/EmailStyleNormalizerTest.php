<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Utils;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Utils\EmailStyleNormalizer;
use PHPUnit\Framework\TestCase;

final class EmailStyleNormalizerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        // theme.json presets, in the origin-keyed shape wp_get_global_settings() returns
        Functions\when('wp_get_global_settings')->justReturn([
            'color' => [
                'palette' => [
                    'default' => [
                        ['slug' => 'black', 'color' => '#000000'],
                    ],
                    'theme' => [
                        ['slug' => 'primary', 'color' => '#123456'],
                        ['slug' => 'accent', 'color' => 'rgb(200, 10, 10)'],
                    ],
                ],
            ],
            'spacing' => [
                'spacingSizes' => [
                    'theme' => [
                        ['slug' => '50', 'size' => '1.5rem'],
                        ['slug' => '70', 'size' => '48px'],
                    ],
                ],
            ],
            'typography' => [
                'fontSizes' => [
                    'theme' => [
                        ['slug' => 'large', 'size' => '24px'],
                    ],
                ],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    // ─── Part 1: preset custom-property resolution ───

    public function test_resolves_spacing_preset_var_to_literal(): void
    {
        $html = '<figure style="margin-top: var(--wp--preset--spacing--70);">x</figure>';
        $out = EmailStyleNormalizer::resolvePresetVars($html);

        self::assertStringContainsString('margin-top: 48px', $out);
        self::assertStringNotContainsString('var(', $out);
    }

    public function test_resolves_colour_and_font_size_preset_vars(): void
    {
        $html = '<p style="color:var(--wp--preset--color--primary);font-size:var(--wp--preset--font-size--large)">x</p>';
        $out = EmailStyleNormalizer::resolvePresetVars($html);

        self::assertStringContainsString('color:#123456', $out);
        self::assertStringContainsString('font-size:24px', $out);
    }

    public function test_resolves_default_origin_presets_and_respects_theme_override(): void
    {
        $html = '<p style="color:var(--wp--preset--color--black)">x</p>';
        $out = EmailStyleNormalizer::resolvePresetVars($html);

        self::assertStringContainsString('color:#000000', $out);
    }

    public function test_resolves_serialised_var_preset_pipe_syntax(): void
    {
        $html = '<div style="padding-top:var:preset|spacing|50">x</div>';
        $out = EmailStyleNormalizer::resolvePresetVars($html);

        self::assertStringContainsString('padding-top:1.5rem', $out);
    }

    public function test_unknown_preset_var_falls_back_to_declared_fallback(): void
    {
        $html = '<p style="margin:var(--wp--preset--spacing--999, 12px)">x</p>';
        $out = EmailStyleNormalizer::resolvePresetVars($html);

        self::assertStringContainsString('margin:12px', $out);
    }

    public function test_unknown_preset_var_without_fallback_is_dropped_not_left_as_var(): void
    {
        $html = '<p style="margin-top:var(--wp--preset--spacing--999);color:#333">x</p>';
        $out = EmailStyleNormalizer::resolvePresetVars($html);

        // An unresolvable var() is worse than nothing in email — it must not survive
        self::assertStringNotContainsString('var(', $out);
        self::assertStringContainsString('color:#333', $out);
    }

    public function test_non_preset_custom_properties_are_left_alone(): void
    {
        $html = '<p style="color:var(--my-brand-colour)">x</p>';
        $out = EmailStyleNormalizer::resolvePresetVars($html);

        self::assertStringContainsString('var(--my-brand-colour)', $out);
    }

    // ─── Part 2: generated preset stylesheet ───

    public function test_builds_stylesheet_covering_core_preset_classes(): void
    {
        $css = EmailStyleNormalizer::buildPresetStylesheet();

        self::assertStringContainsString('.has-primary-color{color:#123456}', $css);
        self::assertStringContainsString('.has-primary-background-color{background-color:#123456}', $css);
        self::assertStringContainsString('.has-large-font-size{font-size:24px}', $css);
    }

    public function test_stylesheet_covers_alignment_classes(): void
    {
        $css = EmailStyleNormalizer::buildPresetStylesheet();

        self::assertStringContainsString('.aligncenter', $css);
        self::assertStringContainsString('.alignright', $css);
        self::assertStringContainsString('.alignleft', $css);
    }

    // ─── Part 3: spacer / separator conversion ───

    public function test_converts_spacer_to_table_with_explicit_height(): void
    {
        $html = '<div style="height:100px" aria-hidden="true" class="wp-block-spacer"></div>';
        $out = EmailStyleNormalizer::convertSpacersAndSeparators($html);

        self::assertStringNotContainsString('wp-block-spacer', $out);
        self::assertStringContainsString('<table', $out);
        self::assertStringContainsString('height:100px', $out);
        self::assertStringContainsString('line-height:100px', $out);
        self::assertStringContainsString('&nbsp;', $out);
    }

    public function test_spacer_without_height_uses_core_default(): void
    {
        $html = '<div aria-hidden="true" class="wp-block-spacer"></div>';
        $out = EmailStyleNormalizer::convertSpacersAndSeparators($html);

        self::assertStringContainsString('height:100px', $out);
    }

    public function test_spacer_resolves_preset_height(): void
    {
        $html = '<div style="height:var(--wp--preset--spacing--70)" class="wp-block-spacer"></div>';
        $out = EmailStyleNormalizer::convertSpacersAndSeparators(
            EmailStyleNormalizer::resolvePresetVars($html)
        );

        self::assertStringContainsString('height:48px', $out);
    }

    public function test_converts_separator_to_bordered_table(): void
    {
        $html = '<hr class="wp-block-separator has-alpha-channel-opacity"/>';
        $out = EmailStyleNormalizer::convertSpacersAndSeparators($html);

        self::assertStringNotContainsString('<hr', $out);
        self::assertStringContainsString('<table', $out);
        self::assertStringContainsString('border-top:', $out);
    }

    public function test_wide_separator_spans_full_width(): void
    {
        $html = '<hr class="wp-block-separator is-style-wide"/>';
        $out = EmailStyleNormalizer::convertSpacersAndSeparators($html);

        self::assertStringContainsString('width="100%"', $out);
    }

    public function test_default_separator_is_narrow_and_centred(): void
    {
        $html = '<hr class="wp-block-separator"/>';
        $out = EmailStyleNormalizer::convertSpacersAndSeparators($html);

        self::assertStringContainsString('width="100"', $out);
        self::assertStringContainsString('margin:0 auto', $out);
    }

    public function test_separator_uses_inline_colour_when_present(): void
    {
        $html = '<hr class="wp-block-separator" style="background-color:#ff0000;color:#ff0000"/>';
        $out = EmailStyleNormalizer::convertSpacersAndSeparators($html);

        self::assertStringContainsString('#ff0000', $out);
    }

    public function test_separator_uses_preset_colour_class(): void
    {
        $html = '<hr class="wp-block-separator has-primary-color"/>';
        $out = EmailStyleNormalizer::convertSpacersAndSeparators($html);

        self::assertStringContainsString('#123456', $out);
    }

    public function test_leaves_unrelated_html_untouched(): void
    {
        $html = '<p>Hello</p><table><tr><td>keep</td></tr></table>';
        $out = EmailStyleNormalizer::convertSpacersAndSeparators($html);

        self::assertSame($html, $out);
    }

    public function test_does_not_mangle_unsubscribe_tokens(): void
    {
        $html = '<a href="{{UNSUBSCRIBE_URL}}">Unsubscribe</a><hr class="wp-block-separator"/>';
        $out = EmailStyleNormalizer::convertSpacersAndSeparators(
            EmailStyleNormalizer::resolvePresetVars($html)
        );

        self::assertStringContainsString('{{UNSUBSCRIBE_URL}}', $out);
    }

    public function test_append_declaration_inserts_a_separator_when_the_style_is_unterminated(): void
    {
        // The live bug: apply_core_block_email_styles builds `margin-bottom: 10px` with
        // no trailing `;`, then a later pass appended ` text-align: center;` directly,
        // producing the invalid `margin-bottom: 10px text-align: center;`.
        self::assertSame(
            'margin-top: 10px; margin-bottom: 10px; text-align: center;',
            EmailStyleNormalizer::appendDeclaration('margin-top: 10px; margin-bottom: 10px', 'text-align: center;')
        );
    }

    public function test_append_declaration_does_not_double_the_separator(): void
    {
        self::assertSame(
            'color: #333; text-align: center;',
            EmailStyleNormalizer::appendDeclaration('color: #333;', 'text-align: center;')
        );
    }

    public function test_append_declaration_returns_the_declaration_when_the_style_is_empty(): void
    {
        self::assertSame(
            'text-align: center;',
            EmailStyleNormalizer::appendDeclaration('', 'text-align: center;')
        );
    }

    public function test_append_declaration_returns_the_style_when_the_declaration_is_empty(): void
    {
        self::assertSame(
            'color: #333',
            EmailStyleNormalizer::appendDeclaration('color: #333', '')
        );
    }

    public function test_append_declaration_tolerates_trailing_whitespace_and_semicolons(): void
    {
        self::assertSame(
            'padding: 30px; text-align: center;',
            EmailStyleNormalizer::appendDeclaration('padding: 30px;  ', 'text-align: center;')
        );
    }
}
