<?php

declare(strict_types=1);

/**
 * Integration tests for the 2.9.0 emailit->dpemail copy migration (requires WP test suite)
 *
 * setUp() calls Schema::create_tables() so that Migration::migrate() finds plugin
 * tables present and does not short-circuit into fresh_install() (which skips all
 * version-gated steps). This mirrors the pattern used in QueueUniquenessTest.
 */
class MigrationRenameTest extends WP_UnitTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        // Ensure plugin tables exist so migrate() does not route to fresh_install().
        (new \DpemailWP\Database\Schema())->create_tables();
    }

    public function testOptionCopiedWhenNewMissing(): void
    {
        delete_option('dpemail_cache_statistics');
        update_option('emailit_cache_statistics', ['hits' => 7], false);

        (new \DpemailWP\Database\Migration())->migrate('2.8.7', '2.9.0');

        $this->assertSame(['hits' => 7], get_option('dpemail_cache_statistics'));
        // Legacy left in place (rollback safety)
        $this->assertSame(['hits' => 7], get_option('emailit_cache_statistics'));
    }

    public function testOptionNotOverwrittenWhenNewExists(): void
    {
        update_option('dpemail_cache_statistics', ['hits' => 99], false);
        update_option('emailit_cache_statistics', ['hits' => 7], false);

        (new \DpemailWP\Database\Migration())->migrate('2.8.7', '2.9.0');

        $this->assertSame(['hits' => 99], get_option('dpemail_cache_statistics'));
    }

    public function testUserMetaCopiedOnAllowlistOnly(): void
    {
        $user_id = self::factory()->user->create();
        update_user_meta($user_id, 'emailit_subscriber', '1');
        update_user_meta($user_id, 'emailit_intelligence_rfm_score', '42');
        // NOT on the allowlist — must not be copied
        update_user_meta($user_id, 'emailit_some_other_plugin_key', 'x');

        (new \DpemailWP\Database\Migration())->migrate('2.8.7', '2.9.0');

        $this->assertSame('1', get_user_meta($user_id, 'dpemail_subscriber', true));
        $this->assertSame('42', get_user_meta($user_id, 'dpemail_intelligence_rfm_score', true));
        $this->assertSame('', get_user_meta($user_id, 'dpemail_some_other_plugin_key', true));
        // Legacy rows untouched
        $this->assertSame('1', get_user_meta($user_id, 'emailit_subscriber', true));
    }

    public function testUserMetaNotDuplicatedWhenNewExists(): void
    {
        $user_id = self::factory()->user->create();
        update_user_meta($user_id, 'emailit_subscriber', '1');
        update_user_meta($user_id, 'dpemail_subscriber', '0');

        (new \DpemailWP\Database\Migration())->migrate('2.8.7', '2.9.0');

        $this->assertSame('0', get_user_meta($user_id, 'dpemail_subscriber', true));
        $this->assertCount(1, get_user_meta($user_id, 'dpemail_subscriber', false));
    }

    public function testAbandonmentSentPatternCopied(): void
    {
        $user_id = self::factory()->user->create();
        $hash = md5('1718000000');
        update_user_meta($user_id, 'emailit_abandonment_sent_' . $hash, '1718000100');

        (new \DpemailWP\Database\Migration())->migrate('2.8.7', '2.9.0');

        $this->assertSame('1718000100', get_user_meta($user_id, 'dpemail_abandonment_sent_' . $hash, true));
        $this->assertSame('1718000100', get_user_meta($user_id, 'emailit_abandonment_sent_' . $hash, true));
    }

    public function testCopiedOptionAutoloadFlags(): void
    {
        global $wpdb;
        update_option('emailit_wc_track_opens', 'yes', false);
        update_option('emailit_webhook_queue', [['id' => 1]], false);
        delete_option('dpemail_wc_track_opens');
        delete_option('dpemail_webhook_queue');

        (new \DpemailWP\Database\Migration())->migrate('2.8.7', '2.9.0');

        $flag_autoload = $wpdb->get_var($wpdb->prepare(
            "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s",
            'dpemail_wc_track_opens'
        ));
        $blob_autoload = $wpdb->get_var($wpdb->prepare(
            "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s",
            'dpemail_webhook_queue'
        ));
        // WP >= 6.6 may store 'on'/'off' or 'auto-on'; accept the yes-family vs no-family
        $this->assertContains($flag_autoload, ['yes', 'on', 'auto-on'], 'small flag should autoload');
        $this->assertContains($blob_autoload, ['no', 'off', 'auto-off'], 'state blob must not autoload');
    }
}
