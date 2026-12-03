<?php

declare(strict_types=1);

use DpemailWP\Mail\Transport;
use PHPUnit\Framework\TestCase;

if (!function_exists('apply_filters')) {
    function apply_filters($tag, $value)
    {
        return $value;
    }
}
if (!function_exists('get_option')) {
    function get_option($name, $default = [])
    {
        return [];
    }
}
if (!function_exists('did_action')) {
    function did_action($tag)
    {
        return 0;
    }
}
if (!function_exists('add_action')) {
    function add_action(...$args)
    {
        return true;
    }
}
if (!function_exists('do_action')) {
    function do_action(...$args): void
    {
        return;
    }
}

final class TransportTest extends TestCase
{
    public function testInterceptSkipsWhenNoApiKeys(): void
    {
        // intercept_wp_mail() was renamed to short_circuit_wp_mail($pre, $atts) in the
        // pre_wp_mail filter style. With no API key configured, it returns null (let WP
        // proceed normally via the filter chain).
        $transport = new Transport();
        $atts = [
            'to' => 'to@example.com',
            'subject' => 'Hello',
            'message' => 'Body',
        ];
        $result = $transport->short_circuit_wp_mail(null, $atts);
        $this->assertNull($result);
    }
}
