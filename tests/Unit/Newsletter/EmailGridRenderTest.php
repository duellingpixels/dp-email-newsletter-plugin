<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Newsletter;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Newsletter\Blocks;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WP_Block;

require_once __DIR__ . '/../../Stubs/WP_Block.php';

/**
 * The Email Grid block must place each inner block in its own table cell,
 * wrapping to a new row after every N cells. Before this test existed, the
 * renderer pasted ALL inner content into EVERY cell.
 */
final class EmailGridRenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        Functions\when('__')->returnArg();
        Functions\when('esc_attr')->alias(static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES));
        Functions\when('esc_html')->alias(static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES));
        Functions\when('esc_url')->alias(static fn($value): string => (string) $value);
        Functions\when('get_option')->alias(static fn($name, $default = []) => $default);
        Functions\when('wp_get_global_styles')->justReturn([]);
        Functions\when('wp_get_global_settings')->justReturn([]);
        Functions\when('do_blocks')->returnArg();
        // Each child block renders to a figure carrying its own image src.
        Functions\when('render_block')->alias(
            static fn(array $parsed): string => '<figure class="wp-block-image"><img src="' . $parsed['attrs']['src'] . '"/></figure>',
        );
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function image(string $src): array
    {
        return ['blockName' => 'core/image', 'attrs' => ['src' => $src], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []];
    }

    private function grid(array $attrs, array $children): WP_Block
    {
        return new WP_Block(['blockName' => 'dpemail/email-grid', 'attrs' => $attrs, 'innerBlocks' => $children]);
    }

    public function test_two_images_in_two_columns_land_in_separate_cells_without_duplication(): void
    {
        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $html = $blocks->render_email_grid(
            ['columns' => 2, 'gap' => 15],
            '',
            $this->grid(['columns' => 2], [$this->image('a.png'), $this->image('b.png')]),
        );

        self::assertSame(1, substr_count($html, 'a.png'), 'first image must appear exactly once');
        self::assertSame(1, substr_count($html, 'b.png'), 'second image must appear exactly once');
        self::assertSame(1, substr_count($html, '<tr'), 'two items in two columns is one row');
        self::assertSame(2, substr_count($html, '<td'), 'one cell per item');
        self::assertStringContainsString('width: 50%', $html);
        // a.png must be in the first cell and b.png in the second.
        self::assertLessThan(strpos($html, 'b.png'), strpos($html, 'a.png'));
        $first_cell = substr($html, strpos($html, '<td'), strpos($html, '</td>') - strpos($html, '<td'));
        self::assertStringContainsString('a.png', $first_cell);
        self::assertStringNotContainsString('b.png', $first_cell);
    }

    public function test_three_items_in_two_columns_wrap_to_a_second_row_with_an_empty_filler_cell(): void
    {
        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $html = $blocks->render_email_grid(
            ['columns' => 2, 'gap' => 10],
            '',
            $this->grid(['columns' => 2], [$this->image('a.png'), $this->image('b.png'), $this->image('c.png')]),
        );

        self::assertSame(2, substr_count($html, '<tr'), 'three items in two columns is two rows');
        self::assertSame(4, substr_count($html, '<td'), 'the second row is padded to the column count so widths hold');
        self::assertSame(1, substr_count($html, 'c.png'));
    }

    public function test_without_a_block_object_the_content_is_emitted_once_not_once_per_column(): void
    {
        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $html = $blocks->render_email_grid(['columns' => 3], '<p>Only once</p>');

        self::assertSame(1, substr_count($html, 'Only once'));
    }

    public function test_gap_becomes_cell_padding_of_half_the_gap(): void
    {
        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $html = $blocks->render_email_grid(
            ['columns' => 1, 'gap' => 20],
            '',
            $this->grid(['columns' => 1], [$this->image('a.png')]),
        );

        self::assertStringContainsString('padding: 10px', $html);
    }
}
