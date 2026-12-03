<?php

use PHPUnit\Framework\TestCase;
use DpemailWP\Subscriber\Manager;

// Minimal WP stubs
if (!function_exists('add_action')) { function add_action(...$args) { return true; } }
if (!function_exists('is_email')) { function is_email($e) { return filter_var($e, FILTER_VALIDATE_EMAIL) !== false; } }
if (!function_exists('get_option')) { function get_option($name, $default = false) { return $default; } }
if (!function_exists('current_time')) { function current_time($t) { return date('Y-m-d H:i:s'); } }
if (!function_exists('do_action')) { function do_action(...$args) { return; } }
if (!function_exists('apply_filters')) { function apply_filters($tag, $value) { return $value; } }

final class ManagerTest extends TestCase
{
    public function testCreateOrUpdateSubscriberRejectsInvalidEmail(): void
    {
        $manager = new Manager();
        $result = $manager->create_or_update_subscriber('not-an-email');
        $this->assertFalse($result);
    }
}
