<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Newsletter;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Database\TableResolver;
use DpemailWP\Newsletter\RecipientEligibility;
use PHPUnit\Framework\TestCase;

/**
 * Who may be sent a newsletter: an address the subscribers table holds must be
 * "active". Pending, lead, unsubscribed, bounced and complained addresses are
 * removed from every audience, compared without regard to upper or lower case.
 */
final class RecipientEligibilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        TableResolver::reset();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
        TableResolver::reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    /** @return array<string, array{0: string}> */
    public static function blockedStatuses(): array
    {
        return [
            'pending' => ['pending'],
            'lead' => ['lead'],
            'unsubscribed' => ['unsubscribed'],
            'bounced' => ['bounced'],
            'complained' => ['complained'],
        ];
    }

    public function testTheRuleNamesTheFiveBlockedStatuses(): void
    {
        $this->assertSame(
            ['pending', 'lead', 'unsubscribed', 'bounced', 'complained'],
            RecipientEligibility::BLOCKED_STATUSES,
        );
        foreach (RecipientEligibility::BLOCKED_STATUSES as $status) {
            $this->assertFalse(RecipientEligibility::status_is_eligible($status));
        }
        $this->assertTrue(RecipientEligibility::status_is_eligible('active'));
        $this->assertFalse(RecipientEligibility::status_is_eligible('inactive'));
    }

    /**
     * @dataProvider blockedStatuses
     */
    public function testAnAddressHeldWithABlockedStatusIsRemoved(string $status): void
    {
        $recipients = [
            ['email' => 'ok@example.com', 'name' => 'Ok', 'user_id' => 0],
            ['email' => 'no@example.com', 'name' => 'No', 'user_id' => 7],
        ];

        $kept = RecipientEligibility::filter($recipients, ['no@example.com' => $status]);

        $this->assertSame(['ok@example.com'], array_column($kept, 'email'));
    }

    public function testAddressesAreComparedWithoutRegardToCase(): void
    {
        // A WordPress user account spelt with capitals; the subscribers table
        // holds the same address in lower case as unsubscribed.
        $recipients = [
            ['email' => 'Jo.Citizen@Example.COM', 'name' => 'Jo', 'user_id' => 12],
            ['email' => '  Bounce@example.com ', 'name' => 'B', 'user_id' => 13],
            ['email' => 'keep@example.com', 'name' => 'Keep', 'user_id' => 14],
        ];
        $blocked = [
            'jo.citizen@example.com' => 'unsubscribed',
            'bounce@example.com' => 'bounced',
        ];

        $kept = RecipientEligibility::filter($recipients, $blocked);

        $this->assertSame(['keep@example.com'], array_column($kept, 'email'));
    }

    public function testAnAddressTheSubscribersTableDoesNotHoldIsKept(): void
    {
        $recipients = [['email' => 'customer@example.com', 'name' => 'C', 'user_id' => 3]];

        $kept = RecipientEligibility::filter($recipients, ['someone.else@example.com' => 'unsubscribed']);

        $this->assertCount(1, $kept);
        $this->assertSame('customer@example.com', $kept[0]['email']);
        $this->assertSame(3, $kept[0]['user_id']);
    }

    public function testEmptyAddressesAndRepeatsAreRemoved(): void
    {
        $recipients = [
            ['email' => '', 'name' => 'Nobody', 'user_id' => 0],
            ['name' => 'No email key'],
            ['email' => 'same@example.com', 'name' => 'First', 'user_id' => 0],
            ['email' => 'SAME@example.com', 'name' => 'Second', 'user_id' => 0],
        ];

        $kept = RecipientEligibility::filter($recipients, []);

        $this->assertCount(1, $kept);
        $this->assertSame('First', $kept[0]['name']);
    }

    public function testBlockedAddressesReadsEveryStatusExceptActiveInLowerCase(): void
    {
        Functions\when('get_option')->justReturn(false);

        $wpdb = new class {
            public string $prefix = 'wp_';
            public string $last_query = '';

            public function prepare(string $query, ...$args): string
            {
                foreach ($args as $arg) {
                    $query = preg_replace('/%s/', "'" . $arg . "'", $query, 1);
                }
                return $query;
            }

            public function get_var(string $query)
            {
                return 'wp_emailit_subscribers';
            }

            public function get_results(string $query): array
            {
                $this->last_query = $query;
                return [
                    (object) ['email' => 'Pending@Example.com', 'status' => 'pending'],
                    (object) ['email' => 'gone@example.com', 'status' => 'unsubscribed'],
                    (object) ['email' => 'complaint@example.com', 'status' => 'complained'],
                ];
            }
        };
        $GLOBALS['wpdb'] = $wpdb;

        $blocked = RecipientEligibility::blocked_addresses();

        $this->assertStringContainsString("status <> 'active'", $wpdb->last_query);
        $this->assertSame(
            [
                'pending@example.com' => 'pending',
                'gone@example.com' => 'unsubscribed',
                'complaint@example.com' => 'complained',
            ],
            $blocked,
        );
    }

    public function testTheQueueAppliesTheRuleAndNoAudienceQueryIncludesPending(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 3) . '/src/Newsletter/SendQueue.php');

        // The rule runs inside queue_newsletter(), on the merged recipient list.
        $start = strpos($source, 'public function queue_newsletter(');
        $end = strpos($source, 'public function setup_cron_schedules(');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $queue_method = substr($source, (int) $start, (int) $end - (int) $start);
        $this->assertStringContainsString(
            'RecipientEligibility::filter($recipients, RecipientEligibility::blocked_addresses())',
            $queue_method,
        );
        $this->assertLessThan(
            strpos($queue_method, 'INSERT INTO $queue_table'),
            strpos($queue_method, 'RecipientEligibility::filter('),
            'The rule must run before any row is added to the queue.',
        );

        // "All subscribers" no longer selects people who have not confirmed.
        $this->assertStringNotContainsString("status IN ('active', 'pending')", $source);
    }
}
