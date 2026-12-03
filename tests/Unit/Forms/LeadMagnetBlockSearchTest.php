<?php

use PHPUnit\Framework\TestCase;
use DpemailWP\Forms\LeadMagnetForm;

/**
 * Regression test: a lead-magnet block nested inside a layout block (Columns /
 * Group / Cover / Row) must be found when resolving the configured file. The
 * original implementation only scanned top-level blocks via parse_blocks(),
 * so nested forms failed with "This download is not configured correctly."
 */
final class LeadMagnetBlockSearchTest extends TestCase
{
    /**
     * Invoke the private pure recursive search directly (no WP needed).
     *
     * @param array<int,array<string,mixed>> $blocks
     * @return array<string,mixed>|null
     */
    private function find(array $blocks, int $file_id): ?array
    {
        $form = (new \ReflectionClass(LeadMagnetForm::class))->newInstanceWithoutConstructor();
        $ref = new \ReflectionMethod($form, 'find_lead_magnet_block');
        if (\PHP_VERSION_ID < 80400) {
            $ref->setAccessible(true);
        }
        return $ref->invoke($form, $blocks, $file_id);
    }

    private function lmBlock(int $fileId): array
    {
        return ['blockName' => 'dpemail/lead-magnet-form', 'attrs' => ['fileId' => $fileId, 'title' => 'X'], 'innerBlocks' => []];
    }

    private function container(array $children): array
    {
        return ['blockName' => 'core/group', 'attrs' => [], 'innerBlocks' => $children];
    }

    public function testFindsTopLevelBlock(): void
    {
        $blocks = [$this->lmBlock(42)];
        $this->assertSame(42, $this->find($blocks, 42)['fileId']);
    }

    public function testFindsBlockNestedOneLevel(): void
    {
        $blocks = [$this->container([$this->lmBlock(42)])];
        $hit = $this->find($blocks, 42);
        $this->assertIsArray($hit);
        $this->assertSame(42, $hit['fileId']);
    }

    public function testFindsBlockNestedTwoLevels(): void
    {
        $blocks = [$this->container([$this->container([$this->lmBlock(99)])])];
        $hit = $this->find($blocks, 99);
        $this->assertSame(99, $hit['fileId']);
    }

    public function testReturnsNullWhenFileIdDoesNotMatch(): void
    {
        $blocks = [$this->container([$this->lmBlock(42)])];
        $this->assertNull($this->find($blocks, 7));
    }

    public function testReturnsNullWhenNoLeadMagnetBlockPresent(): void
    {
        $blocks = [$this->container([['blockName' => 'core/paragraph', 'attrs' => [], 'innerBlocks' => []]])];
        $this->assertNull($this->find($blocks, 42));
    }

    public function testMatchesByExactFileIdAmongMultipleBlocks(): void
    {
        $blocks = [
            $this->container([$this->lmBlock(10)]),
            $this->lmBlock(20),
        ];
        $this->assertSame(20, $this->find($blocks, 20)['fileId']);
        $this->assertSame(10, $this->find($blocks, 10)['fileId']);
    }
}
