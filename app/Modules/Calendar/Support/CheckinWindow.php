<?php

namespace App\Modules\Calendar\Support;

use App\Modules\Calendar\Models\CalendarSession;
use Carbon\CarbonInterface;

/** When people can check in: from 60 minutes before the start to 30 minutes after the end (config calendar_module.checkin) */
final class CheckinWindow
{
    /** @return array{opens: CarbonInterface, closes: CarbonInterface, late_after: CarbonInterface} */
    public static function for(CalendarSession $session): array
    {
        $c = (array) config('calendar_module.checkin', []);

        return [
            'opens' => $session->starts_at->copy()->utc()->subMinutes((int) ($c['opens_before'] ?? 60)),
            'closes' => $session->ends_at->copy()->utc()->addMinutes((int) ($c['closes_after'] ?? 30)),
            'late_after' => $session->starts_at->copy()->utc()->addMinutes((int) ($c['late_after'] ?? 10)),
        ];
    }

    public static function isOpen(CalendarSession $session): bool
    {
        $w = self::for($session);
        $now = now()->utc();

        return $now->greaterThanOrEqualTo($w['opens']) && $now->lessThanOrEqualTo($w['closes']);
    }

    /** Marking by hand works from the window's opening onward (no closing: the register can be corrected later) */
    public static function hasOpened(CalendarSession $session): bool
    {
        return now()->utc()->greaterThanOrEqualTo(self::for($session)['opens']);
    }

    /** present before the late mark, late after it */
    public static function statusNow(CalendarSession $session): string
    {
        return now()->utc()->greaterThan(self::for($session)['late_after']) ? 'late' : 'present';
    }
}
