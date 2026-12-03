<?php

use PHPUnit\Framework\TestCase;
use DpemailWP\Utils\Encryption;

// Global registry that tests can populate to control get_option return values.
// Keys are option names; if absent the stub returns null (no option exists).
$GLOBALS['_test_options'] = [];

if (!function_exists('get_option')) {
    function get_option($name) {
        return $GLOBALS['_test_options'][$name] ?? null;
    }
}
if (!function_exists('update_option')) {
    function update_option($name, $value, $autoload = true) {
        $GLOBALS['_test_options'][$name] = $value;
        return true;
    }
}
if (!function_exists('wp_generate_password')) {
    function wp_generate_password($length = 32) { return str_repeat('a', $length); }
}

final class EncryptionTest extends TestCase
{
    protected function setUp(): void
    {
        // Reset option store before each test so state does not leak.
        $GLOBALS['_test_options'] = [];
    }

    public function testEncryptDecryptRoundTrip(): void
    {
        $original = 'hello-world';
        $encrypted = Encryption::encrypt($original);
        $this->assertNotSame($original, $encrypted);
        $decrypted = Encryption::decrypt($encrypted);
        $this->assertSame($original, $decrypted);
    }

    public function testEncryptEmptyReturnsEmpty(): void
    {
        $this->assertSame('', Encryption::encrypt(''));
    }

    public function testIsEncryptedDetectsFormat(): void
    {
        $notEncrypted = 'plain-text';
        $this->assertFalse(Encryption::is_encrypted($notEncrypted));

        $maybe = base64_encode('abc::def');
        $this->assertTrue(Encryption::is_encrypted($maybe));
    }

    /**
     * Case (b): neither canonical nor legacy key exists → key is generated
     * and stored under the canonical (dpemail_) name.
     *
     * NOTE: the process-isolation annotations on these migration tests are
     * load-bearing, not decorative — several Unit test files declare competing
     * function_exists-guarded get_option/update_option stubs, and only the
     * first-loaded wins in a shared process. Removing the annotations binds
     * these tests to a foreign stub that ignores $GLOBALS['_test_options'].
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFreshInstallGeneratesCanonicalKey(): void
    {
        // No options pre-set; generate branch must run.
        $encrypted = Encryption::encrypt('data');
        // A key was generated and stored under the canonical name.
        $this->assertArrayHasKey('dpemail_wp_encryption_key', $GLOBALS['_test_options']);
        $this->assertNotEmpty($GLOBALS['_test_options']['dpemail_wp_encryption_key']);
        // Legacy key must NOT have been written.
        $this->assertArrayNotHasKey('emailit_wp_encryption_key', $GLOBALS['_test_options']);
        // And encryption must have worked.
        $this->assertTrue(Encryption::is_encrypted($encrypted));
    }

    /**
     * Case (a): canonical absent, legacy present → legacy value returned
     * AND copied to canonical; legacy row preserved.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testLegacyKeyMigratedToCanonical(): void
    {
        $legacy_key = 'my-legacy-key-value-abc123';
        $GLOBALS['_test_options']['emailit_wp_encryption_key'] = $legacy_key;

        $encrypted = Encryption::encrypt('secret');
        // Canonical key must now exist and equal the legacy value.
        $this->assertSame($legacy_key, $GLOBALS['_test_options']['dpemail_wp_encryption_key'] ?? null);
        // Legacy row must still be present (rollback safety).
        $this->assertSame($legacy_key, $GLOBALS['_test_options']['emailit_wp_encryption_key']);
        // Decrypt must work with the same key.
        $this->assertSame('secret', Encryption::decrypt($encrypted));
    }

    /**
     * Case (c): canonical key present → returned without touching legacy.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testCanonicalKeyUsedDirectly(): void
    {
        $canonical_key = 'my-canonical-key-xyz789';
        $GLOBALS['_test_options']['dpemail_wp_encryption_key'] = $canonical_key;
        // Legacy is absent.

        $encrypted = Encryption::encrypt('value');
        // Canonical must not have changed.
        $this->assertSame($canonical_key, $GLOBALS['_test_options']['dpemail_wp_encryption_key']);
        // No legacy key should have been written.
        $this->assertArrayNotHasKey('emailit_wp_encryption_key', $GLOBALS['_test_options']);
        // Round-trip must succeed.
        $this->assertSame('value', Encryption::decrypt($encrypted));
    }
}
