<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Forms;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Forms\SignedConfig;
use DpemailWP\Forms\SignupForm;
use PHPUnit\Framework\TestCase;

/**
 * The signup handler takes its settings (double opt-in, tags, messages) from a signed
 * copy of what the site owner saved, never from a field the visitor can edit. An address
 * that is on file as unsubscribed has to confirm by email before it is active again.
 */
final class SignupConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\when('wp_salt')->justReturn('unit-test-salt');
        Functions\when('wp_json_encode')->alias(fn($data) => json_encode($data));
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_signed_config_round_trips(): void
    {
        $token = SignupForm::sign_config(['double_opt_in' => true, 'tags' => 'news, offers', 'title' => 'ignored']);

        $config = SignupForm::verify_config($token);

        self::assertIsArray($config);
        self::assertTrue($config['double_opt_in']);
        self::assertSame('news, offers', $config['tags']);
        self::assertArrayNotHasKey('title', $config);
    }

    public function test_double_opt_in_defaults_to_on_when_not_set(): void
    {
        $config = SignupForm::verify_config(SignupForm::sign_config([]));

        self::assertTrue($config['double_opt_in']);
        self::assertTrue($config['show_privacy_checkbox']);
    }

    public function test_owner_can_turn_double_opt_in_off(): void
    {
        $config = SignupForm::verify_config(SignupForm::sign_config(['double_opt_in' => false]));

        self::assertFalse($config['double_opt_in']);
    }

    public function test_visitor_cannot_switch_off_double_opt_in_by_editing_the_payload(): void
    {
        $token = SignupForm::sign_config(['double_opt_in' => true]);
        [, $signature] = explode('.', $token);

        $forged_payload = base64_encode(json_encode(['double_opt_in' => false, 'tags' => 'vip']));

        self::assertNull(SignupForm::verify_config($forged_payload . '.' . $signature));
    }

    public function test_missing_or_malformed_token_is_refused(): void
    {
        self::assertNull(SignupForm::verify_config(''));
        self::assertNull(SignupForm::verify_config('not-a-token'));
        self::assertNull(SignupForm::verify_config('a.b.c'));
        self::assertNull(SignupForm::verify_config(base64_encode('{"double_opt_in":false}') . '.'));
    }

    public function test_plain_settings_json_is_not_accepted_as_a_token(): void
    {
        self::assertNull(SignupForm::verify_config('{"double_opt_in":false,"tags":"vip"}'));
    }

    public function test_signature_from_another_form_is_refused(): void
    {
        $payload = base64_encode(json_encode(['double_opt_in' => false]));
        $other   = SignedConfig::sign('contact_schema', $payload);

        self::assertNull(SignupForm::verify_config($payload . '.' . $other));
    }

    public function test_a_different_salt_does_not_verify(): void
    {
        $token = SignupForm::sign_config(['double_opt_in' => false]);

        Functions\when('wp_salt')->justReturn('another-site-salt');

        self::assertNull(SignupForm::verify_config($token));
    }

    public function test_contact_schema_signature_matches_only_the_exact_schema(): void
    {
        $schema = '[{"name":"budget","label":"Budget","type":"text"}]';
        $sig    = SignedConfig::sign('contact_schema', $schema);

        self::assertTrue(SignedConfig::verify('contact_schema', $schema, $sig));
        self::assertFalse(SignedConfig::verify('contact_schema', str_replace('budget', 'other', $schema), $sig));
        self::assertFalse(SignedConfig::verify('contact_schema', $schema, ''));
    }

    // --- Confirmation rules ------------------------------------------------

    public function test_new_address_follows_the_form_setting(): void
    {
        self::assertTrue(SignupForm::requires_confirmation(true, null));
        self::assertFalse(SignupForm::requires_confirmation(false, null));
    }

    public function test_pending_and_lead_follow_the_form_setting(): void
    {
        self::assertFalse(SignupForm::requires_confirmation(false, 'pending'));
        self::assertFalse(SignupForm::requires_confirmation(false, 'lead'));
        self::assertTrue(SignupForm::requires_confirmation(true, 'pending'));
    }

    public function test_unsubscribed_address_must_always_confirm(): void
    {
        self::assertTrue(SignupForm::requires_confirmation(false, 'unsubscribed'));
        self::assertTrue(SignupForm::requires_confirmation(true, 'unsubscribed'));
        self::assertTrue(SignupForm::keeps_existing_status('unsubscribed'));
    }

    public function test_bounced_and_complained_addresses_must_confirm_too(): void
    {
        self::assertTrue(SignupForm::requires_confirmation(false, 'bounced'));
        self::assertTrue(SignupForm::requires_confirmation(false, 'complained'));
    }

    public function test_only_other_statuses_keep_their_record_untouched(): void
    {
        self::assertFalse(SignupForm::keeps_existing_status(null));
        self::assertFalse(SignupForm::keeps_existing_status('pending'));
        self::assertFalse(SignupForm::keeps_existing_status('lead'));
        self::assertTrue(SignupForm::keeps_existing_status('bounced'));
    }
}
