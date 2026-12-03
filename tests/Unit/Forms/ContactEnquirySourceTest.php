<?php

use PHPUnit\Framework\TestCase;
use DpemailWP\Forms\ContactForm;

if (!function_exists('esc_url_raw')) {
    function esc_url_raw($url) { return filter_var((string) $url, FILTER_SANITIZE_URL); }
}
if (!function_exists('esc_url')) {
    function esc_url($url) { return htmlspecialchars((string) $url, ENT_QUOTES); }
}
if (!function_exists('esc_html')) {
    function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
}

/**
 * Where an enquiry came from.
 *
 * A button can tag its link (/contact/?enquiry=sydney-banner). The form posts the page address with that
 * tag, and the page the visitor was on before. These tests cover reading the tag, choosing the "came
 * from" page, and the rows shown in the notification email.
 */
final class ContactEnquirySourceTest extends TestCase
{
    private function call(string $method, ...$args)
    {
        $form = (new \ReflectionClass(ContactForm::class))->newInstanceWithoutConstructor();
        $ref = new \ReflectionMethod($form, $method);
        if (\PHP_VERSION_ID < 80400) {
            $ref->setAccessible(true);
        }
        return $ref->invoke($form, ...$args);
    }

    public function testReadsTheEnquiryTagFromThePageAddress(): void
    {
        $this->assertSame('sydney-banner', $this->call('resolve_enquiry_source', 'https://example.com/contact/?enquiry=sydney-banner'));
    }

    public function testNoTagGivesAnEmptyString(): void
    {
        $this->assertSame('', $this->call('resolve_enquiry_source', 'https://example.com/contact/'));
        $this->assertSame('', $this->call('resolve_enquiry_source', ''));
        $this->assertSame('', $this->call('resolve_enquiry_source', 'not a url'));
    }

    public function testTagIsLowercasedAndStrippedToLettersDigitsAndHyphens(): void
    {
        $this->assertSame('brisbane-hero', $this->call('resolve_enquiry_source', 'https://example.com/contact/?enquiry=Brisbane-Hero'));
        $this->assertSame('scriptalert1script', $this->call('resolve_enquiry_source', 'https://example.com/contact/?enquiry=%3Cscript%3Ealert(1)%3C/script%3E'));
    }

    public function testTagIsCutAtSixtyCharacters(): void
    {
        $long = str_repeat('a', 90);
        $this->assertSame(60, strlen($this->call('resolve_enquiry_source', 'https://example.com/contact/?enquiry=' . $long)));
    }

    public function testOtherQueryParametersAreIgnored(): void
    {
        $this->assertSame('sydney-hero', $this->call('resolve_enquiry_source', 'https://example.com/contact/?utm_source=x&enquiry=sydney-hero&email=a%40example.net'));
        $this->assertSame('', $this->call('resolve_enquiry_source', 'https://example.com/contact/?email=a%40example.net'));
    }

    public function testCameFromPageUsesThePostedPageWhenItIsAWebAddress(): void
    {
        $this->assertSame(
            'https://example.com/locations/sydney/',
            $this->call('resolve_referrer', 'https://example.com/locations/sydney/', 'https://example.com/contact/')
        );
    }

    public function testCameFromPageFallsBackToTheRequestHeader(): void
    {
        $this->assertSame('https://example.com/contact/', $this->call('resolve_referrer', '', 'https://example.com/contact/'));
        $this->assertSame('https://example.com/contact/', $this->call('resolve_referrer', 'javascript:alert(1)', 'https://example.com/contact/'));
    }

    public function testCameFromPageDropsQueryStringsSoNoPersonalDataIsKept(): void
    {
        $this->assertSame(
            'https://example.com/search/',
            $this->call('resolve_referrer', 'https://example.com/search/?q=my+name+and+email#top', '')
        );
    }

    public function testEmailRowsShowTheTagAndThePageBefore(): void
    {
        $html = $this->call('build_source_email_rows', [
            'enquiry_source' => 'sydney-banner',
            'referrer'       => 'https://example.com/locations/sydney/',
            'source_url'     => 'https://example.com/contact/?enquiry=sydney-banner',
        ]);
        $this->assertStringContainsString('Enquiry source:', $html);
        $this->assertStringContainsString('sydney-banner', $html);
        $this->assertStringContainsString('Came from page:', $html);
        $this->assertStringContainsString('https://example.com/locations/sydney/', $html);
    }

    public function testEmailRowsAreEmptyWhenNothingIsKnown(): void
    {
        $this->assertSame('', $this->call('build_source_email_rows', []));
    }

    public function testEmailRowsLeaveOutThePageBeforeWhenItIsTheFormPageItself(): void
    {
        $html = $this->call('build_source_email_rows', [
            'enquiry_source' => '',
            'referrer'       => 'https://example.com/contact/',
            'source_url'     => 'https://example.com/contact/',
        ]);
        $this->assertSame('', $html);
    }

    public function testEmailRowsEscapeWhatTheyShow(): void
    {
        if (esc_html('<') === '<') {
            // Another test file loaded first and defined esc_html() as a pass-through stub.
            // Run this file on its own to exercise the escaping.
            $this->markTestSkipped('esc_html is stubbed as a pass-through in this run');
        }
        $html = $this->call('build_source_email_rows', [
            'enquiry_source' => 'ok',
            'referrer'       => 'https://example.com/a"><script>',
            'source_url'     => 'https://example.com/contact/',
        ]);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function testNotificationTemplateHasAPlaceForTheRows(): void
    {
        $template = file_get_contents(dirname(__DIR__, 3) . '/templates/emails/contact-notification.html');
        $this->assertStringContainsString('{{source_rows}}', $template);
    }

    public function testFormScriptSendsTheTaggedAddressAndThePageBefore(): void
    {
        $js = file_get_contents(dirname(__DIR__, 3) . '/assets/js/contact-form.js');
        $this->assertStringContainsString('captureSource', $js);
        $this->assertStringContainsString('page_referrer', $js);
        $this->assertStringContainsString("get('enquiry')", $js);
        $this->assertStringContainsString('enquiry_source', $js);   // sent to Analytics with generate_lead
    }
}
