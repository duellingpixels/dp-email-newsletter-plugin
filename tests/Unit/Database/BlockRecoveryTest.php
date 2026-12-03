<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Database;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Database\Migration;
use PHPUnit\Framework\TestCase;

final class BlockRecoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\when('wp_json_encode')->alias(static function ($data) {
            return json_encode($data);
        });
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_recover_rewrites_old_header_block_markup(): void
    {
        $old_content = '<!-- wp:dpemail/newsletter-header {"logoUrl":"https://example.com/logo.png"} /-->';
        $recovered = Migration::recover_newsletter_header_blocks($old_content);

        self::assertStringContainsString('"logoUrl":"https:\\/\\/example.com\\/logo.png"', $recovered);
        self::assertStringContainsString('"logoAlignment":"center"', $recovered);
    }

    public function test_recover_is_noop_when_already_migrated(): void
    {
        $new_content = '<!-- wp:dpemail/newsletter-header {"logoUrl":"https://example.com/logo.png","logoAlignment":"left"} /-->';
        $recovered = Migration::recover_newsletter_header_blocks($new_content);

        self::assertSame($new_content, $recovered);
    }

    public function test_recover_preserves_unrelated_blocks(): void
    {
        $content = '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->'
            . '<!-- wp:dpemail/newsletter-header {"logoUrl":"https://example.com/logo.png"} /-->';
        $recovered = Migration::recover_newsletter_header_blocks($content);

        self::assertStringContainsString('<!-- wp:paragraph -->', $recovered);
        self::assertStringContainsString('<p>Hello</p>', $recovered);
        self::assertStringContainsString('<!-- /wp:paragraph -->', $recovered);
        self::assertStringContainsString('"logoAlignment":"center"', $recovered);
    }

    public function test_recover_handles_header_block_without_attributes(): void
    {
        $old_content = '<!-- wp:dpemail/newsletter-header /-->';
        $recovered = Migration::recover_newsletter_header_blocks($old_content);

        self::assertStringContainsString('"logoAlignment":"center"', $recovered);
    }

    public function test_recover_handles_non_self_closing_block(): void
    {
        $old_content = '<!-- wp:dpemail/newsletter-header {"logoUrl":"x"} -->inner content<!-- /wp:dpemail/newsletter-header -->';
        $recovered = Migration::recover_newsletter_header_blocks($old_content);

        self::assertStringContainsString('"logoAlignment":"center"', $recovered);
        self::assertStringContainsString('inner content', $recovered);
        self::assertStringContainsString('<!-- /wp:dpemail/newsletter-header -->', $recovered);
    }

    public function test_recover_returns_unchanged_content_when_no_header_block(): void
    {
        $content = '<!-- wp:paragraph --><p>No header here</p><!-- /wp:paragraph -->';
        $recovered = Migration::recover_newsletter_header_blocks($content);

        self::assertSame($content, $recovered);
    }
}
