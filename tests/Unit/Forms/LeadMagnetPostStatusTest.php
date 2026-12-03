<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Forms;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Forms\LeadMagnetForm;
use PHPUnit\Framework\TestCase;

/**
 * Regression test for the host-page status guard in
 * get_block_attributes_from_post().
 *
 * The original guard required the host page to be exactly 'publish', so the
 * lead-magnet form returned "This download is not configured correctly." on
 * private (legitimately live) pages and on drafts/previews that an editor was
 * testing. The file is still validated against a real lead-magnet block on the
 * post AND against a live attachment, so the status check only needs to gate
 * who may resolve a *non-live* page:
 *   - publish / private  -> deliverable to anyone
 *   - draft / pending / future / preview -> only when the user can edit the post
 */
final class LeadMagnetPostStatusTest extends TestCase
{
    private const FILE_ID = 42;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        // parse_blocks() returns a single matching lead-magnet block so that
        // find_lead_magnet_block() resolves whenever the status gate allows it.
        Functions\when('parse_blocks')->justReturn([
            ['blockName' => 'dpemail/lead-magnet-form', 'attrs' => ['fileId' => self::FILE_ID], 'innerBlocks' => []],
        ]);
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    /**
     * @param string $status     post_status to simulate
     * @param bool   $canEdit    return value of current_user_can('edit_post', ...)
     * @return array<string,mixed>|null
     */
    private function resolve(string $status, bool $canEdit): ?array
    {
        $post = (object) ['ID' => 7, 'post_status' => $status, 'post_content' => 'irrelevant'];
        Functions\when('get_post')->justReturn($post);
        Functions\when('current_user_can')->justReturn($canEdit);

        $form = (new \ReflectionClass(LeadMagnetForm::class))->newInstanceWithoutConstructor();
        $ref = new \ReflectionMethod($form, 'get_block_attributes_from_post');
        if (\PHP_VERSION_ID < 80400) {
            $ref->setAccessible(true);
        }
        return $ref->invoke($form, 7, self::FILE_ID);
    }

    public function testResolvesPublishedPage(): void
    {
        $attrs = $this->resolve('publish', false);
        $this->assertIsArray($attrs);
        $this->assertSame(self::FILE_ID, $attrs['fileId']);
    }

    public function testResolvesPrivatePageForAnyVisitor(): void
    {
        $attrs = $this->resolve('private', false);
        $this->assertIsArray($attrs);
        $this->assertSame(self::FILE_ID, $attrs['fileId']);
    }

    public function testResolvesDraftForEditor(): void
    {
        $attrs = $this->resolve('draft', true);
        $this->assertIsArray($attrs);
        $this->assertSame(self::FILE_ID, $attrs['fileId']);
    }

    public function testRejectsDraftForPublicVisitor(): void
    {
        $this->assertNull($this->resolve('draft', false));
    }

    public function testRejectsPendingForPublicVisitor(): void
    {
        $this->assertNull($this->resolve('pending', false));
    }

    public function testRejectsMissingPost(): void
    {
        Functions\when('get_post')->justReturn(null);
        Functions\when('current_user_can')->justReturn(true);

        $form = (new \ReflectionClass(LeadMagnetForm::class))->newInstanceWithoutConstructor();
        $ref = new \ReflectionMethod($form, 'get_block_attributes_from_post');
        if (\PHP_VERSION_ID < 80400) {
            $ref->setAccessible(true);
        }
        $this->assertNull($ref->invoke($form, 7, self::FILE_ID));
    }
}
