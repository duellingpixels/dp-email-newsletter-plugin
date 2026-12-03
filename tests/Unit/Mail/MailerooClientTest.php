<?php

declare(strict_types=1);

use DpemailWP\Api\MailerooClient;
use PHPUnit\Framework\TestCase;

if (!function_exists('get_option')) {
    function get_option($name, $default = null)
    {
        return null;
    }
}
if (!function_exists('is_email')) {
    function is_email($email)
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}
if (!class_exists('WP_Error')) {
    class WP_Error
    {
        private string $code;
        private string $message;
        public function __construct(string $code = '', string $message = '')
        {
            $this->code    = $code;
            $this->message = $message;
        }
        public function get_error_code(): string
        {
            return $this->code;
        }
        public function get_error_message(): string
        {
            return $this->message;
        }
    }
}

final class MailerooClientTest extends TestCase
{
    public function testSendEmailFailsWithoutApiKey(): void
    {
        $client = new MailerooClient();
        $result = $client->send_email([
            'to' => 'to@example.com',
            'from_email' => 'from@example.com',
            'subject' => 'Hello',
            'message' => 'Hi',
        ]);
        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('no_api_key', $result->get_error_code());
    }

    public function testSendEmailValidatesToAndFrom(): void
    {
        // Email-address validation in send_email() is only reached after the API-key
        // check passes. Without a real (or injectable) API key in a unit test context,
        // the method short-circuits with 'no_api_key' before reaching the address
        // checks. Verifying that specific validation path requires WP_TESTS_DIR.
        $this->markTestSkipped('requires WP test suite — see WP_TESTS_DIR');
    }

    private function extractReplyTo(string $header): string
    {
        $client = new MailerooClient();
        $method = new \ReflectionMethod($client, 'extract_reply_to_email');
        if (\PHP_VERSION_ID < 80400) {
            $method->setAccessible(true);
        }
        return $method->invoke($client, $header);
    }

    public function testExtractReplyToStripsDisplayName(): void
    {
        // Regression guard: forms send "Reply-To: John Doe <john@example.com>".
        // The address must come out clean so is_email() downstream accepts it —
        // this used to leave "John Doe john@example.com" and silently drop the header.
        $this->assertSame(
            'john@example.com',
            $this->extractReplyTo('Reply-To: John Doe <john@example.com>')
        );
    }

    public function testExtractReplyToHandlesBareAddress(): void
    {
        $this->assertSame(
            'john@example.com',
            $this->extractReplyTo('Reply-To: john@example.com')
        );
    }

    // --- API addresses: base and path are joined with exactly one slash ---

    public function test_build_url_adds_the_slash_between_base_and_path(): void
    {
        $this->assertSame('https://smtp.maileroo.com/api/v2/events', MailerooClient::build_url('events'));
        $this->assertSame('https://smtp.maileroo.com/api/v2/emails', MailerooClient::build_url('/emails'));
        $this->assertSame('https://smtp.maileroo.com/api/v2/domains/', MailerooClient::build_url('domains/'));
    }

    public function test_no_address_is_built_by_gluing_text_onto_the_base(): void
    {
        $source = (string) file_get_contents((new \ReflectionClass(MailerooClient::class))->getFileName());

        $this->assertStringNotContainsString('API_BASE_URL .', $source);
        $this->assertGreaterThanOrEqual(20, substr_count($source, 'self::build_url('));
    }

    public function testTrackingIsOnWhenTheSettingHasNeverBeenSaved(): void
    {
        $this->assertTrue(MailerooClient::resolve_tracking([], []));
        $this->assertTrue(MailerooClient::resolve_tracking([], false));
        $this->assertTrue(MailerooClient::resolve_tracking([], ['default_from_name' => 'Shop']));
    }

    public function testTrackingFollowsTheEmailTrackingSetting(): void
    {
        $this->assertTrue(MailerooClient::resolve_tracking([], ['enable_tracking' => 1]));
        $this->assertTrue(MailerooClient::resolve_tracking([], ['enable_tracking' => true]));
        $this->assertFalse(MailerooClient::resolve_tracking([], ['enable_tracking' => 0]));
        $this->assertFalse(MailerooClient::resolve_tracking([], ['enable_tracking' => false]));
        $this->assertFalse(MailerooClient::resolve_tracking([], ['enable_tracking' => '']));
    }

    public function testAnEmailCanTurnTrackingOffForItself(): void
    {
        $this->assertFalse(MailerooClient::resolve_tracking(['tracking' => false], ['enable_tracking' => 1]));
        $this->assertTrue(MailerooClient::resolve_tracking(['tracking' => true], ['enable_tracking' => 0]));
        $this->assertFalse(MailerooClient::resolve_tracking(['tracking' => null], ['enable_tracking' => 0]));
    }

    public function testThePayloadTrackingFlagIsNoLongerFixedOn(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Api/MailerooClient.php');
        $this->assertStringNotContainsString("\$payload['tracking'] = true;", $source);
        $this->assertStringContainsString(
            "\$payload['tracking'] = self::resolve_tracking(\$email_data, get_option('dpemail_wp_settings', []));",
            $source,
        );
    }
}
