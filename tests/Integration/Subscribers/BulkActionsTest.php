<?php

declare(strict_types=1);

class BulkActionsTest extends WP_UnitTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(has_action('wp_ajax_dpemail_bulk_action_subscribers') !== false);
    }

    public function testBulkActionNoSelection(): void
    {
        $_POST = [
            'action' => 'dpemail_bulk_action_subscribers',
            'nonce' => wp_create_nonce('dpemail_subscribers'),
            'bulk_action' => 'delete',
            'subscriber_ids' => [],
        ];

        ob_start();
        try {
            do_action('wp_ajax_dpemail_bulk_action_subscribers');
        } catch (Throwable $t) {
        }
        $output = ob_get_clean();

        $this->assertStringContainsString('No subscribers selected', $output);
    }
}
