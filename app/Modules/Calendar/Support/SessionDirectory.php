<?php

namespace App\Modules\Calendar\Support;

use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionAttendee;
use App\Modules\Calendar\Services\CompletionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/** The questions other modules ask the calendar (trainers, cohorts, surveys, delegation). Read only. */
final class SessionDirectory
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('calendar_sessions') && Schema::hasTable('calendar_session_attendees');
    }

    /** Sessions the person facilitates (not deleted), soonest first; in one organization or all */
    public static function forFacilitator(int $userId, ?int $organizationId = null): Collection
    {
        if (! self::ready()) {
            return collect();
        }

        return CalendarSession::where('facilitator_user_id', $userId)
            ->when($organizationId, fn ($q) => $q->where('organization_id', $organizationId))
            ->orderBy('starts_at')->get();
    }

    /** @return array<int,string> user_id => status (expected, present, late, absent, excused), people with an account */
    public static function attendanceOf(int $sessionId): array
    {
        if (! self::ready()) {
            return [];
        }

        return SessionAttendee::where('session_id', $sessionId)->whereNotNull('user_id')->pluck('status', 'user_id')
            ->mapWithKeys(fn ($status, $userId) => [(int) $userId => (string) $status])->all();
    }

    /** The person's attendance in the cohort's required sessions, as a percent (null: no required session yet) */
    public static function attendancePercent(int $userId, int $cohortId): ?float
    {
        if (! self::ready()) {
            return null;
        }

        return app(CompletionService::class)->percentFor($userId, $cohortId);
    }

    public static function forget(): void
    {
        self::$ready = null;
    }
}
