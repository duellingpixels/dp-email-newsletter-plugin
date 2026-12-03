<?php

declare(strict_types=1);

use DpemailWP\Utils\MetaKeys;
use PHPUnit\Framework\TestCase;

// ---------------------------------------------------------------------------
// WP function stubs — loaded once per process via if (!function_exists) guards
// so they co-exist safely with any other Unit test that stubs the same names.
// The in-memory store is exposed through helpers reset/seed/store so each test
// can set up state without reaching into global scope.
// ---------------------------------------------------------------------------

if (!function_exists('get_user_meta')) {
    /** @var array<int, array<string, array<mixed>>> $_metaKeysTestStore */
    $GLOBALS['_metaKeysTestStore'] = [];

    function get_user_meta(int $user_id, string $key, bool $single = true)
    {
        if ($user_id <= 0) {
            return false;
        }
        $rows = $GLOBALS['_metaKeysTestStore'][$user_id][$key] ?? [];
        if ($single) {
            return $rows === [] ? '' : $rows[0];
        }
        return $rows;
    }

    function update_user_meta(int $user_id, string $key, $value): bool
    {
        $GLOBALS['_metaKeysTestStore'][$user_id][$key] = [$value];
        return true;
    }

    function delete_user_meta(int $user_id, string $key): bool
    {
        unset($GLOBALS['_metaKeysTestStore'][$user_id][$key]);
        return true;
    }
}

// ---------------------------------------------------------------------------

final class MetaKeysTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['_metaKeysTestStore'] = [];
    }

    // -----------------------------------------------------------------------
    // Static key helpers
    // -----------------------------------------------------------------------

    public function testStaticKeysUseDpemailPrefix(): void
    {
        $this->assertSame('dpemail_subscriber', MetaKeys::subscriber());
        $this->assertSame('dpemail_unsubscribed', MetaKeys::unsubscribed());
        $this->assertSame('dpemail_cart_abandoned', MetaKeys::cart_abandoned());
        $this->assertSame('dpemail_predicted_clv', MetaKeys::predicted_clv());
        $this->assertSame('dpemail_churn_probability', MetaKeys::churn_probability());
    }

    public function testDynamicKeys(): void
    {
        $this->assertSame('dpemail_intelligence_rfm_score', MetaKeys::intelligence('rfm_score'));
        $this->assertSame('dpemail_abandonment_sent_abc123', MetaKeys::abandonment_sent('abc123'));
    }

    public function testLegacyMapsDpemailKeyToEmailitKey(): void
    {
        $this->assertSame('emailit_subscriber', MetaKeys::legacy('dpemail_subscriber'));
        $this->assertSame('emailit_intelligence_rfm_score', MetaKeys::legacy('dpemail_intelligence_rfm_score'));
    }

    // -----------------------------------------------------------------------
    // get_user_meta — fallback semantics
    // -----------------------------------------------------------------------

    public function testGetUserMetaReturnsCanonicalValueWhenPresent(): void
    {
        // Canonical key present — legacy must NOT be consulted (legacy has a
        // different value to prove it was not returned).
        update_user_meta(1, 'dpemail_subscriber', 'yes');
        update_user_meta(1, 'emailit_subscriber', 'legacy-yes');

        $result = MetaKeys::get_user_meta(1, 'dpemail_subscriber');

        $this->assertSame('yes', $result);
    }

    public function testGetUserMetaFallsBackToLegacyWhenCanonicalMissingSingle(): void
    {
        // Canonical absent (returns ''), legacy present.
        update_user_meta(1, 'emailit_subscriber', 'legacy-value');

        $result = MetaKeys::get_user_meta(1, 'dpemail_subscriber');

        $this->assertSame('legacy-value', $result);
    }

    public function testGetUserMetaReturnsBothMissingAsSingle(): void
    {
        // Neither canonical nor legacy present.
        $result = MetaKeys::get_user_meta(1, 'dpemail_subscriber');

        $this->assertSame('', $result);
    }

    public function testGetUserMetaFallsBackToLegacyWhenCanonicalMissingNonSingle(): void
    {
        // $single=false: canonical absent returns [], legacy present.
        update_user_meta(1, 'emailit_subscriber', 'legacy-array-value');

        $result = MetaKeys::get_user_meta(1, 'dpemail_subscriber', false);

        $this->assertSame(['legacy-array-value'], $result);
    }

    public function testGetUserMetaPropagatesFalseForInvalidUserId(): void
    {
        // Invalid user id — get_user_meta() returns false; must NOT be
        // replaced by a legacy lookup.
        $result = MetaKeys::get_user_meta(0, 'dpemail_subscriber');

        $this->assertFalse($result);
    }

    // -----------------------------------------------------------------------
    // delete_user_meta — removes both generations
    // -----------------------------------------------------------------------

    public function testDeleteUserMetaRemovesBothGenerations(): void
    {
        update_user_meta(1, 'dpemail_subscriber', 'yes');
        update_user_meta(1, 'emailit_subscriber', 'legacy-yes');

        MetaKeys::delete_user_meta(1, 'dpemail_subscriber');

        // After deletion, reads of both keys must return absent-sentinels.
        $this->assertSame('', get_user_meta(1, 'dpemail_subscriber', true));
        $this->assertSame('', get_user_meta(1, 'emailit_subscriber', true));
    }
}
