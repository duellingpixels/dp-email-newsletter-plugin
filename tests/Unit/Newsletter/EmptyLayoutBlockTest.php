<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Newsletter;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Newsletter\Blocks;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A layout block whose inner blocks were all deleted renders with empty
 * content. The HTML post-processing pass must not hand that empty string to
 * DOMDocument::loadHTML(), which throws a ValueError on PHP 8 and takes the
 * whole newsletter preview/send down with it.
 */
final class EmptyLayoutBlockTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        Functions\when('__')->returnArg();
        Functions\when('esc_attr')->alias(static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES));
        Functions\when('get_option')->alias(static fn($name, $default = []) => $default);
        Functions\when('wp_get_global_styles')->justReturn([]);
        Functions\when('wp_get_global_settings')->justReturn([]);
        Functions\when('do_blocks')->returnArg();
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_empty_email_columns_block_renders_without_throwing(): void
    {
        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $html = $blocks->render_email_columns(['columns' => 2], '');

        self::assertStringContainsString('dpemail-email-columns', $html);
    }

    public function test_empty_email_container_block_renders_without_throwing(): void
    {
        $blocks = (new ReflectionClass(Blocks::class))->newInstanceWithoutConstructor();
        $html = $blocks->render_email_container(['padding' => 20], '');

        self::assertStringContainsString('dpemail-email-container', $html);
    }
}
