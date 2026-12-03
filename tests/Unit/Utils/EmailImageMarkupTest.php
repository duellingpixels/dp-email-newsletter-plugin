<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Utils;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Utils\EmailImageMarkup;
use PHPUnit\Framework\TestCase;

/**
 * The wp-block-image <figure> carries the block's spacing and alignment. The old
 * pipeline discarded the wrapper outright, so every margin and alignment setting was
 * silently dropped before the CSS inliner ever ran.
 */
final class EmailImageMarkupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\when('esc_attr')->alias(static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES));
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function figure(string $attrs, string $inner = '<img src="a.png"/>'): string
    {
        return '<figure ' . $attrs . '>' . $inner . '</figure>';
    }

    // ─── spacing is preserved ───

    public function test_margin_becomes_td_padding(): void
    {
        $fig = $this->figure('class="wp-block-image" style="margin-top:54px;margin-bottom:54px"');
        $out = EmailImageMarkup::figureToTable($fig, '<img src="a.png"/>', '');

        // Outlook honours padding on a td, not margin on a figure
        self::assertStringContainsString('padding-top:54px', $out);
        self::assertStringContainsString('padding-bottom:54px', $out);
        self::assertStringContainsString('<table', $out);
    }

    public function test_figure_padding_is_also_carried(): void
    {
        $fig = $this->figure('class="wp-block-image" style="padding-top:20px;padding-bottom:10px"');
        $out = EmailImageMarkup::figureToTable($fig, '<img src="a.png"/>', '');

        self::assertStringContainsString('padding-top:20px', $out);
        self::assertStringContainsString('padding-bottom:10px', $out);
    }

    public function test_margin_and_padding_are_summed_when_both_present(): void
    {
        $fig = $this->figure('class="wp-block-image" style="margin-top:10px;padding-top:5px"');
        $out = EmailImageMarkup::figureToTable($fig, '<img src="a.png"/>', '');

        self::assertStringContainsString('padding-top:15px', $out);
    }

    // ─── alignment is preserved ───

    public function test_aligncenter_sets_alignment(): void
    {
        $out = EmailImageMarkup::figureToTable($this->figure('class="wp-block-image aligncenter"'), '<img src="a.png"/>', '');

        self::assertStringContainsString('align="center"', $out);
        self::assertStringContainsString('text-align:center', $out);
    }

    public function test_alignleft_and_alignright(): void
    {
        $left = EmailImageMarkup::figureToTable($this->figure('class="wp-block-image alignleft"'), '<img src="a.png"/>', '');
        $right = EmailImageMarkup::figureToTable($this->figure('class="wp-block-image alignright"'), '<img src="a.png"/>', '');

        self::assertStringContainsString('align="left"', $left);
        self::assertStringContainsString('align="right"', $right);
    }

    // ─── no needless markup ───

    public function test_plain_figure_is_unwrapped_without_adding_a_table(): void
    {
        $out = EmailImageMarkup::figureToTable($this->figure('class="wp-block-image"'), '<img src="a.png"/>', '');

        self::assertStringNotContainsString('<table', $out);
        self::assertStringContainsString('<img src="a.png"/>', $out);
    }

    public function test_caption_is_kept_in_both_paths(): void
    {
        $caption = '<p class="cap">Hello</p>';

        $plain = EmailImageMarkup::figureToTable($this->figure('class="wp-block-image"'), '<img src="a.png"/>', $caption);
        $spaced = EmailImageMarkup::figureToTable(
            $this->figure('class="wp-block-image" style="margin-top:10px"'),
            '<img src="a.png"/>',
            $caption
        );

        self::assertStringContainsString('Hello', $plain);
        self::assertStringContainsString('Hello', $spaced);
    }

    // ─── the marker that stops the second pass double-wrapping ───

    public function test_wrapped_image_is_marked_so_it_is_not_wrapped_again(): void
    {
        $fig = $this->figure('class="wp-block-image aligncenter" style="margin-top:10px"');
        $out = EmailImageMarkup::figureToTable($fig, '<img src="a.png"/>', '');

        self::assertStringContainsString(EmailImageMarkup::WRAPPED_MARKER, $out);
        self::assertTrue(EmailImageMarkup::isAlreadyWrapped($out));
    }

    public function test_unwrapped_image_is_not_marked(): void
    {
        self::assertFalse(EmailImageMarkup::isAlreadyWrapped('<img src="a.png"/>'));
    }

    // ─── image sizing: author width must win ───

    public function test_image_styles_no_longer_force_full_width(): void
    {
        $css = implode('; ', EmailImageMarkup::imageStyleDeclarations());

        self::assertStringNotContainsString('width: 100% !important', $css);
        self::assertStringContainsString('max-width', $css);
        self::assertStringContainsString('height: auto', $css);
    }

    public function test_author_width_is_preserved_in_merged_style(): void
    {
        $out = EmailImageMarkup::mergeImageStyle('width:200px;border-radius:8px');

        self::assertStringContainsString('200px', $out);
        self::assertStringContainsString('border-radius:8px', $out);
    }

    public function test_merged_style_still_constrains_overflow(): void
    {
        $out = EmailImageMarkup::mergeImageStyle('');

        self::assertStringContainsString('max-width', $out);
    }

    public function test_centred_image_gets_auto_margins_so_it_actually_centres(): void
    {
        $fig = $this->figure('class="wp-block-image aligncenter"');
        $out = EmailImageMarkup::figureToTable($fig, '<img src="a.png"/>', '');

        // display:block means text-align on the cell won't move it — margins must
        self::assertStringContainsString('margin-left:auto', $out);
        self::assertStringContainsString('margin-right:auto', $out);
    }

    public function test_right_aligned_image_gets_left_auto_margin_only(): void
    {
        $fig = $this->figure('class="wp-block-image alignright"');
        $out = EmailImageMarkup::figureToTable($fig, '<img src="a.png"/>', '');

        self::assertStringContainsString('margin-left:auto', $out);
        self::assertStringContainsString('margin-right:0', $out);
    }

    public function test_alignment_margins_merge_into_existing_img_style(): void
    {
        $fig = $this->figure('class="wp-block-image aligncenter"', '<img src="a.png" style="width:200px"/>');
        $out = EmailImageMarkup::figureToTable($fig, '<img src="a.png" style="width:200px"/>', '');

        self::assertStringContainsString('width:200px', $out);
        self::assertStringContainsString('margin-left:auto', $out);
    }

    public function test_existing_max_width_is_not_replaced_by_the_column_cap(): void
    {
        // size-medium encodes its size as max-width:300px — overwriting it with the
        // 600px column cap stretched sized images back to full width.
        $out = EmailImageMarkup::mergeImageStyle('max-width:300px; width:100%');

        self::assertStringContainsString('max-width:300px', $out);
        self::assertStringNotContainsString('max-width: 100%', $out);
    }

    public function test_column_cap_is_added_when_image_has_no_max_width(): void
    {
        $out = EmailImageMarkup::mergeImageStyle('width:200px');

        self::assertStringContainsString('max-width: 100%', $out);
        self::assertStringContainsString('width:200px', $out);
    }

    public function test_image_wider_than_its_column_is_capped_to_the_column(): void
    {
        // The content column is 600px minus 30px padding each side, so 540px. A fixed
        // 600px cap let a 600px-wide image spill 30px past the right edge of the email.
        // Only a relative cap fits every container: content area, columns, groups.
        $out = EmailImageMarkup::mergeImageStyle('width:600px;height:auto');

        self::assertStringContainsString('max-width: 100%', $out);
        self::assertStringNotContainsString('max-width: 600px', $out);
    }

    public function test_rounded_block_style_becomes_an_inline_border_radius(): void
    {
        // The is-style-rounded class lives on the figure, which this pipeline removes,
        // so a stylesheet rule would have nothing left to match.
        $fig = $this->figure('class="wp-block-image is-style-rounded"');
        $out = EmailImageMarkup::figureToTable($fig, '<img src="a.png"/>', '');

        self::assertStringContainsString('border-radius:9999px', $out);
    }

    public function test_rounded_merges_with_an_existing_image_style(): void
    {
        $fig = $this->figure('class="wp-block-image is-style-rounded aligncenter"', '<img src="a.png" style="width:200px"/>');
        $out = EmailImageMarkup::figureToTable($fig, '<img src="a.png" style="width:200px"/>', '');

        self::assertStringContainsString('width:200px', $out);
        self::assertStringContainsString('border-radius:9999px', $out);
        self::assertStringContainsString('margin-left:auto', $out);
    }

    public function test_rounded_applies_even_without_spacing_or_alignment(): void
    {
        $fig = $this->figure('class="wp-block-image is-style-rounded"');
        $out = EmailImageMarkup::figureToTable($fig, '<img src="a.png"/>', '');

        // No table needed, but the radius must still be there
        self::assertStringNotContainsString('<table', $out);
        self::assertStringContainsString('border-radius:9999px', $out);
    }
}
