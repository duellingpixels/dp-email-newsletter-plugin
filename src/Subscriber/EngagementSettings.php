<?php

declare(strict_types=1);

namespace DpemailWP\Subscriber;

class EngagementSettings
{
    const OPTION_KEY = 'dpemail_engagement_settings';

    public static function defaults(): array
    {
        return [
            'weights' => [
                'human_open'     =>  2,
                'human_click'    =>  5,
                'bounce'         => -5,
                'spam_complaint' => -20,
                'unsubscribe'    => -10,
            ],
            'thresholds' => [
                'high'   => 15,
                'medium' =>  7,
                'low'    =>  2,
            ],
            'bounds' => [
                'floor' => -20,
                'cap'   => 100,
            ],
        ];
    }

    public static function get(): array
    {
        return array_replace_recursive(
            self::defaults(),
            get_option(self::OPTION_KEY, [])
        );
    }

    public static function weight(string $event): int
    {
        return (int) (self::get()['weights'][$event] ?? 0);
    }

    public static function threshold(string $tier): int
    {
        return (int) (self::get()['thresholds'][$tier] ?? 0);
    }

    public static function floor(): int
    {
        return (int) (self::get()['bounds']['floor'] ?? -20);
    }

    public static function cap(): int
    {
        return (int) (self::get()['bounds']['cap'] ?? 100);
    }
}
