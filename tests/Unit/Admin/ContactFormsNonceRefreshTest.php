<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Admin\ContactForms;
use DpemailWP\Database\TableResolver;
use PHPUnit\Framework\TestCase;

/**
 * Security plugins that rotate the WP session token (some hardened
 * hosting stacks, for example) invalidate every nonce already printed into an open
 * admin page. The Contact Forms screen re-issues its nonce over the heartbeat
 * so long-lived tabs keep working instead of returning "Security check failed".
 */
final class ContactFormsNonceRefreshTest extends TestCase
{
    private ContactForms $contact_forms;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        $GLOBALS['wpdb'] = new class () {
            public string $prefix = 'wp_';

            public function prepare(string $query, mixed ...$args): string
            {
                return $query;
            }

            public function get_var(string $query): string
            {
                return '';
            }
        };

        Functions\when('get_option')->justReturn(false);
        Functions\when('__')->returnArg();

        TableResolver::reset();

        $this->contact_forms = new ContactForms();
    }

    protected function tearDown(): void
    {
        TableResolver::reset();
        unset($GLOBALS['wpdb']);
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_heartbeat_returns_a_fresh_nonce_when_the_page_asks_for_one(): void
    {
        Functions\when('current_user_can')->justReturn(true);
        Functions\expect('wp_create_nonce')
            ->once()
            ->with('dpemail_contact_forms_nonce')
            ->andReturn('fresh-nonce');

        $response = $this->contact_forms->refresh_heartbeat_nonce(
            [],
            ['dpemail_contact_forms_refresh_nonce' => 1],
        );

        self::assertSame('fresh-nonce', $response['dpemail_contact_forms_nonce']);
    }

    public function test_heartbeat_stays_silent_when_the_page_did_not_ask(): void
    {
        Functions\when('current_user_can')->justReturn(true);
        Functions\expect('wp_create_nonce')->never();

        $response = $this->contact_forms->refresh_heartbeat_nonce(['existing' => 'value'], []);

        self::assertSame(['existing' => 'value'], $response);
    }

    /**
     * `heartbeat_received` alone is not enough: a session-token rotation kills
     * the heartbeat's own nonce, and wp_ajax_heartbeat() sends its response
     * right after `wp_refresh_nonces` without ever reaching
     * `heartbeat_received`. Dropping this registration would make the refresh
     * fail in precisely the case it exists to handle.
     */
    public function test_the_refresh_is_hooked_to_wp_refresh_nonces(): void
    {
        Monkey\Filters\expectAdded('wp_refresh_nonces')->once();

        new ContactForms();

        // Mockery verifies on tearDown; tell PHPUnit this test did assert.
        $this->addToAssertionCount(1);
    }

    public function test_heartbeat_issues_no_nonce_to_a_user_without_the_capability(): void
    {
        Functions\when('current_user_can')->justReturn(false);
        Functions\expect('wp_create_nonce')->never();

        $response = $this->contact_forms->refresh_heartbeat_nonce(
            [],
            ['dpemail_contact_forms_refresh_nonce' => 1],
        );

        self::assertArrayNotHasKey('dpemail_contact_forms_nonce', $response);
    }
}
