<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Newsletter;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Newsletter\Blocks;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class NewsletterBlocksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        Functions\when('__')->returnArg();
        Functions\when('esc_html__')->returnArg();
        Functions\when('esc_attr')->alias(static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES));
        Functions\when('esc_html')->alias(static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES));
        Functions\when('esc_url')->alias(static fn ($value): string => (string) $value);
        Functions\when('get_bloginfo')->alias(static fn ($show = ''): string => $show === 'name' ? 'Example Site' : '');
        Functions\when('home_url')->justReturn('https://example.test');
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_header_block_registration_uses_global_logo_defaults(): void
    {
        $settings = [
            'default_header_type' => 'logo',
            'default_logo_url' => 'https://example.test/logo.png',
            'default_logo_max_height' => 72,
            'default_logo_alignment' => 'left',
        ];
        $registered = [];

        Functions\when('get_option')->alias(static fn ($name, $default = []) => $name === 'dpemail_wp_settings' ? $settings : $default);
        Functions\when('register_block_type')->alias(static function ($name, $args) use (&$registered): void {
            $registered[$name] = $args;
        });

        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $blocks->register_blocks();

        $attributes = $registered['dpemail/newsletter-header']['attributes'];

        self::assertSame('logo', $attributes['headerType']['default']);
        self::assertSame('https://example.test/logo.png', $attributes['logoUrl']['default']);
        self::assertSame(72, $attributes['logoMaxHeight']['default']);
        self::assertSame('left', $attributes['logoAlignment']['default']);
    }

    public function test_header_render_without_saved_attributes_uses_global_logo_settings(): void
    {
        Functions\when('get_option')->alias(static fn ($name, $default = []) => $name === 'dpemail_wp_settings' ? [
            'default_header_type' => 'logo',
            'default_logo_url' => 'https://example.test/logo.png',
            'default_logo_max_height' => 72,
            'default_logo_alignment' => 'center',
        ] : $default);

        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $html = $blocks->render_newsletter_header([]);

        self::assertStringContainsString('src="https://example.test/logo.png"', $html);
        self::assertStringContainsString('data-dpemail-logo="1"', $html);
        self::assertStringContainsString('max-height: 72px', $html);
        self::assertStringNotContainsString('class="newsletter-title"', $html);
    }

    public function test_footer_render_inlines_footer_text_color_on_paragraphs(): void
    {
        Functions\when('get_option')->alias(static fn ($name, $default = []) => $name === 'dpemail_wp_settings' ? [
            'default_footer_text_color' => '#123456',
            'default_footer_legal_text' => 'Legal {{UNSUBSCRIBE}}',
        ] : $default);

        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $html = $blocks->render_newsletter_footer([
            'companyName' => 'Example Site',
            'address' => '1 Example Street',
        ]);

        self::assertStringContainsString('font-size: 12px; color: #123456;', $html);
        self::assertStringContainsString('margin: 0; color: #123456;', $html);
    }

    public function test_email_columns_render_accepts_numeric_padding_attribute(): void
    {
        Functions\when('get_option')->alias(static fn ($name, $default = []) => $default);
        Functions\when('do_blocks')->returnArg();

        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $html = $blocks->render_email_columns(
            ['columns' => 2, 'columnGap' => 20, 'padding' => 10],
            '<div class="wp-block-columns"><div class="wp-block-column"><p>One</p></div><div class="wp-block-column"><p>Two</p></div></div>'
        );

        self::assertStringContainsString('dpemail-converted-columns', $html);
        self::assertStringContainsString('padding: 10px 10px;', $html);
    }

    public function test_email_columns_render_falls_back_to_default_padding(): void
    {
        Functions\when('get_option')->alias(static fn ($name, $default = []) => $default);
        Functions\when('do_blocks')->returnArg();

        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $html = $blocks->render_email_columns(
            [],
            '<div class="wp-block-columns"><div class="wp-block-column"><p>One</p></div></div>'
        );

        self::assertStringContainsString('padding: 10px', $html);
    }

    public function test_author_image_width_is_not_corrupted_by_style_concatenation(): void
    {
        Functions\when('get_option')->alias(static fn ($name, $default = []) => $default);
        Functions\when('do_blocks')->returnArg();

        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $html = $blocks->render_email_columns(
            [],
            '<div class="wp-block-columns"><div class="wp-block-column">'
            . '<figure class="wp-block-image aligncenter size-medium is-resized">'
            . '<img src="a.png" style="width: 200px"/>'
            . '</figure></div></div>'
        );

        // "width: 200px height: auto" is invalid CSS — the parser drops the whole
        // declaration and the image reverts to full width.
        self::assertStringNotContainsString('200px height', $html);
        self::assertMatchesRegularExpression('/width:\s*200px\s*;/', $html);
    }

    public function test_size_class_does_not_override_an_author_width(): void
    {
        Functions\when('get_option')->alias(static fn ($name, $default = []) => $default);
        Functions\when('do_blocks')->returnArg();

        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $html = $blocks->render_email_columns(
            [],
            '<div class="wp-block-columns"><div class="wp-block-column">'
            . '<figure class="wp-block-image size-large">'
            . '<img src="a.png" style="width: 200px;"/>'
            . '</figure></div></div>'
        );

        self::assertStringContainsString('200px', $html);
        self::assertStringNotContainsString('max-width: 1024px', $html);
    }

    // ─── sidebar dimension controls on core text blocks ───

    private function coreBlock(string $name = 'core/paragraph', array $attrs = []): array
    {
        return ['blockName' => $name, 'attrs' => $attrs];
    }

    public function test_padding_is_applied_to_a_plain_paragraph(): void
    {
        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $out = $blocks->apply_core_block_email_styles('<p>Hello</p>', $this->coreBlock('core/paragraph', ['dpemailPadding' => 20]));

        self::assertStringContainsString('padding: 20px', $out);
    }

    public function test_padding_survives_when_a_child_element_has_its_own_style(): void
    {
        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $content = '<p class="x">Hi <a href="#" style="color:blue">link</a></p>';
        $out = $blocks->apply_core_block_email_styles($content, $this->coreBlock('core/paragraph', ['dpemailPadding' => 20]));

        // The old code matched the child's style attribute and silently dropped everything
        self::assertStringContainsString('padding: 20px', $out);
        self::assertStringContainsString('color:blue', $out);
    }

    public function test_padding_survives_leading_whitespace_in_block_content(): void
    {
        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $out = $blocks->apply_core_block_email_styles("\n<p class=\"x\">Hello</p>", $this->coreBlock('core/paragraph', ['dpemailPadding' => 15]));

        self::assertStringContainsString('padding: 15px', $out);
    }

    public function test_styles_merge_into_an_existing_root_style_attribute(): void
    {
        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $out = $blocks->apply_core_block_email_styles('<p style="color:red">Hi</p>', $this->coreBlock('core/paragraph', ['dpemailPadding' => 10]));

        self::assertStringContainsString('color:red', $out);
        self::assertStringContainsString('padding: 10px', $out);
    }

    public function test_margins_and_border_are_applied_to_headings(): void
    {
        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $out = $blocks->apply_core_block_email_styles('<h2>Hi</h2>', $this->coreBlock('core/heading', [
            'dpemailMarginTop' => 30, 'dpemailMarginBottom' => 5, 'dpemailBorderWidth' => 2, 'dpemailBorderColor' => '#ff0000',
        ]));

        self::assertStringContainsString('margin-top: 30px', $out);
        self::assertStringContainsString('margin-bottom: 5px', $out);
        self::assertStringContainsString('border: 2px solid #ff0000', $out);
    }

    public function test_unsupported_block_is_untouched(): void
    {
        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $content = '<div>Hi</div>';
        $out = $blocks->apply_core_block_email_styles($content, $this->coreBlock('core/image', ['dpemailPadding' => 20]));

        self::assertSame($content, $out);
    }
}
