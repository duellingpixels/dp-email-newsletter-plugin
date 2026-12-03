<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Utils;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Utils\EmailStyleNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * Unit normalisation: rem → px and clamp() → a single evaluated value, so Outlook
 * (which ignores clamp() entirely and handles rem poorly) gets something usable.
 */
final class EmailUnitNormalizerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        // 600px email column — the width clamp() is evaluated against
        Functions\when('get_option')->alias(
            static fn ($name, $default = []) => $name === 'dpemail_wp_settings'
                ? ['default_email_width' => 600]
                : $default
        );
        Functions\when('wp_get_global_settings')->justReturn([
            'color' => ['palette' => ['theme' => []]],
            'spacing' => ['spacingSizes' => ['theme' => [['slug' => '70', 'size' => '3.38rem']]]],
            'typography' => ['fontSizes' => ['theme' => [
                ['slug' => 'large', 'size' => 'clamp(22.041px, 1.378rem + ((1vw - 3.2px) * 1.091), 36px)'],
            ]]],
        ]);
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    // ─── rem ───

    public function test_converts_rem_to_px_at_sixteen_pixel_root(): void
    {
        $out = EmailStyleNormalizer::normaliseUnits('<p style="margin-top:3.38rem">x</p>');

        // 3.38 × 16 = 54.08 → 54px
        self::assertStringContainsString('margin-top:54px', $out);
        self::assertStringNotContainsString('rem', $out);
    }

    public function test_leaves_em_untouched(): void
    {
        // em is relative to the element's own font-size — no single multiplier is correct
        $out = EmailStyleNormalizer::normaliseUnits('<p style="padding:2em">x</p>');

        self::assertStringContainsString('2em', $out);
    }

    public function test_leaves_px_untouched(): void
    {
        $out = EmailStyleNormalizer::normaliseUnits('<p style="margin:12px">x</p>');

        self::assertStringContainsString('margin:12px', $out);
    }

    // ─── clamp() ───

    public function test_evaluates_wordpress_fluid_typography_clamp_at_email_width(): void
    {
        $css = 'font-size:clamp(22.041px, 1.378rem + ((1vw - 3.2px) * 1.091), 36px)';
        $out = EmailStyleNormalizer::normaliseUnits('<h2 style="' . $css . '">x</h2>');

        // 1vw at 600px = 6px; (6 - 3.2) × 1.091 = 3.05; + 22.05rem-as-px = 25.10 → 25px
        self::assertStringContainsString('font-size:25px', $out);
        self::assertStringNotContainsString('clamp(', $out);
    }

    public function test_clamps_to_max_when_preferred_exceeds_it(): void
    {
        $out = EmailStyleNormalizer::normaliseUnits('<p style="font-size:clamp(10px, 99rem, 30px)">x</p>');

        self::assertStringContainsString('font-size:30px', $out);
    }

    public function test_clamps_to_min_when_preferred_below_it(): void
    {
        $out = EmailStyleNormalizer::normaliseUnits('<p style="font-size:clamp(20px, 1px, 30px)">x</p>');

        self::assertStringContainsString('font-size:20px', $out);
    }

    public function test_unparseable_clamp_falls_back_to_min(): void
    {
        // Unknown function in the preferred term — min is the safe direction
        $out = EmailStyleNormalizer::normaliseUnits('<p style="font-size:clamp(18px, somefn(1,2), 40px)">x</p>');

        self::assertStringContainsString('font-size:18px', $out);
        self::assertStringNotContainsString('clamp(', $out);
    }

    public function test_wholly_unparseable_clamp_is_left_alone(): void
    {
        $out = EmailStyleNormalizer::normaliseUnits('<p style="font-size:clamp(a, b, c)">x</p>');

        self::assertStringContainsString('clamp(a, b, c)', $out);
    }

    public function test_uses_configured_email_width_not_a_hardcoded_600(): void
    {
        Functions\when('get_option')->alias(
            static fn ($name, $default = []) => $name === 'dpemail_wp_settings'
                ? ['default_email_width' => 1000]
                : $default
        );

        // 1vw at 1000px = 10px; (10 - 3.2) × 1.091 = 7.42; + 22.05 = 29.47 → 29px
        $css = 'font-size:clamp(22.041px, 1.378rem + ((1vw - 3.2px) * 1.091), 36px)';
        $out = EmailStyleNormalizer::normaliseUnits('<h2 style="' . $css . '">x</h2>');

        self::assertStringContainsString('font-size:29px', $out);
    }

    // ─── scoping ───

    public function test_only_touches_style_attributes_not_body_text(): void
    {
        $html = '<p style="margin:1rem">Our margin is 3.38rem wide</p>';
        $out = EmailStyleNormalizer::normaliseUnits($html);

        self::assertStringContainsString('margin:16px', $out);
        // Body copy must be left exactly as written
        self::assertStringContainsString('Our margin is 3.38rem wide', $out);
    }

    public function test_handles_multiple_declarations_in_one_attribute(): void
    {
        $out = EmailStyleNormalizer::normaliseUnits('<p style="margin-top:1rem;font-size:clamp(10px,2rem,40px);color:#333">x</p>');

        self::assertStringContainsString('margin-top:16px', $out);
        self::assertStringContainsString('font-size:32px', $out);
        self::assertStringContainsString('color:#333', $out);
    }

    // ─── integration with the generated stylesheet ───

    public function test_generated_stylesheet_is_unit_normalised(): void
    {
        $css = EmailStyleNormalizer::buildPresetStylesheet();

        self::assertStringContainsString('.has-large-font-size{font-size:25px}', $css);
        self::assertStringNotContainsString('clamp(', $css);
    }

    public function test_preset_var_resolution_yields_normalised_units(): void
    {
        $html = '<figure style="margin-top:var(--wp--preset--spacing--70)">x</figure>';
        $out = EmailStyleNormalizer::normaliseUnits(
            EmailStyleNormalizer::resolvePresetVars($html)
        );

        self::assertStringContainsString('margin-top:54px', $out);
    }
}
