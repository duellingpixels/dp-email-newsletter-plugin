<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Newsletter;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Newsletter\PostType;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The image block's Resolution menu only ever names Thumbnail, Medium, Large
 * and Full Size. On newsletter edit screens we also offer the 768px
 * medium_large size, which every WordPress site generates but never lists.
 */
final class NewsletterImageSizesTest extends TestCase
{
    private const DEFAULT_SIZES = [
        'thumbnail' => 'Thumbnail',
        'medium' => 'Medium',
        'large' => 'Large',
        'full' => 'Full Size',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\when('__')->returnArg();
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function screen(string $base, string $postType): object
    {
        return (object) ['base' => $base, 'post_type' => $postType];
    }

    private function postType(): PostType
    {
        return (new ReflectionClass(PostType::class))->newInstanceWithoutConstructor();
    }

    public function test_medium_large_is_offered_after_medium_on_the_newsletter_editor(): void
    {
        Functions\when('get_current_screen')->justReturn($this->screen('post', PostType::POST_TYPE));

        $sizes = $this->postType()->offer_email_image_sizes(self::DEFAULT_SIZES);

        self::assertSame(['thumbnail', 'medium', 'medium_large', 'large', 'full'], array_keys($sizes));
        self::assertSame('Medium Large (768px)', $sizes['medium_large']);
    }

    public function test_sites_with_medium_and_large_switched_off_still_get_it_before_full(): void
    {
        Functions\when('get_current_screen')->justReturn($this->screen('post', PostType::POST_TYPE));

        // Some sites have Medium and Large set to 0 in Settings > Media.
        $sizes = $this->postType()->offer_email_image_sizes(['thumbnail' => 'Thumbnail', 'full' => 'Full Size']);

        self::assertSame(['thumbnail', 'medium_large', 'full'], array_keys($sizes));
    }

    public function test_ordinary_post_editor_is_left_alone(): void
    {
        Functions\when('get_current_screen')->justReturn($this->screen('post', 'post'));

        self::assertSame(self::DEFAULT_SIZES, $this->postType()->offer_email_image_sizes(self::DEFAULT_SIZES));
    }

    public function test_newsletter_list_screen_is_left_alone(): void
    {
        Functions\when('get_current_screen')->justReturn($this->screen('edit', PostType::POST_TYPE));

        self::assertSame(self::DEFAULT_SIZES, $this->postType()->offer_email_image_sizes(self::DEFAULT_SIZES));
    }

    public function test_no_screen_means_no_change(): void
    {
        Functions\when('get_current_screen')->justReturn(null);

        self::assertSame(self::DEFAULT_SIZES, $this->postType()->offer_email_image_sizes(self::DEFAULT_SIZES));
    }

    public function test_a_site_that_already_lists_medium_large_is_not_given_a_duplicate(): void
    {
        Functions\when('get_current_screen')->justReturn($this->screen('post', PostType::POST_TYPE));
        $already = self::DEFAULT_SIZES + ['medium_large' => 'Site Label'];

        self::assertSame($already, $this->postType()->offer_email_image_sizes($already));
    }
}
