<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Forms;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use DpemailWP\Forms\RateLimiter;
use PHPUnit\Framework\TestCase;

/**
 * The public forms share one per-IP rate limit. Each form keeps its own count
 * per visitor address, and the dpemail_form_rate_limit filter adjusts it.
 */
final class RateLimiterTest extends TestCase
{
    /** @var array<string,mixed> */
    private array $store = [];

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        $this->store = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.5';

        Functions\when('sanitize_text_field')->returnArg(1);
        Functions\when('wp_unslash')->returnArg(1);
        Functions\when('get_transient')->alias(fn($key) => $this->store[$key] ?? false);
        Functions\when('set_transient')->alias(function ($key, $value) {
            $this->store[$key] = $value;
            return true;
        });
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_allows_up_to_the_default_limit_then_blocks(): void
    {
        for ($i = 0; $i < RateLimiter::DEFAULT_LIMIT; $i++) {
            self::assertTrue(RateLimiter::allow('contact'), 'attempt ' . ($i + 1) . ' should pass');
        }
        self::assertFalse(RateLimiter::allow('contact'));
    }

    public function test_each_form_has_its_own_count(): void
    {
        for ($i = 0; $i < RateLimiter::DEFAULT_LIMIT; $i++) {
            RateLimiter::allow('contact');
        }
        self::assertFalse(RateLimiter::allow('contact'));
        self::assertTrue(RateLimiter::allow('signup'));
        self::assertTrue(RateLimiter::allow('lead_magnet'));
    }

    public function test_each_ip_has_its_own_count(): void
    {
        for ($i = 0; $i < RateLimiter::DEFAULT_LIMIT; $i++) {
            RateLimiter::allow('signup');
        }
        self::assertFalse(RateLimiter::allow('signup'));

        $_SERVER['REMOTE_ADDR'] = '203.0.113.6';
        self::assertTrue(RateLimiter::allow('signup'));
    }

    public function test_filter_changes_the_limit(): void
    {
        Filters\expectApplied('dpemail_form_rate_limit')->andReturn(['limit' => 2, 'window' => 60]);

        self::assertTrue(RateLimiter::allow('contact'));
        self::assertTrue(RateLimiter::allow('contact'));
        self::assertFalse(RateLimiter::allow('contact'));
    }

    public function test_limit_of_zero_turns_the_limit_off(): void
    {
        Filters\expectApplied('dpemail_form_rate_limit')->andReturn(['limit' => 0, 'window' => 60]);

        for ($i = 0; $i < 50; $i++) {
            self::assertTrue(RateLimiter::allow('contact'));
        }
        self::assertSame([], $this->store);
    }

    public function test_an_expired_window_starts_a_new_count(): void
    {
        for ($i = 0; $i < RateLimiter::DEFAULT_LIMIT; $i++) {
            RateLimiter::allow('contact');
        }
        self::assertFalse(RateLimiter::allow('contact'));

        foreach ($this->store as $key => $state) {
            $state['start'] = time() - RateLimiter::DEFAULT_WINDOW - 1;
            $this->store[$key] = $state;
        }
        self::assertTrue(RateLimiter::allow('contact'));
    }

    // --- Client IP: REMOTE_ADDR only, with a filter for trusted proxies ---

    public function test_client_ip_ignores_forwarded_headers(): void
    {
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.9';
        $_SERVER['HTTP_CLIENT_IP']       = '198.51.100.10';

        try {
            self::assertSame('203.0.113.5', RateLimiter::client_ip('signup'));
        } finally {
            unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CLIENT_IP']);
        }
    }

    public function test_client_ip_filter_can_supply_the_real_address(): void
    {
        Filters\expectApplied('dpemail_form_client_ip')
            ->with('203.0.113.5', 'signup')
            ->andReturn('198.51.100.20');

        self::assertSame('198.51.100.20', RateLimiter::client_ip('signup'));
    }

    public function test_client_ip_filter_value_that_is_not_an_ip_is_ignored(): void
    {
        Filters\expectApplied('dpemail_form_client_ip')->andReturn('not-an-ip');

        self::assertSame('203.0.113.5', RateLimiter::client_ip('signup'));
    }

    public function test_signup_form_uses_the_same_client_ip(): void
    {
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.9';

        try {
            $form   = (new \ReflectionClass(\DpemailWP\Forms\SignupForm::class))->newInstanceWithoutConstructor();
            $method = new \ReflectionMethod(\DpemailWP\Forms\SignupForm::class, 'get_client_ip');
            self::assertSame('203.0.113.5', $method->invoke($form));
        } finally {
            unset($_SERVER['HTTP_X_FORWARDED_FOR']);
        }
    }

    public function test_missing_ip_is_not_limited(): void
    {
        unset($_SERVER['REMOTE_ADDR']);

        for ($i = 0; $i < 50; $i++) {
            self::assertTrue(RateLimiter::allow('contact'));
        }
    }
}
