<?php

use PHPUnit\Framework\TestCase;

// WordPress function stubs needed by the constructor
if (!function_exists('add_action')) {
    function add_action($hook, $callback, $priority = 10, $args = 1) {}
}

final class ContactFormFieldsTest extends TestCase
{
    private \DpemailWP\Api\ContactFormFields $endpoint;

    protected function setUp(): void
    {
        $this->endpoint = new \DpemailWP\Api\ContactFormFields();
    }

    public function testExtractFieldNamesReturnsEmptyForNoPosts(): void
    {
        $result = $this->endpoint->extract_field_names_from_blocks([]);
        $this->assertSame([], $result);
    }

    public function testExtractFieldNamesIgnoresBuiltIns(): void
    {
        $blocks = [[
            'blockName' => 'dpemail/contact-form',
            'attrs' => [
                'fields' => [
                    ['kind' => 'built_in', 'name' => 'email', 'label' => 'Email', 'type' => 'email'],
                    ['kind' => 'custom', 'name' => 'budget', 'label' => 'Budget', 'type' => 'select'],
                ],
            ],
            'innerBlocks' => [],
        ]];

        $result = $this->endpoint->extract_field_names_from_blocks($blocks);

        $this->assertCount(1, $result);
        $this->assertSame('budget', $result[0]['name']);
        $this->assertSame('Budget', $result[0]['label']);
        $this->assertSame('select', $result[0]['type']);
    }

    public function testExtractFieldNamesDuplicatesByName(): void
    {
        $blocks = [
            [
                'blockName' => 'dpemail/contact-form',
                'attrs' => ['fields' => [['kind' => 'custom', 'name' => 'budget', 'label' => 'Budget', 'type' => 'text']]],
                'innerBlocks' => [],
            ],
            [
                'blockName' => 'dpemail/contact-form',
                'attrs' => ['fields' => [['kind' => 'custom', 'name' => 'budget', 'label' => 'Budget Range', 'type' => 'select']]],
                'innerBlocks' => [],
            ],
        ];

        $result = $this->endpoint->extract_field_names_from_blocks($blocks);

        $this->assertCount(1, $result);
        $this->assertSame('budget', $result[0]['name']);
    }

    public function testExtractFieldNamesIgnoresNonContactFormBlocks(): void
    {
        $blocks = [[
            'blockName' => 'core/paragraph',
            'attrs' => ['content' => 'Hello'],
            'innerBlocks' => [],
        ]];

        $result = $this->endpoint->extract_field_names_from_blocks($blocks);
        $this->assertSame([], $result);
    }

    public function testExtractFieldNamesSkipsFieldsWithEmptyName(): void
    {
        $blocks = [[
            'blockName' => 'dpemail/contact-form',
            'attrs' => ['fields' => [['kind' => 'custom', 'name' => '', 'label' => 'Empty', 'type' => 'text']]],
            'innerBlocks' => [],
        ]];

        $result = $this->endpoint->extract_field_names_from_blocks($blocks);
        $this->assertSame([], $result);
    }
}
