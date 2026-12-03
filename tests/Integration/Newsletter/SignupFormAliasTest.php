<?php

declare(strict_types=1);

/**
 * Legacy emailit identifiers must stay functional as aliases (requires WP test suite).
 */
class SignupFormAliasTest extends WP_UnitTestCase
{
    public function testBothBlockNamesRegistered(): void
    {
        $registry = WP_Block_Type_Registry::get_instance();
        $this->assertTrue($registry->is_registered('dpemail/signup-form'));
        $this->assertTrue($registry->is_registered('emailit/signup-form'));
    }

    public function testLegacyBlockHiddenFromInserter(): void
    {
        $legacy = WP_Block_Type_Registry::get_instance()->get_registered('emailit/signup-form');
        $this->assertFalse($legacy->supports['inserter'] ?? true);
    }

    public function testCanonicalBlockVisibleInInserter(): void
    {
        $canonical = WP_Block_Type_Registry::get_instance()->get_registered('dpemail/signup-form');
        $this->assertNotFalse($canonical->supports['inserter'] ?? true);
    }

    public function testLegacyBlockMarkupStillRenders(): void
    {
        $html = do_blocks('<!-- wp:emailit/signup-form /-->');
        $this->assertStringContainsString('signup-form', $html);
    }

    public function testCanonicalBlockMarkupRenders(): void
    {
        $html = do_blocks('<!-- wp:dpemail/signup-form /-->');
        $this->assertStringContainsString('signup-form', $html);
    }

    public function testBothShortcodesRegistered(): void
    {
        $this->assertTrue(shortcode_exists('emailit_signup_form'));
        $this->assertTrue(shortcode_exists('dpemail_signup_form'));
    }

    public function testBothAjaxActionsRegistered(): void
    {
        $this->assertNotFalse(has_action('wp_ajax_nopriv_dpemail_signup_form'));
        $this->assertNotFalse(has_action('wp_ajax_nopriv_emailit_signup_form'));
    }
}
