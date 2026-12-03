<?php

declare(strict_types=1);

class ImportSubscribersTest extends WP_UnitTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(has_action('wp_ajax_dpemail_import_subscribers') !== false);
    }

    public function testImportWithoutFileReturnsError(): void
    {
        $_POST = [
            'action' => 'dpemail_import_subscribers',
            'nonce' => wp_create_nonce('dpemail_tools'),
            'default_status' => 'active',
            'update_existing' => 'skip',
        ];
        // Simulate missing file
        $_FILES = [];

        ob_start();
        try {
            do_action('wp_ajax_dpemail_import_subscribers');
        } catch (Throwable $t) {
        }
        $output = ob_get_clean();

        $this->assertStringContainsString('No file uploaded', $output);
    }
}
