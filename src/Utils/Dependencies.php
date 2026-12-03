<?php

declare(strict_types=1);

namespace DpemailWP\Utils;

/**
 * Checks for the bundled libraries in vendor/ and tells an administrator when
 * one is missing, so a broken download shows a notice instead of a fatal error.
 */
final class Dependencies
{
    /**
     * Action Scheduler functions the plugin calls when it schedules work.
     */
    private const SCHEDULER_FUNCTIONS = [
        'as_next_scheduled_action',
        'as_schedule_single_action',
        'as_schedule_recurring_action',
        'as_unschedule_all_actions',
    ];

    /**
     * True when Action Scheduler is loaded and its scheduling functions can be called.
     */
    public static function scheduler_available(): bool
    {
        foreach (self::SCHEDULER_FUNCTIONS as $function) {
            if (!\function_exists($function)) {
                return false;
            }
        }

        return true;
    }

    /**
     * True when the CSS inliner (Emogrifier) can be loaded.
     */
    public static function inliner_available(): bool
    {
        return class_exists(\Pelago\Emogrifier\CssInliner::class);
    }

    /**
     * Names of the bundled libraries that could not be found.
     *
     * @return string[]
     */
    public static function missing(): array
    {
        $missing = [];
        if (!self::scheduler_available()) {
            $missing[] = 'Action Scheduler';
        }
        if (!self::inliner_available()) {
            $missing[] = 'Emogrifier';
        }

        return $missing;
    }

    /**
     * Admin notice shown while a bundled library is missing.
     * Hooked to admin_notices, which runs after every plugin has loaded.
     */
    public static function render_missing_notice(): void
    {
        if (!current_user_can('activate_plugins')) {
            return;
        }

        $missing = self::missing();
        if ($missing === []) {
            return;
        }

        printf(
            '<div class="notice notice-error"><p><strong>%s</strong> %s</p></div>',
            esc_html__('Email Newsletters by Duelling Pixels:', 'dp-email-newsletter'),
            esc_html(\sprintf(
                /* translators: %s: comma-separated list of library names */
                __('these bundled libraries are missing from the plugin\'s vendor folder: %s. Scheduled sending and email styling will not work properly until the plugin is reinstalled from a complete download.', 'dp-email-newsletter'),
                implode(', ', $missing),
            )),
        );
    }
}
