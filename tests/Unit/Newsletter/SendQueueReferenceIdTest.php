<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Newsletter;

use DpemailWP\Newsletter\SendQueue;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for the deterministic provider reference key (item #2).
 *
 * The DB-level idempotency guarantees (UNIQUE key + INSERT … ON DUPLICATE KEY
 * UPDATE re-arm) require a real database and are exercised in the Integration
 * suite (WP_TESTS_DIR), not here.
 */
final class SendQueueReferenceIdTest extends TestCase
{
    public function test_reference_id_is_deterministic_for_the_same_row(): void
    {
        $a = SendQueue::build_reference_id(18446, 12345);
        $b = SendQueue::build_reference_id(18446, 12345);

        self::assertSame($a, $b, 'Same (newsletter, queue row) must yield the same reference id');
    }

    public function test_reference_id_differs_per_queue_row(): void
    {
        $row1 = SendQueue::build_reference_id(18446, 1);
        $row2 = SendQueue::build_reference_id(18446, 2);

        self::assertNotSame($row1, $row2, 'Different queue rows must yield different reference ids');
    }

    public function test_reference_id_differs_per_newsletter(): void
    {
        $nl1 = SendQueue::build_reference_id(1, 99);
        $nl2 = SendQueue::build_reference_id(2, 99);

        self::assertNotSame($nl1, $nl2, 'Different newsletters must yield different reference ids');
    }

    public function test_reference_id_matches_maileroo_format(): void
    {
        $ref = SendQueue::build_reference_id(18446, 12345);

        // Maileroo's reference_id is a 24-character lowercase hex string.
        self::assertSame(24, \strlen($ref));
        self::assertMatchesRegularExpression('/^[0-9a-f]{24}$/', $ref);
    }
}
