<?php

declare(strict_types=1);

use DpemailWP\Subscriber\Manager;
use PHPUnit\Framework\TestCase;

// WP stubs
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
if (!function_exists('is_email')) {
    function is_email($e)
    {
        return filter_var($e, FILTER_VALIDATE_EMAIL) !== false;
    }
}
if (!function_exists('current_time')) {
    function current_time($t)
    {
        return '2025-01-01 00:00:00';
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
if (!function_exists('apply_filters')) {
    function apply_filters($tag, $value)
    {
        return $value;
    }
}

final class ManagerCrudTest extends TestCase
{
    private $originalWpdb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalWpdb = $GLOBALS['wpdb'] ?? null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->originalWpdb;
        parent::tearDown();
    }

    public function testCreateOrUpdateSubscriberCreatesNewWhenNotExisting(): void
    {
        // $wpdb stub: no existing subscriber; insert returns id 99
        $wpdb = new class {
            public $prefix = 'wp_';
            public $insert_id = 99;
            public $last_error = '';
            public function get_var($query = null)
            {
                return null;
            }
            public function get_row($query = null)
            {
                return null;
            }
            public function prepare($q, ...$a)
            {
                return vsprintf(str_replace(['%s','%d'], ['%s','%d'], $q), $a);
            }
            public function insert($table, $data)
            {
                return 1;
            }
            public function update($t, $d, $w)
            {
                return 1;
            }
        };
        $GLOBALS['wpdb'] = $wpdb;

        $manager = new Manager();
        $id = $manager->create_or_update_subscriber('new@example.com', [
            'first_name' => 'Alice',
            'source' => 'unit_test',
        ]);
        $this->assertSame(99, $id);
    }

    public function testCreateOrUpdateSubscriberUpdatesExisting(): void
    {
        // $wpdb stub: existing subscriber id 5, capture update data
        $wpdb = new class {
            public $prefix = 'wp_';
            public $lastUpdateData = null;
            public $last_error = '';
            public function get_var($query = null)
            {
                return null;
            }
            public function get_row($query = null)
            {
                return (object) ['id' => 5, 'email' => 'exists@example.com'];
            }
            public function prepare($q, ...$a)
            {
                return vsprintf(str_replace(['%s','%d'], ['%s','%d'], $q), $a);
            }
            public function insert($table, $data)
            {
                return 1;
            }
            public function update($table, $data, $where)
            {
                $this->lastUpdateData = $data;
                return 1;
            }
        };
        $GLOBALS['wpdb'] = $wpdb;

        $manager = new Manager();
        $result = $manager->create_or_update_subscriber('exists@example.com', [
            'first_name' => 'Bob',
        ]);
        $this->assertTrue($result);
        // Ensure updated_at was stamped inside update_subscriber
        $this->assertIsArray($GLOBALS['wpdb']->lastUpdateData);
        $this->assertArrayHasKey('updated_at', $GLOBALS['wpdb']->lastUpdateData);
        $this->assertSame('2025-01-01 00:00:00', $GLOBALS['wpdb']->lastUpdateData['updated_at']);
    }

    public function testUpdateSubscriberAddsUpdatedAt(): void
    {
        $wpdb = new class {
            public $prefix = 'wp_';
            public $lastUpdateData = null;
            public function get_var($query = null)
            {
                return null;
            }
            public function prepare($q, ...$a)
            {
                return vsprintf(str_replace(['%s','%d'], ['%s','%d'], $q), $a);
            }
            public function update($table, $data, $where)
            {
                $this->lastUpdateData = $data;
                return 1;
            }
        };
        $GLOBALS['wpdb'] = $wpdb;

        $manager = new Manager();
        $ok = $manager->update_subscriber(7, ['first_name' => 'Charlie']);
        $this->assertTrue($ok);
        $this->assertArrayHasKey('updated_at', $GLOBALS['wpdb']->lastUpdateData);
        $this->assertSame('2025-01-01 00:00:00', $GLOBALS['wpdb']->lastUpdateData['updated_at']);
    }
}
