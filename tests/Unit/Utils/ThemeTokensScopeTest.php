<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Utils;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Utils\ThemeTokens;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ThemeTokensScopeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        Functions\when('get_option')->justReturn([]);
        Functions\when('get_bloginfo')->justReturn('6.5');
        Functions\when('wp_get_global_styles')->justReturn([]);
        Functions\when('wp_get_global_settings')->justReturn([]);
        Functions\when('get_post_meta')->justReturn([
            'button_background_color' => '#c8102e',
        ]);

        ThemeTokens::flush();
    }

    protected function tearDown(): void
    {
        ThemeTokens::flush();
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_current_outside_a_scope_is_the_global_resolver(): void
    {
        self::assertSame('#0073aa', ThemeTokens::current()->get('button_background'));
    }

    public function test_newsletter_override_wins_over_everything_below_it(): void
    {
        self::assertSame('#c8102e', ThemeTokens::forNewsletter(42)->get('button_background'));
    }

    public function test_scope_makes_the_override_visible_to_current(): void
    {
        $inside = ThemeTokens::withNewsletter(42, static fn () => ThemeTokens::current()->get('button_background'));

        self::assertSame('#c8102e', $inside);
    }

    public function test_scope_is_cleared_after_the_callback_returns(): void
    {
        ThemeTokens::withNewsletter(42, static fn () => null);

        self::assertSame('#0073aa', ThemeTokens::current()->get('button_background'));
    }

    public function test_scope_is_cleared_when_the_callback_throws(): void
    {
        try {
            ThemeTokens::withNewsletter(42, static function (): void {
                throw new RuntimeException('render blew up');
            });
        } catch (RuntimeException) {
            // expected
        }

        self::assertSame(
            '#0073aa',
            ThemeTokens::current()->get('button_background'),
            'A failed render must not leak newsletter context into the next call'
        );
    }

    public function test_an_inner_scope_does_not_clear_the_enclosing_one(): void
    {
        Functions\when('get_post_meta')->alias(
            static fn (int $id, string $key, bool $single = false): array|string => match ($id) {
                42 => ['button_background_color' => '#c8102e'],
                99 => ['button_background_color' => '#004c97'],
                default => '',
            }
        );

        $seen = ThemeTokens::withNewsletter(42, static function (): array {
            $inner = ThemeTokens::withNewsletter(
                99,
                static fn (): string => ThemeTokens::current()->get('button_background')
            );

            // The outer newsletter must still be in effect once the inner scope exits.
            // A `finally` that nulled the scope instead of restoring it would return
            // the global value here.
            return [$inner, ThemeTokens::current()->get('button_background')];
        });

        self::assertSame(['#004c97', '#c8102e'], $seen);
    }

    public function test_a_newsletter_override_beats_inheritance_for_header(): void
    {
        Functions\when('get_post_meta')->justReturn([
            'header_background_color' => '#fedcba',
        ]);

        self::assertSame('#fedcba', ThemeTokens::forNewsletter(42)->get('header_background'));
    }
}
