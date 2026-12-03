<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Utils;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Utils\CssInliner;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end coverage of the normalisation wired into the inliner, since this is the
 * single choke point both the preview path and the send path pass through.
 */
final class CssInlinerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        Functions\when('wp_get_global_settings')->justReturn([
            'color' => [
                'palette' => [
                    'theme' => [
                        ['slug' => 'primary', 'color' => '#123456'],
                    ],
                ],
            ],
            'spacing' => [
                'spacingSizes' => [
                    'theme' => [
                        ['slug' => '70', 'size' => '48px'],
                    ],
                ],
            ],
            'typography' => ['fontSizes' => ['theme' => []]],
        ]);
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function wrap(string $body): string
    {
        return '<html><body>' . $body . '</body></html>';
    }

    public function test_empty_html_is_returned_unchanged(): void
    {
        self::assertSame('', CssInliner::inlineEmailCss(''));
    }

    public function test_preset_spacing_var_is_resolved_end_to_end(): void
    {
        $html = $this->wrap('<figure style="margin-top:var(--wp--preset--spacing--70)"><img src="x.png"/></figure>');
        $out = CssInliner::inlineEmailCss($html);

        self::assertStringNotContainsString('var(', $out);
        self::assertStringContainsString('48px', $out);
    }

    public function test_spacer_becomes_a_table_end_to_end(): void
    {
        $html = $this->wrap('<div style="height:60px" class="wp-block-spacer"></div>');
        $out = CssInliner::inlineEmailCss($html);

        self::assertStringNotContainsString('wp-block-spacer', $out);
        self::assertStringContainsString('60px', $out);
        self::assertStringContainsString('<table', $out);
    }

    public function test_separator_becomes_a_table_end_to_end(): void
    {
        $html = $this->wrap('<hr class="wp-block-separator is-style-wide"/>');
        $out = CssInliner::inlineEmailCss($html);

        self::assertStringNotContainsString('<hr', $out);
        self::assertStringContainsString('<table', $out);
    }

    public function test_preset_colour_class_gets_inlined(): void
    {
        $html = $this->wrap('<p class="has-primary-color">Hello</p>');
        $out = CssInliner::inlineEmailCss($html);

        // Emogrifier should have turned the class into an inline declaration
        self::assertMatchesRegularExpression('/<p[^>]*style="[^"]*#123456/i', $out);
    }

    public function test_existing_style_block_is_still_honoured(): void
    {
        $html = '<html><head><style>.brand{color:#ff0000}</style></head><body><p class="brand">Hi</p></body></html>';
        $out = CssInliner::inlineEmailCss($html);

        // Emogrifier normalises colour notation, so accept either form
        self::assertMatchesRegularExpression('/<p[^>]*style="[^"]*(#ff0000|#f00)/i', $out);
        // Original <style> tag is stripped to avoid duplication
        self::assertStringNotContainsString('<style', $out);
    }

    /**
     * Emogrifier performs its own DOMDocument round-trip, which URL-encodes the braces in
     * `{{UNSUBSCRIBE_URL}}`. Both pipelines therefore substitute the real per-recipient URL
     * *before* calling the inliner (SendQueue.php:960 → :974). This test pins the invariant
     * that actually matters: a real unsubscribe URL survives inlining unharmed.
     *
     * If anyone ever reorders those calls so a raw token reaches the inliner, the token
     * would arrive as %7B%7BUNSUBSCRIBE_URL%7D%7D and the link would break.
     */
    public function test_real_unsubscribe_url_survives_inlining(): void
    {
        $html = $this->wrap('<a href="https://example.test/unsubscribe?uid=42&amp;k=abc">Unsubscribe</a>');
        $out = CssInliner::inlineEmailCss($html);

        self::assertStringContainsString('https://example.test/unsubscribe', $out);
        self::assertStringContainsString('uid=42', $out);
        self::assertStringContainsString('k=abc', $out);
    }
}
