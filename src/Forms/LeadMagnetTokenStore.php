<?php

declare(strict_types=1);

namespace DpemailWP\Forms;

use DpemailWP\Database\TableResolver;

/**
 * Stores and resolves lead-magnet download tokens.
 *
 * A token's SHA-256 is stored in the INDEXED `meta_key` column of the
 * subscriber_meta table (keys `dpemail_dl_<hash>` for downloads,
 * `dpemail_lm_<hash>` for pending double-opt-in confirmations). Lookups are
 * therefore exact, indexed, and migration-free — never a `meta_value LIKE` scan.
 * The raw token only ever lives in the emailed URL.
 */
final class LeadMagnetTokenStore
{
    public const DOWNLOAD_PREFIX = 'dpemail_dl_';
    public const CONFIRM_PREFIX  = 'dpemail_lm_';

    public function __construct(private ?string $table = null) {}

    private function table(): string
    {
        return $this->table ?? TableResolver::get('subscriber_meta');
    }

    public static function generate_token(): string
    {
        return wp_generate_password(32, false);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function download_key(string $token): string
    {
        return self::DOWNLOAD_PREFIX . self::hash($token);
    }

    public static function confirm_key(string $token): string
    {
        return self::CONFIRM_PREFIX . self::hash($token);
    }

    /**
     * @param array<string,mixed> $record
     */
    public static function is_valid(array $record): bool
    {
        $expires = (int) ($record['expires'] ?? 0);
        return $expires === 0 || time() <= $expires;
    }

    /**
     * Upsert a token record. `$meta_key` is one of the *_key() values above.
     *
     * @param array<string,mixed> $record
     */
    public function store(int $subscriber_id, string $meta_key, array $record): bool
    {
        global $wpdb;
        $table = $this->table();
        $value = wp_json_encode($record);

        if ($value === false) {
            return false;
        }

        // Non-atomic upsert. Acceptable here: meta_key is a unique SHA-256, so a
        // collision requires the same token to be stored twice concurrently (a
        // double-clicked email link) — negligible for this low-traffic flow.
        $existing = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT meta_id FROM $table WHERE subscriber_id = %d AND meta_key = %s",
                $subscriber_id,
                $meta_key,
            ),
        );

        if ($existing) {
            return $wpdb->update(
                $table,
                ['meta_value' => $value, 'updated_at' => current_time('mysql')],
                ['subscriber_id' => $subscriber_id, 'meta_key' => $meta_key],
            ) !== false;
        }

        return $wpdb->insert(
            $table,
            ['subscriber_id' => $subscriber_id, 'meta_key' => $meta_key, 'meta_value' => $value],
        ) !== false;
    }

    /**
     * Resolve a token key to its subscriber + decoded record (indexed meta_key match).
     *
     * @return array{subscriber_id:int, record:array<string,mixed>}|null
     */
    public function find(string $meta_key): ?array
    {
        global $wpdb;
        $table = $this->table();

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT subscriber_id, meta_value FROM $table WHERE meta_key = %s LIMIT 1",
                $meta_key,
            ),
        );

        if (!$row) {
            return null;
        }

        $record = json_decode((string) $row->meta_value, true);
        if (!\is_array($record)) {
            return null;
        }

        return ['subscriber_id' => (int) $row->subscriber_id, 'record' => $record];
    }

    public function delete(string $meta_key): void
    {
        global $wpdb;
        $wpdb->delete($this->table(), ['meta_key' => $meta_key], ['%s']);
    }
}
