<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Utils;

use DpemailWP\Utils\Logger;
use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Brain\Monkey\Functions;

final class LoggerGatingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\when('apply_filters')->returnArg(2);
        Functions\when('current_time')->justReturn('2026-04-14 00:00:00');
        Functions\when('do_action')->justReturn(null);
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_info_is_suppressed_when_level_is_warning(): void
    {
        Functions\when('get_option')->justReturn(['log_level' => 'warning']);
        $logger = new Logger();

        $reflection = new \ReflectionMethod(Logger::class, 'should_log');

        self::assertFalse($reflection->invoke($logger, 'info'));
        self::assertFalse($reflection->invoke($logger, 'debug'));
        self::assertTrue($reflection->invoke($logger, 'warning'));
        self::assertTrue($reflection->invoke($logger, 'error'));
    }

    public function test_debug_level_enables_all_levels(): void
    {
        Functions\when('get_option')->justReturn(['log_level' => 'debug']);
        $logger = new Logger();

        $reflection = new \ReflectionMethod(Logger::class, 'should_log');

        self::assertTrue($reflection->invoke($logger, 'debug'));
        self::assertTrue($reflection->invoke($logger, 'info'));
        self::assertTrue($reflection->invoke($logger, 'warning'));
        self::assertTrue($reflection->invoke($logger, 'error'));
    }

    public function test_default_level_is_warning_when_wp_debug_off(): void
    {
        Functions\when('get_option')->justReturn([]);
        if (!defined('WP_DEBUG')) {
            define('WP_DEBUG', false);
        }
        $logger = new Logger();

        $reflection = new \ReflectionMethod(Logger::class, 'should_log');

        self::assertFalse($reflection->invoke($logger, 'info'));
        self::assertTrue($reflection->invoke($logger, 'warning'));
    }
}
