<?php

use PHPUnit\Framework\TestCase;
use DpemailWP\Forms\ContactForm;

/**
 * Recipient selection: non-empty per-block recipients replace the default;
 * otherwise use admin_notification_email, then the admin_email fallback.
 * A present-but-blank admin_notification_email must NOT win (regression guard
 * for the ??-vs-!empty fix).
 */
final class ContactRecipientResolveTest extends TestCase
{
    /**
     * @param array<int,string> $recipients
     * @param array<string,mixed> $settings
     * @return string|array<int,string>
     */
    private function resolve(array $recipients, array $settings, string $fallback)
    {
        $form = (new \ReflectionClass(ContactForm::class))->newInstanceWithoutConstructor();
        $ref = new \ReflectionMethod($form, 'resolve_notification_recipient');
        if (\PHP_VERSION_ID < 80400) {
            $ref->setAccessible(true);
        }
        return $ref->invoke($form, $recipients, $settings, $fallback);
    }

    public function testPerBlockRecipientsReplaceDefault(): void
    {
        $this->assertSame(
            ['a@example.org', 'b@example.org'],
            $this->resolve(['a@example.org', 'b@example.org'], ['admin_notification_email' => 'admin@example.org'], 'wp@example.org')
        );
    }

    public function testFallsBackToSettingWhenNoRecipients(): void
    {
        $this->assertSame('admin@example.org', $this->resolve([], ['admin_notification_email' => 'admin@example.org'], 'wp@example.org'));
    }

    public function testFallsBackToAdminEmailWhenSettingMissing(): void
    {
        $this->assertSame('wp@example.org', $this->resolve([], [], 'wp@example.org'));
    }

    public function testBlankSettingDoesNotWin(): void
    {
        $this->assertSame('wp@example.org', $this->resolve([], ['admin_notification_email' => ''], 'wp@example.org'));
    }

    public function testPerBlockRecipientsWinEvenWithBlankSetting(): void
    {
        $this->assertSame(
            ['a@example.org'],
            $this->resolve(['a@example.org'], ['admin_notification_email' => ''], 'wp@example.org')
        );
    }
}
