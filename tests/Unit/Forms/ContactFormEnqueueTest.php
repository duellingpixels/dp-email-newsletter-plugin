<?php

use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Forms\ContactForm;
use DpemailWP\Api\TurnstileVerifier;

/**
 * Regression guard for the widget-area enqueue bug.
 *
 * The contact form's front-end submit script + nonce must be enqueued whenever
 * the form RENDERS, not only when the block/shortcode sits in
 * $post->post_content. The fix moves enqueueing into render time via
 * enqueue_frontend_assets(), so a form placed in a widget area (e.g. the hire
 * product "Hire Enquiry" form) gets a working AJAX submit path.
 */
final class ContactFormEnqueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        if (!\defined('DPEMAIL_WP_VERSION')) {
            \define('DPEMAIL_WP_VERSION', '0.0.0-test');
        }
        Functions\when('__')->returnArg(1);
        Functions\when('get_option')->justReturn(false);
        Functions\when('plugin_dir_url')->justReturn('https://example.test/wp-content/plugins/dp-email-newsletter/');
        Functions\when('admin_url')->justReturn('https://example.test/wp-admin/admin-ajax.php');
        Functions\when('wp_create_nonce')->justReturn('NONCE123');
        Functions\when('wp_enqueue_style')->justReturn(null);
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function makeForm(): ContactForm
    {
        $form = (new \ReflectionClass(ContactForm::class))->newInstanceWithoutConstructor();
        // Bare turnstile -> is_configured() is false (get_option stubbed empty),
        // so the turnstile enqueue branch is skipped.
        $turnstile = (new \ReflectionClass(TurnstileVerifier::class))->newInstanceWithoutConstructor();
        $prop = new \ReflectionProperty(ContactForm::class, 'turnstile');
        if (\PHP_VERSION_ID < 80400) {
            $prop->setAccessible(true);
        }
        $prop->setValue($form, $turnstile);
        return $form;
    }

    private function invokeEnqueue(ContactForm $form): void
    {
        $method = new \ReflectionMethod(ContactForm::class, 'enqueue_frontend_assets');
        if (\PHP_VERSION_ID < 80400) {
            $method->setAccessible(true);
        }
        $method->invoke($form);
    }

    public function testEnqueuesFrontEndSubmitScript(): void
    {
        $form = $this->makeForm();

        $enqueued = [];
        Functions\when('wp_enqueue_script')->alias(function ($handle) use (&$enqueued) {
            $enqueued[] = $handle;
        });
        Functions\when('wp_localize_script')->justReturn(true);

        $this->invokeEnqueue($form);

        $this->assertContains('dpemail-contact-form', $enqueued);
    }

    public function testLocalizesNonceAndAjaxUrl(): void
    {
        $form = $this->makeForm();

        Functions\when('wp_enqueue_script')->justReturn(null);

        $captured = null;
        Functions\when('wp_localize_script')->alias(function ($handle, $object, $data) use (&$captured) {
            $captured = compact('handle', 'object', 'data');
            return true;
        });

        $this->invokeEnqueue($form);

        $this->assertNotNull($captured, 'wp_localize_script should be called at render time');
        $this->assertSame('dpemail-contact-form', $captured['handle']);
        $this->assertSame('dpemailContactForm', $captured['object']);
        $this->assertSame('NONCE123', $captured['data']['nonce']);
        $this->assertSame('https://example.test/wp-admin/admin-ajax.php', $captured['data']['ajax_url']);
        $this->assertArrayHasKey('phone_patterns', $captured['data']);
    }

    /**
     * The script reads these keys from dpemailContactForm.strings. Before 28 Oct 2026 the PHP sent
     * "required_field" while the script asked for "field_required", so the English fallback always showed.
     * The required and checkbox messages name the field (%s); the summary gives the count (%d).
     */
    public function testLocalizesEveryStringTheScriptReads(): void
    {
        $form = $this->makeForm();
        $data = null;
        Functions\when('wp_enqueue_script')->justReturn(null);
        Functions\when('wp_localize_script')->alias(function ($handle, $name, $value) use (&$data) {
            if ($name === 'dpemailContactForm') {
                $data = $value;
            }
            return true;
        });

        $this->invokeEnqueue($form);

        $strings = $data['strings'];
        foreach (['error_message', 'success_message', 'field_required', 'field_required_plain', 'invalid_email',
                  'invalid_phone', 'checkbox_required', 'summary_one', 'summary_many', 'error_prefix', 'submitted'] as $key) {
            $this->assertArrayHasKey($key, $strings, $key);
            $this->assertNotSame('', $strings[$key], $key);
        }
        $this->assertStringContainsString('%s', $strings['field_required']);
        $this->assertStringContainsString('%s', $strings['checkbox_required']);
        $this->assertStringContainsString('%d', $strings['summary_many']);

        $js = (string) file_get_contents(dirname(__DIR__, 3) . '/assets/js/contact-form.js');
        preg_match_all("/this\\.str\\('([a-z_]+)'/", $js, $m);
        foreach (array_unique($m[1]) as $key) {
            $this->assertArrayHasKey($key, $strings, "the script reads $key");
        }
    }

    /**
     * The country list next to the phone box has an accessible name in both render paths, and the
     * messages box is a polite live region, so a sent or failed form is read out.
     */
    public function testCountryListIsLabelledAndMessagesAreLive(): void
    {
        $php = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Forms/ContactForm.php');
        $this->assertSame(2, substr_count($php, 'id="dpemail-phone-country"'));
        $this->assertSame(2, preg_match_all('/id="dpemail-phone-country"[^\n]*aria-label=/', $php));
        $this->assertStringContainsString('<div class="dpemail-form-messages" role="status" aria-live="polite" aria-atomic="true"></div>', $php);
        // The phone box points at its format hint in both render paths.
        $this->assertSame(2, substr_count($php, 'id="dpemail-phone-hint"'));
        $this->assertSame(2, substr_count($php, 'aria-describedby="dpemail-phone-hint"'));
    }
}
