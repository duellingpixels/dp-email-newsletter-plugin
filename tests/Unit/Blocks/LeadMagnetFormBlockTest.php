<?php

use PHPUnit\Framework\TestCase;

if (!function_exists('__')) { function __($t, $d = null) { return $t; } }
if (!function_exists('esc_attr')) { function esc_attr($t) { return $t; } }
if (!function_exists('esc_html')) { function esc_html($t) { return $t; } }
if (!function_exists('esc_url')) { function esc_url($t) { return $t; } }
if (!function_exists('esc_html__')) { function esc_html__($t, $d = null) { return $t; } }
if (!function_exists('esc_html_e')) { function esc_html_e($t, $d = null) { echo $t; } }
if (!function_exists('wp_kses_post')) { function wp_kses_post($t) { return $t; } }
if (!function_exists('get_the_ID')) { function get_the_ID() { return 0; } }
if (!function_exists('get_option')) { function get_option($k, $d = false) { return $d; } }
if (!function_exists('add_action')) { function add_action($h, $c, $p = 10, $a = 1) {} }
if (!function_exists('add_filter')) { function add_filter($h, $c, $p = 10, $a = 1) {} }
if (!function_exists('apply_filters')) { function apply_filters($t, $v, ...$a) { return $v; } }
if (!function_exists('do_action')) { function do_action($t, ...$a) {} }

final class LeadMagnetFormBlockTest extends TestCase
{
    private function handler()
    {
        // Constructor references not-yet-existing methods; bypass it.
        $h = (new \ReflectionClass(\DpemailWP\Forms\LeadMagnetForm::class))->newInstanceWithoutConstructor();
        $tp = new \ReflectionProperty($h, 'turnstile');
        if (\PHP_VERSION_ID < 80400) { $tp->setAccessible(true); }
        $tp->setValue($h, new \DpemailWP\Api\TurnstileVerifier());
        return $h;
    }

    public function testRenderFromBlockProducesFormWithEmailField(): void
    {
        $html = $this->handler()->render_from_block([
            'fileId' => 42, 'title' => 'Get the white paper',
            'buttonText' => 'Get the download', 'block_post_id' => 0,
        ]);
        $this->assertStringContainsString('<form', $html);
        $this->assertStringContainsString('Get the white paper', $html);
        $this->assertStringContainsString('name="email"', $html);
        $this->assertStringContainsString('dpemail-lead-magnet-form', $html);
    }

    public function testRenderShowsNotConfiguredNoticeWhenFileIdMissing(): void
    {
        // No turnstile needed: the not-configured branch returns before touching it.
        $h = (new \ReflectionClass(\DpemailWP\Forms\LeadMagnetForm::class))->newInstanceWithoutConstructor();
        $html = $h->render_from_block(['fileId' => 0, 'block_post_id' => 0]);
        $this->assertStringContainsString('not configured', strtolower($html));
    }
}
