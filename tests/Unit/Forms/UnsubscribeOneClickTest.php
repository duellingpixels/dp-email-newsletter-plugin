<?php

use PHPUnit\Framework\TestCase;
use DpemailWP\Forms\SignupForm;

// Guarded WP stubs — several test files define these at file scope.
if (!function_exists('__')) { function __($t, $d = null) { return $t; } }
if (!function_exists('esc_attr')) { function esc_attr($t) { return $t; } }
if (!function_exists('esc_url')) { function esc_url($t) { return $t; } }
if (!function_exists('esc_html')) { function esc_html($t) { return $t; } }

/**
 * RFC 8058 One-Click unsubscribe.
 *
 * The List-Unsubscribe header advertises an https URL alongside
 * `List-Unsubscribe-Post: List-Unsubscribe=One-Click`. Mail providers act on
 * that by issuing a POST. Corporate security gateways (Mimecast, Proofpoint,
 * Defender) instead prefetch every URL in a message with GET — so a GET that
 * mutates subscription state unsubscribes people who never asked to leave.
 *
 * A single send can lose a large share of a list this way, because one scanner
 * may fetch every link in every message it inspects.
 *
 * Therefore: only POST may mutate. GET must be inert and render a confirmation
 * form that POSTs back.
 */
final class UnsubscribeOneClickTest extends TestCase
{
    // --- Only POST may mutate state ---------------------------------------

    public function testGetRequestIsNotOneClick(): void
    {
        self::assertFalse(SignupForm::unsubscribe_is_one_click('GET'));
    }

    public function testHeadRequestIsNotOneClick(): void
    {
        self::assertFalse(SignupForm::unsubscribe_is_one_click('HEAD'));
    }

    public function testPostRequestIsOneClick(): void
    {
        self::assertTrue(SignupForm::unsubscribe_is_one_click('POST'));
    }

    public function testLowercasePostIsOneClick(): void
    {
        self::assertTrue(SignupForm::unsubscribe_is_one_click('post'));
    }

    // --- Fail safe: anything unrecognised must NOT mutate ------------------

    public function testNullMethodIsNotOneClick(): void
    {
        self::assertFalse(SignupForm::unsubscribe_is_one_click(null));
    }

    public function testEmptyMethodIsNotOneClick(): void
    {
        self::assertFalse(SignupForm::unsubscribe_is_one_click(''));
    }

    public function testUnknownMethodIsNotOneClick(): void
    {
        self::assertFalse(SignupForm::unsubscribe_is_one_click('PUT'));
    }

    // --- The GET confirmation form ----------------------------------------

    public function testConfirmFormUsesPostMethod(): void
    {
        $html = SignupForm::render_unsubscribe_confirm_form(
            'https://example.com/',
            'am9lQGV4YW1wbGUuY29t',
            'abc123',
        );

        self::assertMatchesRegularExpression('/<form[^>]+method=["\']post["\']/i', $html);
    }

    public function testConfirmFormCarriesEmailAndToken(): void
    {
        $html = SignupForm::render_unsubscribe_confirm_form(
            'https://example.com/',
            'am9lQGV4YW1wbGUuY29t',
            'abc123',
        );

        self::assertStringContainsString('am9lQGV4YW1wbGUuY29t', $html);
        self::assertStringContainsString('abc123', $html);
    }

    public function testConfirmFormPostsBackToTheActionUrl(): void
    {
        $html = SignupForm::render_unsubscribe_confirm_form(
            'https://example.com/unsub',
            'am9lQGV4YW1wbGUuY29t',
            'abc123',
        );

        self::assertStringContainsString('https://example.com/unsub', $html);
    }

    public function testConfirmFormHasASubmitControl(): void
    {
        $html = SignupForm::render_unsubscribe_confirm_form(
            'https://example.com/',
            'am9lQGV4YW1wbGUuY29t',
            'abc123',
        );

        self::assertMatchesRegularExpression('/type=["\']submit["\']/i', $html);
    }
}
