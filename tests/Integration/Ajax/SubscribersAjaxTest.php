<?php

declare(strict_types=1);

/**
 * Integration tests for Subscribers AJAX (requires WP test suite)
 */
class SubscribersAjaxTest extends WP_UnitTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        // Ensure plugin is loaded via bootstrap
        $this->assertTrue(did_action('plugins_loaded') > 0);
        $this->assertTrue(has_action('wp_ajax_dpemail_delete_subscriber') !== false);
    }

    public function testDeleteSubscriberNoNonce(): void
    {
        $_POST = [
            'action' => 'dpemail_delete_subscriber',
            // missing nonce
            'subscriber_id' => 123,
        ];

        ob_start();
        try {
            do_action('wp_ajax_dpemail_delete_subscriber');
        } catch (Throwable $t) {
            // wp_die may throw; ignore
        }
        $output = ob_get_clean();

        $this->assertStringContainsString('Security check failed', $output);
    }
}
