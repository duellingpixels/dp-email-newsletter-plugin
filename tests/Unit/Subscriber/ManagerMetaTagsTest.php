<?php

declare(strict_types=1);

use DpemailWP\Subscriber\Manager;
use PHPUnit\Framework\TestCase;

// Minimal WP stubs
if (!function_exists('is_email')) {
    function is_email($email)
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}
if (!function_exists('current_time')) {
    function current_time($type)
    {
        return '2025-01-01 00:00:00';
    }
}
if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4()
    {
        return 'uuid-1234';
    }
}
if (!function_exists('get_userdata')) {
    function get_userdata($id)
    {
        return null;
    }
}
if (!function_exists('get_user_by')) {
    function get_user_by($field, $value)
    {
        return null;
    }
}
if (!function_exists('get_option')) {
    function get_option($name, $default = false)
    {
        return $default;
    }
}
if (!function_exists('add_action')) {
    function add_action(...$args)
    {
        return true;
    }
}
if (!function_exists('apply_filters')) {
    function apply_filters($tag, $value)
    {
        return $value;
    }
}
if (!function_exists('do_action')) {
    function do_action(...$args): void
    {
        return;
    }
}
if (!function_exists('class_exists')) {
    // let default work
}

final class ManagerMetaTagsTest extends TestCase
{
    private $originalWpdb;

    protected function setUp(): void
    {
        parent::setUp();
        // Stub $wpdb with basic behavior
        $this->originalWpdb = $GLOBALS['wpdb'] ?? null;
        $wpdb = new class {
            public $prefix = 'wp_';
            public $last_error = '';
            public function get_var($query = null)
            {
                return null;
            }
            public function get_row($query = null)
            {
                return null;
            }
            public function get_results($query = null)
            {
                return [];
            }
            public function prepare($query, ...$args)
            {
                return vsprintf(str_replace(['%s','%d'], ['%s','%d'], $query), $args);
            }
            public function insert($table, $data)
            {
                return 1;
            }
            public function update($table, $data, $where)
            {
                return 1;
            }
            public function delete($table, $where, $formats = null)
            {
                return 1;
            }
            public function query($query)
            {
                return 1;
            }
        };
        $GLOBALS['wpdb'] = $wpdb;
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->originalWpdb;
        parent::tearDown();
    }

    public function testUpdateSubscriberMetaInsertAndUpdate(): void
    {
        $manager = new Manager();
        // Insert
        $ins = $manager->update_subscriber_meta(1, 'foo', 'bar');
        $this->assertEquals(1, $ins);
        // Update
        $upd = $manager->update_subscriber_meta(1, 'foo', 'baz');
        $this->assertEquals(1, $upd);
    }

    public function testGetSubscriberMetaReturnsArray(): void
    {
        $manager = new Manager();
        $meta = $manager->get_subscriber_meta(1);
        $this->assertIsArray($meta);
    }

    public function testGetSubscriberTagsReturnsArray(): void
    {
        $manager = new Manager();
        $tags = $manager->get_subscriber_tags(1);
        $this->assertIsArray($tags);
    }
}
