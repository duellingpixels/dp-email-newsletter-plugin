<?php

declare(strict_types=1);

namespace DpemailWP\Forms;

/**
 * Simple per-IP rate limit for the public form handlers.
 *
 * Each form (contact, signup, lead magnet) keeps its own counter per visitor IP
 * in a transient. The counter covers every submission attempt that passes the
 * nonce check, whether or not the attempt goes on to succeed.
 *
 * Adjust with the `dpemail_form_rate_limit` filter:
 *
 *     add_filter('dpemail_form_rate_limit', function (array $config, string $form, string $ip) {
 *         $config['limit']  = 5;    // attempts allowed per window; 0 turns the limit off
 *         $config['window'] = 300;  // window length in seconds
 *         return $config;
 *     }, 10, 3);
 *
 * The IP is REMOTE_ADDR. Forwarded-for headers are not read because a visitor
 * can set them. A site behind a proxy that does not pass the visitor address
 * through as REMOTE_ADDR sees every visitor as one IP, and should supply the
 * right address with the `dpemail_form_client_ip` filter or raise the limit.
 */
final class RateLimiter
{
    public const DEFAULT_LIMIT = 10;
    public const DEFAULT_WINDOW = 600;

    /**
     * Count one attempt for this form and visitor.
     *
     * @param string $form Form identifier: 'contact', 'signup' or 'lead_magnet'.
     * @return bool True if the attempt is allowed, false if the visitor is over the limit.
     */
    public static function allow(string $form): bool
    {
        $ip = self::client_ip($form);

        $config = apply_filters(
            'dpemail_form_rate_limit',
            ['limit' => self::DEFAULT_LIMIT, 'window' => self::DEFAULT_WINDOW],
            $form,
            $ip,
        );
        $limit  = \is_array($config) && isset($config['limit']) ? (int) $config['limit'] : self::DEFAULT_LIMIT;
        $window = \is_array($config) && isset($config['window']) ? (int) $config['window'] : self::DEFAULT_WINDOW;

        if ($limit <= 0 || $window <= 0 || $ip === '') {
            return true;
        }

        $key   = 'dpemail_rl_' . md5($form . '|' . $ip);
        $now   = time();
        $state = get_transient($key);

        if (!\is_array($state) || !isset($state['count'], $state['start']) || ($now - (int) $state['start']) >= $window) {
            $state = ['count' => 0, 'start' => $now];
        }

        if ((int) $state['count'] >= $limit) {
            return false;
        }

        $state['count'] = (int) $state['count'] + 1;
        set_transient($key, $state, max(1, $window - ($now - (int) $state['start'])));

        return true;
    }

    /**
     * The visitor's IP address as the public forms see it.
     *
     * This is REMOTE_ADDR. Headers such as X-Forwarded-For and Client-IP are not read,
     * because any visitor can send them. A site behind a proxy it trusts can supply the
     * real address with the `dpemail_form_client_ip` filter. A filtered value that is
     * not a valid IP address is ignored.
     *
     * @param string $form Form identifier: 'contact', 'signup' or 'lead_magnet'.
     */
    public static function client_ip(string $form): string
    {
        $remote   = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR'])) : '';
        $filtered = apply_filters('dpemail_form_client_ip', $remote, $form);

        if (\is_string($filtered) && filter_var($filtered, FILTER_VALIDATE_IP) !== false) {
            return $filtered;
        }

        return $remote;
    }

    /**
     * Message shown to a visitor who is over the limit. Same wording on all three forms.
     */
    public static function message(): string
    {
        return __('Too many attempts. Please wait a few minutes and try again.', 'dp-email-newsletter');
    }
}
