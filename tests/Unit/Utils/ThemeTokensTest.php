<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Utils;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Utils\ThemeTokens;
use PHPUnit\Framework\TestCase;

final class ThemeTokensTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        // No settings, no theme: every token falls to its canonical value.
        Functions\when('get_option')->justReturn([]);
        Functions\when('get_bloginfo')->justReturn('6.5');
        Functions\when('wp_get_global_styles')->justReturn([]);
        Functions\when('wp_get_global_settings')->justReturn([]);
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_every_token_resolves_to_a_hex_colour(): void
    {
        foreach (ThemeTokens::TOKENS as $token) {
            self::assertMatchesRegularExpression(
                '/^#[0-9a-f]{6}$/i',
                ThemeTokens::global()->get($token),
                "Token {$token} did not resolve to a hex colour"
            );
        }
    }

    public function test_tokens_resolve_to_their_defaults_when_the_theme_supplies_nothing(): void
    {
        $tokens = ThemeTokens::global();

        // Eight tokens bottom out at CANONICAL. body_background and footer_background
        // do not: they derive from content_background, so derivation is what resolves
        // them and their CANONICAL entries are only a contract guard for the case where
        // deriveSurround() returns null. Task 8's migration compares against
        // ThemeInheritDecision::LEGACY_DEFAULTS, not against CANONICAL, so pinning the
        // derived values here does not affect it.
        self::assertSame('#0073aa', $tokens->get('button_background'));
        self::assertSame('#ffffff', $tokens->get('button_text'));
        self::assertSame('#333333', $tokens->get('text'));
        self::assertSame('#ffffff', $tokens->get('content_background'));
        self::assertSame('#f0f0f0', $tokens->get('footer_background'));
        self::assertSame('#333333', $tokens->get('footer_text'));
        self::assertSame('#f0f0f0', $tokens->get('body_background'));
        self::assertSame('#0073aa', $tokens->get('link'));
        self::assertSame('#ffffff', $tokens->get('header_background'));
        self::assertSame('#333333', $tokens->get('header_text'));
    }

    public function test_unknown_token_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ThemeTokens::global()->get('not_a_token');
    }

    public function test_resolved_theme_style_wins_over_canonical(): void
    {
        Functions\when('wp_get_global_styles')->alias(
            static fn (array $path = [], array $context = []) => match (implode('.', $path)) {
                'elements.button.color.background' => '#c8102e',
                default => [],
            }
        );

        self::assertSame('#c8102e', ThemeTokens::global()->get('button_background'));
    }

    public function test_palette_probe_is_used_when_theme_style_is_absent(): void
    {
        Functions\when('wp_get_global_settings')->justReturn([
            'color' => ['palette' => ['theme' => [
                ['slug' => 'primary', 'color' => '#004c97'],
                ['slug' => 'base', 'color' => '#fdfdfd'],
            ]]],
        ]);

        $tokens = ThemeTokens::global();

        self::assertSame('#004c97', $tokens->get('button_background'));
        self::assertSame('#fdfdfd', $tokens->get('content_background'));
    }

    public function test_probe_orders_are_per_token_so_tokens_differ(): void
    {
        Functions\when('wp_get_global_settings')->justReturn([
            'color' => ['palette' => ['theme' => [
                ['slug' => 'primary', 'color' => '#004c97'],
                ['slug' => 'contrast', 'color' => '#1a1a1a'],
                ['slug' => 'base', 'color' => '#fdfdfd'],
            ]]],
        ]);

        $tokens = ThemeTokens::global();

        self::assertNotSame(
            $tokens->get('button_background'),
            $tokens->get('text'),
            'A shared probe order would collapse these to the same palette colour'
        );
        self::assertSame('#1a1a1a', $tokens->get('text'));
    }

    public function test_non_opaque_theme_style_falls_through(): void
    {
        Functions\when('wp_get_global_styles')->alias(
            static fn (array $path = [], array $context = []) => match (implode('.', $path)) {
                'elements.button.color.background' => 'rgba(200, 16, 46, 0.4)',
                default => [],
            }
        );

        self::assertSame('#0073aa', ThemeTokens::global()->get('button_background'));
    }

    public function test_wp_below_6_3_does_not_pass_the_transforms_context(): void
    {
        Functions\when('get_bloginfo')->justReturn('6.0');

        $seen = null;
        Functions\when('wp_get_global_styles')->alias(
            static function (array $path = [], array $context = []) use (&$seen) {
                $seen = $context;
                return implode('.', $path) === 'elements.button.color.background' ? '#abcdef' : [];
            }
        );

        self::assertSame('#abcdef', ThemeTokens::global()->get('button_background'));
        self::assertSame([], $seen, 'transforms must not be passed below WP 6.3');
    }

    public function test_header_and_footer_do_not_probe_the_palette(): void
    {
        Functions\when('wp_get_global_settings')->justReturn([
            'color' => ['palette' => ['theme' => [
                ['slug' => 'primary', 'color' => '#004c97'],
                ['slug' => 'base', 'color' => '#fdfdfd'],
            ]]],
        ]);

        $tokens = ThemeTokens::global();

        // theme.json has no header/footer styles, so these inherit content/text.
        self::assertSame($tokens->get('content_background'), $tokens->get('header_background'));
        self::assertSame($tokens->get('text'), $tokens->get('header_text'));
        self::assertSame($tokens->get('text'), $tokens->get('footer_text'));

        // footer_background does NOT inherit — it is derived so the footer band stays
        // visible against the content area, rather than probing the palette.
        self::assertNotSame($tokens->get('content_background'), $tokens->get('footer_background'));
    }

    public function test_body_background_is_derived_from_content_background(): void
    {
        Functions\when('wp_get_global_styles')->alias(
            static fn (array $path = [], array $context = []) => match (implode('.', $path)) {
                'color.background' => '#ffffff',
                default => [],
            }
        );

        $tokens = ThemeTokens::global();

        self::assertSame('#ffffff', $tokens->get('content_background'));
        self::assertNotSame(
            $tokens->get('content_background'),
            $tokens->get('body_background'),
            'An identical surround would make the email container disappear'
        );
    }

    public function test_footer_background_is_derived_so_the_band_stays_visible(): void
    {
        Functions\when('wp_get_global_styles')->alias(
            static fn (array $path = [], array $context = []) => match (implode('.', $path)) {
                'color.background' => '#ffffff',
                default => [],
            }
        );

        $tokens = ThemeTokens::global();

        self::assertNotSame(
            $tokens->get('content_background'),
            $tokens->get('footer_background'),
            'A footer identical to the content area loses the band that separates it'
        );
    }

    public function test_an_admin_override_beats_derivation_for_both_surrounds(): void
    {
        // Without an override both derive to #f0f0f0 from a #ffffff content
        // background, so these two values can only appear if the override wins.
        Functions\when('get_option')->justReturn([
            'default_body_background_color' => '#abcdef',
            'default_footer_background_color' => '#fedcba',
            'theme_inherit' => ['body_background' => false, 'footer_background' => false],
        ]);

        $tokens = ThemeTokens::global();

        self::assertSame('#abcdef', $tokens->get('body_background'));
        self::assertSame('#fedcba', $tokens->get('footer_background'));
    }

    public function test_button_text_is_computed_when_the_probe_fails(): void
    {
        Functions\when('wp_get_global_styles')->alias(
            static fn (array $path = [], array $context = []) => match (implode('.', $path)) {
                'elements.button.color.background' => '#111111',
                default => [],
            }
        );

        // No palette at all, so button_text cannot probe base/background.
        self::assertSame('#ffffff', ThemeTokens::global()->get('button_text'));
    }

    public function test_contrast_guard_stage_one_falls_back_to_canonical(): void
    {
        Functions\when('wp_get_global_styles')->alias(
            static fn (array $path = [], array $context = []) => match (implode('.', $path)) {
                'color.text' => '#f2f2f2',      // illegible on white
                'color.background' => '#ffffff',
                default => [],
            }
        );

        self::assertSame('#333333', ThemeTokens::global()->get('text'));
    }

    public function test_contrast_guard_stage_two_when_canonical_is_also_illegible(): void
    {
        Functions\when('wp_get_global_styles')->alias(
            static fn (array $path = [], array $context = []) => match (implode('.', $path)) {
                'color.text' => '#2b2b2b',      // illegible on a near-black background
                'color.background' => '#111111',
                default => [],
            }
        );

        // Canonical #333333 is also illegible on #111111, so black/white by contrast.
        self::assertSame('#ffffff', ThemeTokens::global()->get('text'));
    }

    public function test_admin_override_wins_over_theme_when_inheritance_is_off(): void
    {
        Functions\when('get_option')->justReturn([
            'default_button_background_color' => '#abcdef',
            'theme_inherit' => ['button_background' => false],
        ]);
        Functions\when('wp_get_global_styles')->alias(
            static fn (array $path = [], array $context = []) => match (implode('.', $path)) {
                'elements.button.color.background' => '#c8102e',
                default => [],
            }
        );

        self::assertSame('#abcdef', ThemeTokens::global()->get('button_background'));
    }

    public function test_theme_wins_over_saved_value_when_inheritance_is_on(): void
    {
        Functions\when('get_option')->justReturn([
            'default_button_background_color' => '#abcdef',
            'theme_inherit' => ['button_background' => true],
        ]);
        Functions\when('wp_get_global_styles')->alias(
            static fn (array $path = [], array $context = []) => match (implode('.', $path)) {
                'elements.button.color.background' => '#c8102e',
                default => [],
            }
        );

        self::assertSame('#c8102e', ThemeTokens::global()->get('button_background'));
    }

    public function test_link_aliases_the_saved_button_colour_when_inheritance_is_off(): void
    {
        // Links are styled from default_button_background_color today
        // (Blocks.php:278, PostType.php:2132). A site that customised its button
        // colour renders links in that colour, and upgrading must not change it.
        Functions\when('get_option')->justReturn([
            'default_button_background_color' => '#c8102e',
            'theme_inherit' => ['link' => false],
        ]);

        self::assertSame('#c8102e', ThemeTokens::global()->get('link'));
    }

    public function test_link_falls_back_to_canonical_when_no_button_colour_is_saved(): void
    {
        Functions\when('get_option')->justReturn([
            'theme_inherit' => ['link' => false],
        ]);

        self::assertSame('#0073aa', ThemeTokens::global()->get('link'));
    }

    public function test_link_resolves_from_the_theme_when_inheritance_is_on(): void
    {
        Functions\when('get_option')->justReturn([
            'default_button_background_color' => '#c8102e',
            'theme_inherit' => ['link' => true],
        ]);
        Functions\when('wp_get_global_styles')->alias(
            static fn (array $path = [], array $context = []) => match (implode('.', $path)) {
                'elements.link.color.text' => '#004c97',
                default => [],
            }
        );

        self::assertSame('#004c97', ThemeTokens::global()->get('link'));
    }

    public function test_missing_inherit_map_defaults_to_not_inheriting(): void
    {
        Functions\when('get_option')->justReturn([
            'default_text_color' => '#010101',
        ]);

        self::assertSame('#010101', ThemeTokens::global()->get('text'));
    }

    public function test_an_admin_override_beats_inheritance_for_header_and_footer(): void
    {
        // header_background and footer_text inherit content_background / text when the
        // theme is the only source. An explicitly saved colour must still win, or the
        // admin's choice would be silently discarded.
        Functions\when('get_option')->justReturn([
            'default_header_background_color' => '#abcdef',
            'default_footer_text_color' => '#123456',
        ]);

        $tokens = ThemeTokens::global();

        self::assertSame('#abcdef', $tokens->get('header_background'));
        self::assertSame('#123456', $tokens->get('footer_text'));
    }
}
