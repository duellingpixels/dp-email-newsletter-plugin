<?php

declare(strict_types=1);

namespace DpemailWP\Utils;

/**
 * Canonical user-meta key names (dpemail_*) with legacy (emailit_*) fallback.
 *
 * The 2.9.0 migration copies legacy rows to the new keys; reads still fall
 * back to the legacy key so pre-migration rows and rollbacks keep working.
 */
final class MetaKeys
{
    private const PREFIX = 'dpemail_';
    private const LEGACY_PREFIX = 'emailit_';

    public static function subscriber(): string
    {
        return self::PREFIX . 'subscriber';
    }

    public static function unsubscribed(): string
    {
        return self::PREFIX . 'unsubscribed';
    }

    public static function cart_abandoned(): string
    {
        return self::PREFIX . 'cart_abandoned';
    }

    public static function predicted_clv(): string
    {
        return self::PREFIX . 'predicted_clv';
    }

    public static function churn_probability(): string
    {
        return self::PREFIX . 'churn_probability';
    }

    public static function intelligence(string $key): string
    {
        return self::PREFIX . 'intelligence_' . $key;
    }

    public static function abandonment_sent(string $hash): string
    {
        return self::PREFIX . 'abandonment_sent_' . $hash;
    }

    /**
     * Map a dpemail_* key to its emailit_* legacy twin.
     *
     * @param string $key Must begin with 'dpemail_' — any other input produces
     *                    a silently malformed key.
     */
    public static function legacy(string $key): string
    {
        return self::LEGACY_PREFIX . substr($key, \strlen(self::PREFIX));
    }

    /**
     * Read user meta under the canonical key, falling back to the legacy key.
     *
     * get_user_meta() returns '' (single) or [] (non-single) when the meta key
     * is absent. false means the $user_id is invalid — that is propagated
     * without a legacy lookup so callers can detect the invalid-user condition.
     * A legitimately stored canonical value (including 0, '0', false-y strings)
     * is never overridden by a legacy lookup.
     *
     * @return mixed
     */
    public static function get_user_meta(int $user_id, string $key, bool $single = true)
    {
        $value = get_user_meta($user_id, $key, $single);
        // get_user_meta() returns '' (single) or [] (non-single) when the key is
        // absent. false means the user_id is invalid — propagate it rather than
        // masking with a legacy lookup.
        if ($value === '' || $value === []) {
            $value = get_user_meta($user_id, self::legacy($key), $single);
        }
        return $value;
    }

    /** Delete BOTH generations of a key — state removal must not resurrect via fallback. */
    public static function delete_user_meta(int $user_id, string $key): void
    {
        delete_user_meta($user_id, $key);
        delete_user_meta($user_id, self::legacy($key));
    }
}
