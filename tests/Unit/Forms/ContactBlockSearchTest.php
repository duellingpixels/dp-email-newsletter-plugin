<?php

use PHPUnit\Framework\TestCase;
use DpemailWP\Forms\ContactForm;

/**
 * Resolve the correct contact-form block's attrs from a parsed block tree:
 * - match by blockId when provided,
 * - descend into innerBlocks (nested in Group/Columns),
 * - fall back to the first contact-form block when blockId is empty/unmatched,
 * - return null when no contact-form block exists.
 */
final class ContactBlockSearchTest extends TestCase
{
    /**
     * @param array<int,array<string,mixed>> $blocks
     * @return array<string,mixed>|null
     */
    private function find(array $blocks, string $blockId): ?array
    {
        $form = (new \ReflectionClass(ContactForm::class))->newInstanceWithoutConstructor();
        $ref = new \ReflectionMethod($form, 'find_contact_form_blocks');
        if (\PHP_VERSION_ID < 80400) {
            $ref->setAccessible(true);
        }
        /** @var array<int,array<string,mixed>> $matches */
        $matches = $ref->invoke($form, $blocks);

        if ($blockId !== '') {
            foreach ($matches as $attrs) {
                if (($attrs['blockId'] ?? '') === $blockId) {
                    return $attrs;
                }
            }
        }

        return $matches[0] ?? null;
    }

    private function cfBlock(string $blockId, string $emails = ''): array
    {
        return [
            'blockName'   => 'dpemail/contact-form',
            'attrs'       => ['blockId' => $blockId, 'notificationEmails' => $emails],
            'innerBlocks' => [],
        ];
    }

    private function group(array $children): array
    {
        return ['blockName' => 'core/group', 'attrs' => [], 'innerBlocks' => $children];
    }

    public function testFindsTopLevelBlockById(): void
    {
        $blocks = [$this->cfBlock('cf-aaa', 'a@example.org'), $this->cfBlock('cf-bbb', 'b@example.org')];
        $this->assertSame('b@example.org', $this->find($blocks, 'cf-bbb')['notificationEmails']);
    }

    public function testFindsNestedBlockById(): void
    {
        $blocks = [$this->group([$this->group([$this->cfBlock('cf-deep', 'deep@example.org')])])];
        $hit = $this->find($blocks, 'cf-deep');
        $this->assertIsArray($hit);
        $this->assertSame('deep@example.org', $hit['notificationEmails']);
    }

    public function testFallsBackToFirstWhenBlockIdEmpty(): void
    {
        $blocks = [$this->cfBlock('cf-first', 'first@example.org'), $this->cfBlock('cf-second', 'second@example.org')];
        $this->assertSame('first@example.org', $this->find($blocks, '')['notificationEmails']);
    }

    public function testFallsBackToFirstWhenBlockIdUnmatched(): void
    {
        $blocks = [$this->cfBlock('cf-first', 'first@example.org')];
        $this->assertSame('first@example.org', $this->find($blocks, 'cf-nope')['notificationEmails']);
    }

    public function testReturnsNullWhenNoContactFormBlock(): void
    {
        $blocks = [$this->group([['blockName' => 'core/paragraph', 'attrs' => [], 'innerBlocks' => []]])];
        $this->assertNull($this->find($blocks, 'cf-anything'));
    }
}
