<?php

use PHPUnit\Framework\TestCase;
use DpemailWP\Forms\LeadMagnetForm;

if (!function_exists('get_stylesheet_directory')) { function get_stylesheet_directory() { return '/nonexistent-child'; } }
if (!function_exists('get_template_directory')) { function get_template_directory() { return '/nonexistent-parent'; } }

final class LeadMagnetEmailTemplateTest extends TestCase
{
    public function testLoadEmailTemplateReplacesTokens(): void
    {
        if (!defined('DPEMAIL_WP_PATH')) {
            define('DPEMAIL_WP_PATH', dirname(__DIR__, 3) . '/');
        }
        // Instantiate WITHOUT the constructor to avoid the Manager hook cascade.
        $form = (new \ReflectionClass(LeadMagnetForm::class))->newInstanceWithoutConstructor();
        $ref = new \ReflectionMethod($form, 'load_email_template');
        if (\PHP_VERSION_ID < 80400) {
            $ref->setAccessible(true);
        }
        $html = $ref->invoke($form, 'lead-magnet-delivery', [
            'header' => '<H>', 'footer' => '<F>', 'title' => 'My Title',
            'first_name' => 'Sam', 'intro' => 'Intro text', 'download_url' => 'https://x/y',
            'button_text' => 'Download', 'expiry_notice' => 'Expires soon',
        ]);
        $this->assertStringContainsString('My Title', $html);
        $this->assertStringContainsString('https://x/y', $html);
        $this->assertStringContainsString('<H>', $html);
        $this->assertStringContainsString('<F>', $html);
        $this->assertStringNotContainsString('{{title}}', $html);
    }
}
