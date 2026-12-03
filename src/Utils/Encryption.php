<?php

declare(strict_types=1);

namespace DpemailWP\Utils;

use SensitiveParameter;

class Encryption
{
    private const CIPHER = 'AES-256-CBC';

    public static function encrypt(#[SensitiveParameter] $data)
    {
        if (empty($data)) {
            return '';
        }

        $key = self::get_encryption_key();
        if (!$key) {
            return $data; // Return unencrypted if no key available
        }

        $iv = openssl_random_pseudo_bytes(openssl_cipher_iv_length(self::CIPHER));
        $encrypted = openssl_encrypt($data, self::CIPHER, $key, 0, $iv);

        if ($encrypted === false) {
            return $data; // Return original data if encryption fails
        }

        return base64_encode($encrypted . '::' . $iv);
    }

    public static function decrypt($data)
    {
        if (empty($data)) {
            return '';
        }

        $key = self::get_encryption_key();
        if (!$key) {
            return $data; // Return as-is if no key available
        }

        $decoded = base64_decode((string) $data, true);
        if ($decoded === false) {
            return $data; // Return original if not base64 encoded
        }

        $parts = explode('::', $decoded, 2);
        if (\count($parts) !== 2) {
            return $data; // Return original if not properly formatted
        }

        [$encrypted_data, $iv] = $parts;

        $decrypted = openssl_decrypt($encrypted_data, self::CIPHER, $key, 0, $iv);

        return $decrypted !== false ? $decrypted : $data;
    }

    private static function get_encryption_key()
    {
        // Try to get existing key from wp-config or database
        if (\defined('DPEMAIL_WP_ENCRYPTION_KEY')) {
            return DPEMAIL_WP_ENCRYPTION_KEY;
        }

        // Canonical key, then legacy. Self-migrate (copy) when only legacy exists;
        // the legacy row stays in place so rolling back to v2.8.x still decrypts.
        $key = get_option('dpemail_wp_encryption_key');
        if (!$key) {
            $key = get_option('emailit_wp_encryption_key');
            if ($key) {
                update_option('dpemail_wp_encryption_key', $key, false); // Don't autoload
            }
        }

        // Generate ONLY when neither generation exists (true fresh install)
        if (!$key) {
            $key = wp_generate_password(32, false);
            update_option('dpemail_wp_encryption_key', $key, false); // Don't autoload
        }

        return $key;
    }

    public static function is_encrypted($data): bool
    {
        if (empty($data)) {
            return false;
        }

        $decoded = base64_decode((string) $data, true);
        if ($decoded === false) {
            return false;
        }

        return str_contains($decoded, '::');
    }
}
