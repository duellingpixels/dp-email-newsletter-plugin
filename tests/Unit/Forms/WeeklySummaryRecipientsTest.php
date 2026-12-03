<?php

use PHPUnit\Framework\TestCase;
use DpemailWP\Forms\WeeklySummary;
use Brain\Monkey;
use Brain\Monkey\Functions;

// Guarded WP stubs — is_email/sanitize_email are defined unguarded in other
// test files (ManagerMetaTagsTest, MailerooClientTest), so guard here too.
// ONE mechanism only: file-scope shims, NOT Brain Monkey when() for these two.
if (!function_exists('is_email')) {
    function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : false; }
}
if (!function_exists('sanitize_email')) {
    function sanitize_email($email) { return trim((string) $email); }
}

/**
 * parse_recipients() must validate the trimmed raw value BEFORE sanitizing,
 * drop empty/invalid entries, and dedupe case-insensitively (first wins).
 * normalize_recipients() is implode(', ', parse_recipients()).
 */
final class WeeklySummaryRecipientsTest extends TestCase
{
    public function testSingleValidAddressPassesThrough(): void
    {
        self::assertSame(['jane@example.com'], WeeklySummary::parse_recipients('jane@example.com'));
        self::assertSame('jane@example.com', WeeklySummary::normalize_recipients('jane@example.com'));
    }

    public function testMultipleValidAddressesSplitAndPreserveOrder(): void
    {
        self::assertSame(
            ['a@example.com', 'b@example.com', 'c@example.com'],
            WeeklySummary::parse_recipients('a@example.com,b@example.com,c@example.com'),
        );
    }

    public function testWhitespaceAroundEachPieceIsTrimmed(): void
    {
        self::assertSame(
            ['a@example.com', 'b@example.com'],
            WeeklySummary::parse_recipients('  a@example.com ,   b@example.com  '),
        );
    }

    public function testEmptyStringYieldsEmpty(): void
    {
        self::assertSame([], WeeklySummary::parse_recipients(''));
        self::assertSame('', WeeklySummary::normalize_recipients(''));
    }

    public function testAllInvalidYieldsEmpty(): void
    {
        self::assertSame([], WeeklySummary::parse_recipients('not-an-email, also bad'));
        self::assertSame('', WeeklySummary::normalize_recipients('nope'));
    }

    public function testMixedValidAndInvalidDropsInvalidKeepsValid(): void
    {
        self::assertSame(
            ['good@example.com'],
            WeeklySummary::parse_recipients('good@example.com, not-an-email'),
        );
    }

    public function testCaseInsensitiveDedupeKeepsFirstOccurrence(): void
    {
        self::assertSame(
            ['Jane@Example.com'],
            WeeklySummary::parse_recipients('Jane@Example.com, jane@example.com'),
        );
    }

    public function testEmptyPiecesFromExtraCommasAreSkipped(): void
    {
        self::assertSame(
            ['a@example.com'],
            WeeklySummary::parse_recipients('a@example.com,,'),
        );
    }

    public function testNormalizeJoinsWithCommaSpace(): void
    {
        self::assertSame(
            'a@example.com, b@example.com',
            WeeklySummary::normalize_recipients('a@example.com,b@example.com'),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function testResolveUsesConfiguredMultiValue(): void
    {
        $recipients = WeeklySummary::resolve_recipients([
            'weekly_summary_email' => 'a@example.com, b@example.com',
        ]);
        self::assertSame(['a@example.com', 'b@example.com'], $recipients);
    }

    public function testResolveFallsBackToAdminNotificationEmailWhenWeeklyBlank(): void
    {
        $recipients = WeeklySummary::resolve_recipients([
            'weekly_summary_email'      => '',
            'admin_notification_email'  => 'notify@example.com',
        ]);
        self::assertSame(['notify@example.com'], $recipients);
    }

    public function testResolveFallsBackToAdminEmailWhenBothBlank(): void
    {
        Functions\when('get_option')->justReturn('site-admin@example.com');
        $recipients = WeeklySummary::resolve_recipients([]);
        self::assertSame(['site-admin@example.com'], $recipients);
    }

    public function testNonEmptyInvalidConfiguredValueBlocksFallback(): void
    {
        // Deliberate preserved behaviour: a non-empty but invalid weekly value
        // is selected by !empty(), parses to empty, and does NOT fall back to
        // the valid admin_notification_email.
        $recipients = WeeklySummary::resolve_recipients([
            'weekly_summary_email'     => 'garbage-not-an-email',
            'admin_notification_email' => 'notify@example.com',
        ]);
        self::assertSame([], $recipients);
    }

    public function testNormalizeStripsInvalidAndDedupesAtPublicBoundary(): void
    {
        self::assertSame(
            'A@example.com',
            WeeklySummary::normalize_recipients('A@example.com, a@example.com, not-an-email'),
        );
    }
}
