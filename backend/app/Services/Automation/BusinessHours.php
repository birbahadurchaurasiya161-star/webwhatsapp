<?php

namespace App\Services\Automation;

use Carbon\CarbonImmutable;

/**
 * Business hours: {"timezone": "Asia/Kolkata", "days": {"mon": {"from": "09:00", "to": "18:00"}, "sun": null, …}}
 * Timezone न हो तो workspace का।
 */
final class BusinessHours
{
    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /** @param  array<string, mixed>  $conditions */
    public static function isOpen(array $conditions, string $fallbackTimezone, ?CarbonImmutable $at = null): bool
    {
        $tz = (string) ($conditions['timezone'] ?? '') ?: $fallbackTimezone;
        $now = ($at ?? CarbonImmutable::now())->setTimezone(in_array($tz, timezone_identifiers_list(), true) ? $tz : 'UTC');
        $day = $conditions['days'][strtolower($now->format('D'))] ?? null;
        if (! is_array($day) || empty($day['from']) || empty($day['to'])) {
            return false;   // उस दिन बंद
        }
        $time = $now->format('H:i');

        return $time >= $day['from'] && $time < $day['to'];
    }
}
