<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

if (!function_exists('update_option')) {
    function update_option($name, $value, $autoload = true)
    {
        $GLOBALS['_test_options_tr'][$name] = $value;
        return true;
    }
}
if (!function_exists('delete_option')) {
    function delete_option($name)
    {
        unset($GLOBALS['_test_options_tr'][$name]);
        return true;
    }
}
if (!function_exists('get_option')) {
    function get_option($name, $default = false)
    {
        return $GLOBALS['_test_options_tr'][$name] ?? $default;
    }
}

class TableResolverTest extends TestCase
{
    private $originalWpdb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalWpdb = $GLOBALS['wpdb'] ?? null;
        $GLOBALS['wpdb'] = new class {
            public $prefix = 'wp_';
            public function get_var($query = null)
            {
                return null;
            }
            public function prepare($q, ...$a)
            {
                return sprintf(str_replace('%s', '%s', $q), ...$a);
            }
        };
        \DpemailWP\Database\TableResolver::reset();
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->originalWpdb;
        \DpemailWP\Database\TableResolver::reset();
        parent::tearDown();
    }

    public function testPrefersConfiguredPrefix(): void
    {
        // Simulate option toggle
        update_option('dpemail_use_new_prefix', true);
        \DpemailWP\Database\TableResolver::reset();
        global $wpdb;
        $table = \DpemailWP\Database\TableResolver::get('events');
        $this->assertStringContainsString($wpdb->prefix . 'dpemail_events', $table);
    }

    public function testFallsBackToCanonicalPrefixWhenNeitherTableExists(): void
    {
        // With option disabled and no physical tables present (get_var returns null),
        // TableResolver defaults to the canonical dpemail_ prefix.
        delete_option('dpemail_use_new_prefix');
        \DpemailWP\Database\TableResolver::reset();
        global $wpdb;
        $table = \DpemailWP\Database\TableResolver::get('queue');
        $this->assertStringContainsString($wpdb->prefix . 'dpemail_queue', $table);
    }
}
