<?php

declare(strict_types=1);

/**
 * Integration coverage for the queue idempotency guarantees added in 2.7.19
 * (items #1 + #2). These need a real MySQL connection, so they run under the
 * WordPress test suite (WP_TESTS_DIR) — not the DB-less Brain\Monkey unit suite.
 *
 * What this proves that the unit tests cannot:
 *   - UNIQUE(newsletter_id, recipient_email) makes a duplicate row impossible.
 *   - INSERT … ON DUPLICATE KEY UPDATE re-arms failed/cancelled rows but leaves
 *     pending/sending/sent rows untouched.
 *   - The 2.7.19 dedupe migration collapses pre-existing duplicates, keeping the
 *     most-progressed row per pair, so the ALTER can succeed.
 *
 * The table is built standalone (mirroring Schema's queue definition) so the
 * test targets the exact SQL the plugin runs, without depending on full plugin
 * activation/migration ordering.
 */
final class QueueUniquenessTest extends WP_UnitTestCase
{
    private string $table;

    public function setUp(): void
    {
        parent::setUp();
        global $wpdb;
        $this->table = $wpdb->prefix . 'dpemail_queue_uniq_test';

        $charset = $wpdb->get_charset_collate();
        $wpdb->query("DROP TABLE IF EXISTS {$this->table}");
        $wpdb->query(
            "CREATE TABLE {$this->table} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                newsletter_id bigint(20) unsigned NOT NULL,
                recipient_email varchar(255) NOT NULL,
                recipient_name varchar(255) DEFAULT '',
                status varchar(20) NOT NULL DEFAULT 'pending',
                attempts int(11) NOT NULL DEFAULT 0,
                error_message text NULL,
                scheduled_at datetime NOT NULL,
                priority int(11) NOT NULL DEFAULT 10,
                created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_newsletter_recipient (newsletter_id, recipient_email)
            ) {$charset}"
        );
    }

    public function tearDown(): void
    {
        global $wpdb;
        $wpdb->query("DROP TABLE IF EXISTS {$this->table}");
        parent::tearDown();
    }

    /** The exact idempotent insert SendQueue::queue_newsletter() runs. */
    private function queue_insert(int $newsletter_id, string $email): int|false
    {
        global $wpdb;
        return $wpdb->query($wpdb->prepare(
            "INSERT INTO {$this->table}
                (newsletter_id, recipient_email, recipient_name, status, scheduled_at, priority, created_at)
             VALUES (%d, %s, %s, 'pending', %s, %d, %s)
             ON DUPLICATE KEY UPDATE
                attempts      = IF(status IN ('failed', 'cancelled'), 0, attempts),
                error_message = IF(status IN ('failed', 'cancelled'), NULL, error_message),
                scheduled_at  = IF(status IN ('failed', 'cancelled'), VALUES(scheduled_at), scheduled_at),
                status        = IF(status IN ('failed', 'cancelled'), 'pending', status)",
            $newsletter_id,
            $email,
            'Test Recipient',
            '2026-01-15 12:00:00',
            10,
            '2026-01-15 12:00:00',
        ));
    }

    private function status_of(int $newsletter_id, string $email): ?string
    {
        global $wpdb;
        $val = $wpdb->get_var($wpdb->prepare(
            "SELECT status FROM {$this->table} WHERE newsletter_id = %d AND recipient_email = %s",
            $newsletter_id,
            $email,
        ));
        return $val === null ? null : (string) $val;
    }

    private function row_count(int $newsletter_id, string $email): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table} WHERE newsletter_id = %d AND recipient_email = %s",
            $newsletter_id,
            $email,
        ));
    }

    public function test_duplicate_insert_never_creates_a_second_row(): void
    {
        $this->queue_insert(18446, 'a@example.com');
        $this->queue_insert(18446, 'a@example.com');
        $this->queue_insert(18446, 'a@example.com');

        self::assertSame(1, $this->row_count(18446, 'a@example.com'));
    }

    public function test_requeue_leaves_a_sent_row_untouched(): void
    {
        global $wpdb;
        $this->queue_insert(18446, 'b@example.com');
        $wpdb->query("UPDATE {$this->table} SET status = 'sent' WHERE recipient_email = 'b@example.com'");

        // A second queue_newsletter() pass must NOT resurrect a sent recipient.
        $this->queue_insert(18446, 'b@example.com');

        self::assertSame(1, $this->row_count(18446, 'b@example.com'));
        self::assertSame('sent', $this->status_of(18446, 'b@example.com'));
    }

    public function test_requeue_rearms_a_failed_row_to_pending(): void
    {
        global $wpdb;
        $this->queue_insert(18446, 'c@example.com');
        $wpdb->query(
            "UPDATE {$this->table}
             SET status = 'failed', attempts = 3, error_message = 'boom'
             WHERE recipient_email = 'c@example.com'"
        );

        // "Resend to failures" path: re-queueing re-arms the failed row.
        $this->queue_insert(18446, 'c@example.com');

        self::assertSame(1, $this->row_count(18446, 'c@example.com'));
        self::assertSame('pending', $this->status_of(18446, 'c@example.com'));

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT attempts, error_message FROM {$this->table} WHERE recipient_email = %s",
            'c@example.com',
        ));
        self::assertSame(0, (int) $row->attempts, 'attempts should reset on re-arm');
        self::assertNull($row->error_message, 'error_message should clear on re-arm');
    }

    public function test_dedupe_migration_collapses_to_most_progressed_row(): void
    {
        global $wpdb;

        // Build a table WITHOUT the unique key so we can seed duplicates,
        // mirroring a pre-2.7.19 install that still holds duplicate rows.
        $legacy = $wpdb->prefix . 'dpemail_queue_legacy_test';
        $charset = $wpdb->get_charset_collate();
        $wpdb->query("DROP TABLE IF EXISTS {$legacy}");
        $wpdb->query(
            "CREATE TABLE {$legacy} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                newsletter_id bigint(20) unsigned NOT NULL,
                recipient_email varchar(255) NOT NULL,
                status varchar(20) NOT NULL DEFAULT 'pending',
                PRIMARY KEY (id)
            ) {$charset}"
        );

        // Three rows for the same pair: pending, sent, failed.
        $wpdb->query("INSERT INTO {$legacy} (newsletter_id, recipient_email, status) VALUES
            (18446, 'd@example.com', 'pending'),
            (18446, 'd@example.com', 'sent'),
            (18446, 'd@example.com', 'failed')");

        // The exact collapse the migration runs.
        $wpdb->query(
            "DELETE q FROM {$legacy} q
             JOIN (
                 SELECT id,
                        ROW_NUMBER() OVER (
                            PARTITION BY newsletter_id, recipient_email
                            ORDER BY FIELD(status, 'sent', 'sending', 'pending', 'failed', 'cancelled'), id
                        ) AS rn
                 FROM {$legacy}
             ) ranked ON ranked.id = q.id
             WHERE ranked.rn > 1"
        );

        $surviving = $wpdb->get_results("SELECT status FROM {$legacy} WHERE recipient_email = 'd@example.com'");
        self::assertCount(1, $surviving, 'exactly one row should survive per pair');
        self::assertSame('sent', $surviving[0]->status, 'the most-progressed (sent) row should win');

        // And the ALTER must now succeed.
        $altered = $wpdb->query(
            "ALTER TABLE {$legacy} ADD UNIQUE KEY uniq_newsletter_recipient (newsletter_id, recipient_email)"
        );
        self::assertNotFalse($altered, 'unique key should apply once duplicates are collapsed');

        $wpdb->query("DROP TABLE IF EXISTS {$legacy}");
    }
}
