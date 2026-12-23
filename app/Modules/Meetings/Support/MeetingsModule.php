<?php

namespace App\Modules\Meetings\Support;

use App\Models\Auth\User;
use App\Models\Auth\UserSetting;
use App\Models\Communication\Meeting;
use App\Modules\Access\Modules;
use App\Support\UserDateFormatter;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * The meetings switch and small shared helpers. Personal features (length, place, attendance, chat card) follow the
 * platform switch (Modules::platformOn('meetings')); meetings linked to an organization's record follow that
 * organization's switch (Modules::on). Off, or before the Phase 10 migration has run, meetings work exactly as before.
 */
final class MeetingsModule
{
    public const KEY = 'meetings';

    public const DURATIONS = [30, 60, 90, 120];

    public const PLACES = ['online', 'in_person'];

    public const ATTENDANCE = ['attended', 'missed'];

    /** Reminder flags in meetings.reminders_sent */
    public const REMINDER_DAY = 1;

    public const REMINDER_HOUR = 2;

    /** Columns added by 2026_12_23_910001 (hidden from today's responses while the switch is off) */
    public const COLUMNS = [
        'group_key', 'duration_minutes', 'place_type', 'location_address', 'location_lat', 'location_lng',
        'linkable_type', 'linkable_id', 'organization_id', 'program_id', 'application_id', 'booked_by',
        'attendance', 'attendance_note', 'attendance_marked_at', 'attendance_marked_by',
        'cancelled_by', 'cancelled_at', 'cancel_reason', 'reminders_sent', 'sequence',
    ];

    private static ?bool $ready = null;

    private static ?bool $messagesReady = null;

    private static ?bool $schedulesReady = null;

    /** The platform switch is on and the columns exist */
    public static function active(): bool
    {
        return Modules::platformOn(self::KEY) && self::ready();
    }

    /** On for this organization (a linked meeting, or one booked from the organization's dashboard) */
    public static function onFor(?int $organizationId): bool
    {
        return $organizationId !== null && $organizationId > 0 && self::ready() && Modules::on(self::KEY, $organizationId);
    }

    public static function ready(): bool
    {
        return self::$ready ??= self::hasColumn('meetings', 'group_key');
    }

    public static function messagesReady(): bool
    {
        return self::$messagesReady ??= self::hasColumn('messages', 'meeting_id');
    }

    public static function schedulesReady(): bool
    {
        return self::$schedulesReady ??= self::hasColumn('schedules', 'meeting_link');
    }

    /** Tests: the schema changed */
    public static function forget(): void
    {
        self::$ready = self::$messagesReady = self::$schedulesReady = null;
    }

    private static function hasColumn(string $table, string $column): bool
    {
        try {
            return Schema::hasColumn($table, $column);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** A person's Settings › Timezone (Africa/Nairobi when never set) */
    public static function zoneOf(?User $user): string
    {
        $zone = $user ? UserSetting::query()->where('user_id', $user->id)->value('timezone') : null;

        return UserDateFormatter::zone($zone);
    }

    public static function name(?User $user): string
    {
        if (! $user) {
            return '';
        }

        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: (string) ($user->display_name ?: $user->email);
    }

    /** The exact moment a row starts (UTC): starts_at, or its date and time read in its own zone (older rows) */
    public static function startsAt(Meeting $meeting): ?Carbon
    {
        try {
            $stored = $meeting->getRawOriginal('starts_at') ?? $meeting->getAttributes()['starts_at'] ?? null;
            if ($stored) {
                return $stored instanceof \DateTimeInterface ? Carbon::instance($stored)->utc() : Carbon::parse((string) $stored, 'UTC');
            }
            $zone = UserDateFormatter::zone($meeting->getAttributes()['timezone'] ?? null);

            return Carbon::parse(substr((string) ($meeting->getAttributes()['date'] ?? ''), 0, 10).' '.substr((string) ($meeting->getAttributes()['time'] ?? ''), 0, 5), $zone)->utc();
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function durationOf(Meeting $meeting): int
    {
        $minutes = (int) ($meeting->getAttributes()['duration_minutes'] ?? 30);

        return $minutes > 0 ? $minutes : 30;
    }

    public static function endsAt(Meeting $meeting): ?Carbon
    {
        $start = self::startsAt($meeting);

        return $start?->copy()->addMinutes(self::durationOf($meeting));
    }

    /** "Monday, 12 October 2026 at 12:30 EAT": the start in the reader's own Settings time zone */
    public static function when(Meeting $meeting, ?User $reader = null): string
    {
        try {
            $at = self::startsAt($meeting);
            if (! $at) {
                return trim($meeting->date.' '.$meeting->time);
            }

            return $at->copy()->setTimezone(self::zoneOf($reader))->format('l, j F Y \a\t H:i T');
        } catch (\Throwable $e) {
            return trim($meeting->date.' '.$meeting->time);
        }
    }

    /** "30 minutes", "1 hour", "1 hour 30 minutes", "2 hours" */
    public static function lengthLabel(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;
        $parts = [];
        if ($hours) {
            $parts[] = $hours.' '.($hours === 1 ? 'hour' : 'hours');
        }
        if ($rest || ! $hours) {
            $parts[] = $rest.' minutes';
        }

        return implode(' ', $parts);
    }

    /** A map link for a pin (no map library: the person's own maps app opens it) */
    public static function mapUrl($lat, $lng): ?string
    {
        if ($lat === null || $lng === null || $lat === '' || $lng === '') {
            return null;
        }

        return 'https://www.google.com/maps/search/?api=1&query='.round((float) $lat, 6).','.round((float) $lng, 6);
    }
}
