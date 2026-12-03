<?php

declare(strict_types=1);

namespace DpemailWP\Forms;

/**
 * Signs form configuration that is printed into a page and sent back with a submission.
 *
 * The public forms are rendered from settings the site owner saved (block attributes or
 * shortcode attributes). The page carries a copy of the settings the handler needs, with
 * an HMAC made from a WordPress salt. The handler accepts the copy only if the signature
 * matches, so a visitor cannot change it. A request without a valid signature is refused.
 */
final class SignedConfig
{
    /**
     * Signature for a payload. $context keeps a signature made for one form from being
     * accepted by another.
     */
    public static function sign(string $context, string $payload): string
    {
        return hash_hmac('sha256', $context . '|' . $payload, wp_salt('auth'));
    }

    public static function verify(string $context, string $payload, string $signature): bool
    {
        if ($payload === '' || $signature === '') {
            return false;
        }

        return hash_equals(self::sign($context, $payload), $signature);
    }

    /**
     * Pack an array as "<base64 json>.<signature>".
     *
     * @param array<string,mixed> $config
     */
    public static function pack(string $context, array $config): string
    {
        $payload = base64_encode((string) wp_json_encode($config));

        return $payload . '.' . self::sign($context, $payload);
    }

    /**
     * Unpack a token made by pack(). Returns null when the token is missing,
     * malformed or its signature does not match.
     *
     * @return array<string,mixed>|null
     */
    public static function unpack(string $context, string $token): ?array
    {
        $parts = explode('.', $token);
        if (\count($parts) !== 2 || !self::verify($context, $parts[0], $parts[1])) {
            return null;
        }

        $json = base64_decode($parts[0], true);
        if ($json === false) {
            return null;
        }

        $config = json_decode($json, true);

        return \is_array($config) ? $config : null;
    }
}
