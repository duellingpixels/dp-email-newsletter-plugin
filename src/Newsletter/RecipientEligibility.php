<?php

declare(strict_types=1);

namespace DpemailWP\Newsletter;

use DpemailWP\Database\TableResolver;

/**
 * The one rule for who may be sent a newsletter.
 *
 * An email address that the subscribers table holds may only be sent a
 * newsletter while its status is "active". Any other status (pending, lead,
 * unsubscribed, bounced, complained, or anything else) blocks the address,
 * whichever audience it came from. An address the subscribers table does not
 * hold at all (a WordPress user or WooCommerce customer who never signed up)
 * is not blocked by this rule.
 *
 * Addresses are compared without regard to upper or lower case.
 *
 * SendQueue::queue_newsletter() applies this to the final recipient list, after
 * every audience has been merged, so it holds for all of them. The single
 * test email does not go through the queue and is not affected.
 */
final class RecipientEligibility
{
    /** The only subscriber status that may receive a newsletter. */
    public const ELIGIBLE_STATUS = 'active';

    /** Statuses named in the rule. Any status other than "active" is blocked, these included. */
    public const BLOCKED_STATUSES = ['pending', 'lead', 'unsubscribed', 'bounced', 'complained'];

    /**
     * Lower-case and trim an address so two spellings of it compare equal.
     */
    public static function normalise(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * Whether a status allows newsletters.
     */
    public static function status_is_eligible(string $status): bool
    {
        return strtolower(trim($status)) === self::ELIGIBLE_STATUS;
    }

    /**
     * Whether one address may be sent a newsletter.
     *
     * @param array<string, string> $blocked Lower-cased address => status, for every
     *                                       subscriber whose status is not "active".
     */
    public static function is_eligible(string $email, array $blocked): bool
    {
        $key = self::normalise($email);
        if ($key === '') {
            return false;
        }

        return !isset($blocked[$key]);
    }

    /**
     * Remove every recipient who may not be sent a newsletter, and any second
     * copy of the same address that differs only by upper or lower case.
     *
     * @param array<int|string, mixed> $recipients Rows with an 'email' key.
     * @param array<string, string>    $blocked    See is_eligible().
     * @return array<int, array<string, mixed>>
     */
    public static function filter(array $recipients, array $blocked): array
    {
        $kept = [];

        foreach ($recipients as $recipient) {
            if (!\is_array($recipient) || !isset($recipient['email']) || !\is_string($recipient['email'])) {
                continue;
            }

            $key = self::normalise($recipient['email']);
            if (isset($kept[$key]) || !self::is_eligible($recipient['email'], $blocked)) {
                continue;
            }

            $kept[$key] = $recipient;
        }

        return array_values($kept);
    }

    /**
     * Read every subscriber whose status is not "active".
     *
     * @return array<string, string> Lower-cased address => status.
     */
    public static function blocked_addresses(): array
    {
        global $wpdb;

        $subscribers_table = TableResolver::get('subscribers');
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT email, status FROM $subscribers_table WHERE status <> %s",
                self::ELIGIBLE_STATUS,
            ),
        );

        $blocked = [];
        foreach ((array) $rows as $row) {
            $key = self::normalise((string) ($row->email ?? ''));
            if ($key !== '') {
                $blocked[$key] = (string) ($row->status ?? '');
            }
        }

        return $blocked;
    }
}
