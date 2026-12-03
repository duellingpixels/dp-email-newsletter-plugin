<?php

use PHPUnit\Framework\TestCase;
use DpemailWP\Forms\ContactForm;

// Guarded WP stubs — is_email is defined unguarded in other test files, so guard here too.
if (!function_exists('is_email')) {
    function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : false; }
}
if (!function_exists('sanitize_email')) {
    function sanitize_email($email) { return trim((string) $email); }
}

/**
 * parse_recipient_emails() must validate the trimmed value BEFORE sanitizing
 * (so sanitize_email cannot reshape malformed input into a different valid
 * address), drop invalid entries, and dedupe.
 */
final class ContactRecipientParseTest extends TestCase
{
    /** @return array<int,string> */
    private function parse(string $raw): array
    {
        $form = (new \ReflectionClass(ContactForm::class))->newInstanceWithoutConstructor();
        $ref = new \ReflectionMethod($form, 'parse_recipient_emails');
        if (\PHP_VERSION_ID < 80400) {
            $ref->setAccessible(true);
        }
        return $ref->invoke($form, $raw);
    }

    public function testEmptyStringYieldsEmptyArray(): void
    {
        $this->assertSame([], $this->parse(''));
    }

    public function testSingleValidEmail(): void
    {
        $this->assertSame(['jane@example.com'], $this->parse('jane@example.com'));
    }

    public function testMultipleValidEmailsCommaSeparated(): void
    {
        $this->assertSame(
            ['jane@example.com', 'sales@example.com'],
            $this->parse('jane@example.com, sales@example.com')
        );
    }

    public function testSurroundingWhitespaceTrimmed(): void
    {
        $this->assertSame(['jane@example.com'], $this->parse('   jane@example.com   '));
    }

    public function testInvalidEntriesDropped(): void
    {
        $this->assertSame(['jane@example.com'], $this->parse('jane@example.com, not-an-email, '));
    }

    public function testAllInvalidYieldsEmptyArray(): void
    {
        $this->assertSame([], $this->parse('nope, also-nope'));
    }

    public function testDuplicatesDeduped(): void
    {
        $this->assertSame(
            ['jane@example.com'],
            $this->parse('jane@example.com, jane@example.com')
        );
    }
}
