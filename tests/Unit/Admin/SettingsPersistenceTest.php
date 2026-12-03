<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Admin\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsPersistenceTest extends TestCase
{
    private Settings $settings;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        Functions\when('sanitize_text_field')->returnArg();
        Functions\when('sanitize_email')->returnArg();
        Functions\when('is_email')->justReturn(true);
        Functions\when('esc_url_raw')->returnArg();
        Functions\when('get_option')->justReturn([
            'default_button_background_color' => '#c8102e',
            'default_text_color' => '#222222',
        ]);

        $this->settings = new Settings();
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_absent_colour_keys_are_preserved_not_dropped(): void
    {
        // The trailing array_merge in sanitize_settings already preserves keys absent
        // from the POST. Pinned here because the inheritance UI depends on it.
        $result = $this->settings->sanitize_settings([
            'default_text_color' => '#111111',
        ]);

        self::assertSame('#111111', $result['default_text_color']);
        self::assertSame(
            '#c8102e',
            $result['default_button_background_color'],
            'An unsubmitted field must not be deleted from the option'
        );
    }

    public function test_inheritance_flags_are_coerced_to_bool(): void
    {
        $result = $this->settings->sanitize_settings([
            'theme_inherit_submitted' => '1',
            'theme_inherit' => ['button_background' => '1', 'text' => '0'],
        ]);

        self::assertTrue($result['theme_inherit']['button_background']);
        self::assertFalse($result['theme_inherit']['text']);
    }

    public function test_unknown_inheritance_keys_are_rejected(): void
    {
        $result = $this->settings->sanitize_settings([
            'theme_inherit_submitted' => '1',
            'theme_inherit' => ['button_background' => '1', 'not_a_token' => '1'],
        ]);

        self::assertArrayNotHasKey('not_a_token', $result['theme_inherit']);
    }

    public function test_unchecked_inheritance_boxes_become_false(): void
    {
        // Unchecked checkboxes are simply absent from the POST.
        $result = $this->settings->sanitize_settings([
            'theme_inherit_submitted' => '1',
            'theme_inherit' => ['text' => '1'],
        ]);

        self::assertTrue($result['theme_inherit']['text']);
        self::assertFalse($result['theme_inherit']['button_background']);
    }

    public function test_saving_another_tab_does_not_reset_inheritance_flags(): void
    {
        // Every tab posts to dpemail_wp_settings but renders only its own fields, so a
        // General-tab save carries no theme_inherit key. Rewriting flags here would
        // silently switch inheritance off without the admin touching Design Defaults.
        Functions\when('get_option')->justReturn([
            'theme_inherit' => ['button_background' => true, 'text' => true],
        ]);

        $result = $this->settings->sanitize_settings([
            'store_city' => 'Melbourne',
        ]);

        // The sanitizer never sets theme_inherit when the marker is absent, so the
        // trailing array_merge($existing, $sanitized) preserves whatever was already
        // stored — the flags must survive unchanged, not flip to false.
        self::assertArrayHasKey('theme_inherit', $result);
        self::assertTrue(
            $result['theme_inherit']['button_background'],
            'An unsubmitted design form must leave the stored flags for the merge to keep'
        );
        self::assertTrue($result['theme_inherit']['text']);
    }

    public function test_the_submission_marker_is_never_persisted(): void
    {
        $result = $this->settings->sanitize_settings([
            'theme_inherit_submitted' => '1',
            'theme_inherit' => ['text' => '1'],
        ]);

        self::assertArrayNotHasKey('theme_inherit_submitted', $result);
        self::assertTrue($result['theme_inherit']['text']);
    }

    public function test_link_follows_the_button_background_flag(): void
    {
        // link has no settings field, so no checkbox is ever rendered for it and it
        // can never appear in the POST. Looping every token would set it false on
        // every save with no way to re-enable it.
        $on = $this->settings->sanitize_settings([
            'theme_inherit_submitted' => '1',
            'theme_inherit' => ['button_background' => '1'],
        ]);
        self::assertTrue($on['theme_inherit']['link']);

        $off = $this->settings->sanitize_settings([
            'theme_inherit_submitted' => '1',
            'theme_inherit' => ['text' => '1'],
        ]);
        self::assertFalse($off['theme_inherit']['link']);
    }

    public function test_routing_flags_survive_a_save_from_another_tab(): void
    {
        // route_system_emails lives on the Email Defaults tab. A General-tab save carries
        // no email_defaults_submitted marker, so the sanitizer must not touch the routing
        // flags — otherwise it would read their absence as "off" and switch routing off
        // without the admin visiting Email Defaults.
        Functions\when('get_option')->justReturn([
            'route_system_emails' => 1,
            'route_woocommerce_emails' => 1,
            'force_from' => 1,
        ]);

        $result = $this->settings->sanitize_settings([
            'store_city' => 'Melbourne',
        ]);

        // The sanitizer leaves the routing keys out of $sanitized, so the trailing
        // array_merge preserves their stored value of 1. Without the guard the sanitizer
        // would have written 0 and switched routing off.
        self::assertSame(1, $result['route_system_emails']);
        self::assertSame(1, $result['route_woocommerce_emails']);
        self::assertSame(1, $result['force_from']);
    }

    public function test_routing_flags_are_written_when_the_email_defaults_tab_is_submitted(): void
    {
        $result = $this->settings->sanitize_settings([
            'email_defaults_submitted' => '1',
            'route_system_emails' => '1',
            // route_woocommerce_emails and force_from unticked (absent from POST)
        ]);

        self::assertSame(1, $result['route_system_emails']);
        self::assertSame(0, $result['route_woocommerce_emails']);
        self::assertSame(0, $result['force_from']);
    }

    public function test_the_email_defaults_marker_is_never_persisted(): void
    {
        $result = $this->settings->sanitize_settings([
            'email_defaults_submitted' => '1',
            'route_system_emails' => '1',
        ]);

        self::assertArrayNotHasKey('email_defaults_submitted', $result);
    }
}
