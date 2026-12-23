<?php

namespace App\Modules\Meetings\Services;

use App\Models\Auth\User;
use App\Models\Communication\Meeting;
use App\Models\Communication\Schedule;
use App\Modules\Access\AccessAudit;
use App\Modules\Meetings\Exceptions\MeetingException;
use App\Modules\Meetings\Support\Linkables;
use App\Modules\Meetings\Support\MeetingsModule;
use App\Service\Organization\OrganizationAudit;
use App\Support\UserDateFormatter;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The one way meetings are booked, changed, cancelled and marked (Phase 10B, guide section 13). A meeting is one row
 * per invited person sharing a group_key; the host is the same on every row. The date and time are the booker's clock
 * in `timezone`; `starts_at` is that moment in UTC.
 *
 * While the meetings switch is off (or before the Phase 10 migration has run) book() behaves exactly as booking did
 * before: no new checks, today's columns only, today's notices. The other methods are only reached with the switch on.
 *
 * Who may call change() and cancel() is the caller's rule (the controller checks participants and team access levels;
 * a module checks its own record). markAttendance() checks that $by is the host.
 */
class MeetingService
{
    public function __construct(private MeetingNotifier $notifier)
    {
    }

    // ── Book ────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Books one meeting: one row per invitee, sharing a group_key. Checks the duration (30/60/90/120), the place, the
     * host's clashes with their other live meetings, and, with $data['within_office_hours'] true, that the time is inside
     * the host's Office Hours. Linked meetings get organization/program/application from the linkable.
     * $data: host (User), invitees (list<User>), booked_by (User), date (Y-m-d), time (H:i), timezone, duration_minutes,
     *        title, description?, place_type, link?, location_address?, location_lat?, location_lng?,
     *        linkable_type?, linkable_id?, status? ('pending' default; 'accepted' for linked bookings),
     *        within_office_hours? (bool), notify? (bool, default true)
     *        Extra keys: organization_id? (a booking made from an organization's dashboard; the caller checked the
     *        person is on its team), checks? (bool, default true: the length, past and clash checks).
     * @return Collection<int, Meeting>
     * @throws MeetingException  code: invalid_duration | outside_office_hours | clash | in_past | not_allowed |
     *                           no_invitees | invalid_place | invalid_linkable
     */
    public function book(array $data): Collection
    {
        /** @var User $host */
        $host = $data['host'] ?? null;
        if (! $host instanceof User) {
            throw new MeetingException('not_allowed', 'A meeting needs a host.');
        }
        $bookedBy = ($data['booked_by'] ?? null) instanceof User ? $data['booked_by'] : $host;
        $invitees = collect($data['invitees'] ?? [])
            ->filter(fn ($u) => $u instanceof User && (int) $u->id !== (int) $host->id)
            ->unique(fn (User $u) => (int) $u->id)->values();
        if ($invitees->isEmpty()) {
            throw new MeetingException('no_invitees');
        }

        $extended = MeetingsModule::active();
        $zone = UserDateFormatter::zone(($data['timezone'] ?? null) ?: MeetingsModule::zoneOf($bookedBy));
        $date = (string) ($data['date'] ?? '');
        $time = (string) ($data['time'] ?? '');
        try {
            $startsAt = Carbon::parse(substr($date, 0, 10).' '.substr($time, 0, 5), $zone)->utc();
        } catch (\Throwable $e) {
            throw new MeetingException('in_past', 'The date or time is not valid.');
        }

        $extra = [];
        if ($extended) {
            $duration = (int) ($data['duration_minutes'] ?? 30);
            if (! in_array($duration, MeetingsModule::DURATIONS, true)) {
                throw new MeetingException('invalid_duration');
            }
            $place = $this->place($data);
            $anchors = ['organization_id' => null, 'program_id' => null, 'application_id' => null];
            $linkType = isset($data['linkable_type']) && $data['linkable_type'] !== '' ? (string) $data['linkable_type'] : null;
            $linkId = $linkType !== null ? (int) ($data['linkable_id'] ?? 0) : null;
            if ($linkType !== null) {
                $found = Linkables::anchors($linkType, $linkId);
                if (! Linkables::has($linkType) || $found === null) {
                    throw new MeetingException('invalid_linkable');
                }
                $anchors = $found;
            } elseif (! empty($data['organization_id'])) {
                $anchors['organization_id'] = (int) $data['organization_id'];
            }

            if ($data['checks'] ?? true) {
                if (! $startsAt->isFuture()) {
                    throw new MeetingException('in_past');
                }
                if ($this->clashes($host, $startsAt, $duration)) {
                    throw new MeetingException('clash');
                }
            }
            if (! empty($data['within_office_hours']) && ! $this->insideOfficeHours($host, $startsAt, $duration)) {
                throw new MeetingException('outside_office_hours');
            }

            $extra = [
                'group_key' => (string) Str::uuid(),
                'duration_minutes' => $duration,
                'linkable_type' => $linkType,
                'linkable_id' => $linkId,
                'organization_id' => $anchors['organization_id'],
                'program_id' => $anchors['program_id'],
                'application_id' => $anchors['application_id'],
                'booked_by' => $bookedBy->id,
                'reminders_sent' => 0,
                'sequence' => 0,
            ] + $place;
        }

        $link = $extended && ($extra['place_type'] ?? 'online') === 'in_person' ? '' : (string) ($data['link'] ?? '');
        $status = in_array($data['status'] ?? 'pending', ['pending', 'accepted'], true) ? ($data['status'] ?? 'pending') : 'pending';
        $hostName = trim($host->first_name.' '.$host->last_name);
        // Every row of one meeting is created together, so they share the same created_at (today's grouping)
        $createdAt = now();

        $save = function () use ($invitees, $host, $hostName, $date, $time, $zone, $startsAt, $data, $link, $status, $extra, $createdAt) {
            $rows = collect();
            foreach ($invitees as $client) {
                $meeting = new Meeting([
                    'host_id' => $host->id,
                    'client_id' => $client->id,
                    'host_name' => $hostName,
                    'client_name' => trim($client->first_name.' '.$client->last_name),
                    'date' => $date,
                    'time' => $time,
                    'timezone' => $zone,
                    'starts_at' => $startsAt,
                    'title' => $data['title'] ?? null,
                    'description' => $data['description'] ?? null,
                    'link' => $link,
                    'status' => $status,
                ] + $extra);
                $meeting->created_at = $createdAt;
                $meeting->updated_at = $createdAt;
                $meeting->save();
                $rows->push($meeting);
            }

            return $rows;
        };

        $organizationId = $extra['organization_id'] ?? null;
        // A meeting of an organization is told in its audit by name (meeting set); a personal one is logged as today
        $rows = $organizationId ? OrganizationAudit::withoutAudit($save) : $save();
        if ($organizationId) {
            $first = $rows->first();
            AccessAudit::log((int) $organizationId, $bookedBy, 'meeting_set', 'meeting', (int) $first->id, (string) $first->title, [
                'when' => ['old' => null, 'new' => $startsAt->toIso8601String()],
                'duration_minutes' => ['old' => null, 'new' => $extra['duration_minutes']],
                'place_type' => ['old' => null, 'new' => $extra['place_type']],
                'invitees' => ['old' => null, 'new' => $rows->pluck('client_name')->implode(', ')],
                'linked' => ['old' => null, 'new' => $extra['linkable_type'] ? $extra['linkable_type'].' #'.$extra['linkable_id'] : null],
            ]);
        }

        if ($data['notify'] ?? true) {
            $this->notifier->booked($rows, $host, $bookedBy);
        }

        return $rows;
    }

    /** place_type, location_address, location_lat, location_lng from the data */
    private function place(array $data): array
    {
        $type = (string) ($data['place_type'] ?? 'online');
        if (! in_array($type, MeetingsModule::PLACES, true)) {
            throw new MeetingException('invalid_place');
        }
        if ($type === 'online') {
            return ['place_type' => 'online', 'location_address' => null, 'location_lat' => null, 'location_lng' => null];
        }
        $address = trim((string) ($data['location_address'] ?? ''));
        $lat = $data['location_lat'] ?? null;
        $lng = $data['location_lng'] ?? null;
        $pin = is_numeric($lat) && is_numeric($lng) && abs((float) $lat) <= 90 && abs((float) $lng) <= 180;
        if ($address === '' && ! $pin) {
            throw new MeetingException('invalid_place');
        }

        return [
            'place_type' => 'in_person',
            'location_address' => $address !== '' ? Str::limit($address, 500, '') : null,
            'location_lat' => $pin ? round((float) $lat, 7) : null,
            'location_lng' => $pin ? round((float) $lng, 7) : null,
        ];
    }

    // ── Change ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** Moves or edits every row of the meeting (date, time, timezone, duration, title, description, place, link);
     *  raises sequence, re-checks clashes (and hours when asked), resets reminders, notifies "changed".
     * @throws MeetingException cancelled | invalid_duration | invalid_place | in_past | clash | outside_office_hours */
    public function change(Meeting $meeting, array $changes, User $by, bool $withinOfficeHours = false): Collection
    {
        $rows = $this->rowsOf($meeting);
        if ($rows->every(fn (Meeting $row) => in_array($row->status, ['cancelled', 'declined'], true))) {
            throw new MeetingException('cancelled');
        }
        $first = $rows->first();
        $host = User::find($first->host_id) ?? $by;
        $attributes = $first->getAttributes();

        $date = array_key_exists('date', $changes) ? (string) $changes['date'] : (string) $attributes['date'];
        $time = array_key_exists('time', $changes) ? (string) $changes['time'] : (string) $attributes['time'];
        $zone = array_key_exists('timezone', $changes) && $changes['timezone'] ? UserDateFormatter::zone((string) $changes['timezone']) : UserDateFormatter::zone($attributes['timezone'] ?? null);
        $duration = array_key_exists('duration_minutes', $changes) ? (int) $changes['duration_minutes'] : MeetingsModule::durationOf($first);
        if (! in_array($duration, MeetingsModule::DURATIONS, true)) {
            throw new MeetingException('invalid_duration');
        }
        try {
            $startsAt = Carbon::parse(substr($date, 0, 10).' '.substr($time, 0, 5), $zone)->utc();
        } catch (\Throwable $e) {
            throw new MeetingException('in_past', 'The date or time is not valid.');
        }

        $new = [
            'date' => $date,
            'time' => $time,
            'timezone' => $zone,
            'duration_minutes' => $duration,
            'title' => array_key_exists('title', $changes) ? $changes['title'] : $attributes['title'],
            'description' => array_key_exists('description', $changes) ? $changes['description'] : $attributes['description'],
        ];
        $placeInput = [
            'place_type' => $changes['place_type'] ?? ($attributes['place_type'] ?? 'online'),
            'location_address' => array_key_exists('location_address', $changes) ? $changes['location_address'] : ($attributes['location_address'] ?? null),
            'location_lat' => array_key_exists('location_lat', $changes) ? $changes['location_lat'] : ($attributes['location_lat'] ?? null),
            'location_lng' => array_key_exists('location_lng', $changes) ? $changes['location_lng'] : ($attributes['location_lng'] ?? null),
        ];
        $new += $this->place($placeInput);
        $new['link'] = $new['place_type'] === 'in_person' ? '' : (string) (array_key_exists('link', $changes) ? ($changes['link'] ?? '') : ($attributes['link'] ?? ''));

        $oldStart = MeetingsModule::startsAt($first);
        $moved = ! $oldStart || ! $oldStart->equalTo($startsAt) || $duration !== MeetingsModule::durationOf($first);

        $diff = [];
        $blank = fn ($v) => $v === '' ? null : $v;
        foreach ($new as $field => $value) {
            $before = $blank($attributes[$field] ?? null);
            $after = $blank($value);
            $same = in_array($field, ['location_lat', 'location_lng'], true)
                ? ($before === null && $after === null) || ($before !== null && $after !== null && abs((float) $before - (float) $after) < 0.0000001)
                : ($before === null) === ($after === null) && (string) $before === (string) $after;
            if (! $same) {
                $diff[$field] = ['old' => $before, 'new' => $after];
            }
        }
        if (! $diff && ! $moved) {
            return $rows;
        }

        if ($moved) {
            if (! $startsAt->isFuture()) {
                throw new MeetingException('in_past');
            }
            if ($this->clashes($host, $startsAt, $duration, $rows->pluck('id')->all())) {
                throw new MeetingException('clash');
            }
            if ($withinOfficeHours && ! $this->insideOfficeHours($host, $startsAt, $duration)) {
                throw new MeetingException('outside_office_hours');
            }
        }

        $key = $this->ensureGroupKey($rows);
        $update = $new + ['starts_at' => $startsAt->toDateTimeString(), 'sequence' => (int) ($attributes['sequence'] ?? 0) + 1, 'updated_at' => now()];
        if ($moved) {
            $update['reminders_sent'] = 0;
            $update['attendance'] = null;
            $update['attendance_note'] = null;
            $update['attendance_marked_at'] = null;
            $update['attendance_marked_by'] = null;
        }
        $organizationId = isset($attributes['organization_id']) ? (int) $attributes['organization_id'] : 0;
        $write = fn () => Meeting::where('group_key', $key)->get()->each(fn (Meeting $row) => $row->forceFill($update)->save());
        $organizationId ? OrganizationAudit::withoutAudit($write) : $write();

        $fresh = Meeting::where('group_key', $key)->orderBy('id')->get();
        if ($organizationId) {
            if ($moved) {
                $diff['when'] = ['old' => $oldStart?->toIso8601String(), 'new' => $startsAt->toIso8601String()];
            }
            AccessAudit::log($organizationId, $by, 'meeting_changed', 'meeting', (int) $fresh->first()->id, (string) $fresh->first()->title, $diff);
        }
        $this->notifier->changed($fresh, $by);

        return $fresh;
    }

    // ── Cancel ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** Cancels every row (or one invitee's row with $onlyRow). Records who and why; notifies "cancelled". A cancel by
     *  the host never counts against the other person.
     * @throws MeetingException cancelled (nothing left to cancel) */
    public function cancel(Meeting $meeting, User $by, ?string $reason = null, bool $onlyRow = false): Collection
    {
        $rows = ($onlyRow ? collect([$meeting->fresh() ?? $meeting]) : $this->rowsOf($meeting))
            ->filter(fn (Meeting $row) => $row->status !== 'cancelled')->values();
        if ($rows->isEmpty()) {
            throw new MeetingException('cancelled', 'This meeting is already cancelled.');
        }
        $wasLive = $rows->filter(fn (Meeting $row) => $row->status !== 'declined')->pluck('id')->map(fn ($id) => (int) $id);
        $extended = MeetingsModule::ready();
        $reason = $reason !== null && trim($reason) !== '' ? Str::limit(trim($reason), 500, '') : null;
        $organizationId = (int) ($rows->first()->getAttributes()['organization_id'] ?? 0);

        $write = function () use ($rows, $by, $reason, $extended) {
            foreach ($rows as $row) {
                $row->status = 'cancelled';
                if ($extended && MeetingsModule::active()) {
                    $row->cancelled_by = $by->id;
                    $row->cancelled_at = now();
                    $row->cancel_reason = $reason;
                    $row->sequence = (int) ($row->getAttributes()['sequence'] ?? 0) + 1;
                }
                $row->save();
            }
        };
        $organizationId ? OrganizationAudit::withoutAudit($write) : $write();

        if ($organizationId) {
            AccessAudit::log($organizationId, $by, 'meeting_cancelled', 'meeting', (int) $rows->first()->id, (string) $rows->first()->title, [
                'status' => ['old' => 'live', 'new' => 'cancelled'],
                'people' => ['old' => null, 'new' => $rows->pluck('client_name')->implode(', ')],
                'reason' => ['old' => null, 'new' => $reason],
            ]);
        }
        $this->notifier->cancelled($rows, $by, $reason, $wasLive);

        return $rows;
    }

    /** Does this row count against the invited person? Missed, or cancelled by them. A host's cancel never does. */
    public function countsAgainstInvitee(Meeting $row): bool
    {
        $attributes = $row->getAttributes();
        if (($attributes['attendance'] ?? null) === 'missed') {
            return true;
        }

        return $row->status === 'cancelled' && isset($attributes['cancelled_by']) && (int) $attributes['cancelled_by'] === (int) $row->client_id;
    }

    // ── Attendance ──────────────────────────────────────────────────────────────────────────────────────────────

    /** The host marks one person's row Attended or Missed, after the start time; notifies "marked missed".
     * @throws MeetingException not_allowed | invalid_attendance | cancelled | too_early */
    public function markAttendance(Meeting $meeting, User $by, string $attendance, ?string $note = null): Meeting
    {
        if ((int) $meeting->host_id !== (int) $by->id) {
            throw new MeetingException('not_allowed', 'Only the host can mark attendance.');
        }
        if (! in_array($attendance, MeetingsModule::ATTENDANCE, true)) {
            throw new MeetingException('invalid_attendance');
        }
        if (in_array($meeting->status, ['cancelled', 'declined'], true)) {
            throw new MeetingException('cancelled', 'A cancelled or declined meeting has no attendance.');
        }
        $start = MeetingsModule::startsAt($meeting);
        if (! $start || $start->isFuture()) {
            throw new MeetingException('too_early');
        }

        $before = ['attendance' => $meeting->getAttributes()['attendance'] ?? null, 'attendance_note' => $meeting->getAttributes()['attendance_note'] ?? null];
        $note = $note !== null && trim($note) !== '' ? Str::limit(trim($note), 500, '') : null;
        $organizationId = (int) ($meeting->getAttributes()['organization_id'] ?? 0);
        $write = function () use ($meeting, $attendance, $note, $by) {
            $meeting->forceFill([
                'attendance' => $attendance,
                'attendance_note' => $note,
                'attendance_marked_at' => now(),
                'attendance_marked_by' => $by->id,
            ])->save();
        };
        $organizationId ? OrganizationAudit::withoutAudit($write) : $write();

        if ($organizationId) {
            AccessAudit::log($organizationId, $by, 'meeting_attendance_marked', 'meeting', (int) $meeting->id, (string) $meeting->client_name, [
                'attendance' => ['old' => $before['attendance'], 'new' => $attendance],
            ]);
        }
        if ($attendance === 'missed' && $before['attendance'] !== 'missed') {
            $this->notifier->missed($meeting, $by);
        }

        return $meeting;
    }

    // ── Reading ─────────────────────────────────────────────────────────────────────────────────────────────────

    /** The rows linked to a record (newest first), for "this record lists its meetings". */
    public function forLinkable(string $type, int $id): Collection
    {
        if (! MeetingsModule::ready()) {
            return collect();
        }

        return Meeting::where('linkable_type', $type)->where('linkable_id', $id)
            ->orderByDesc('starts_at')->orderByDesc('id')->get();
    }

    /** All the rows of one meeting (one per invited person): by group_key, or today's grouping for older rows */
    public function rowsOf(Meeting $meeting): Collection
    {
        $key = MeetingsModule::ready() ? ($meeting->getAttributes()['group_key'] ?? null) : null;
        if ($key) {
            return Meeting::where('group_key', $key)->orderBy('id')->get();
        }

        return Meeting::where('host_id', $meeting->host_id)
            ->where('title', $meeting->title)
            ->where('link', $meeting->link)
            ->where('date', $meeting->getRawOriginal('date'))
            ->where('time', $meeting->getRawOriginal('time'))
            ->where('created_at', $meeting->getRawOriginal('created_at'))
            ->orderBy('id')
            ->get();
    }

    /** A group made before group_key gets one (once), so later changes keep its rows together */
    private function ensureGroupKey(Collection $rows): string
    {
        $key = $rows->map(fn (Meeting $row) => $row->getAttributes()['group_key'] ?? null)->filter()->first();
        if (! $key) {
            $key = (string) Str::uuid();
        }
        $missing = $rows->filter(fn (Meeting $row) => ($row->getAttributes()['group_key'] ?? null) !== $key)->pluck('id')->all();
        if ($missing) {
            Meeting::whereIn('id', $missing)->update(['group_key' => $key]);
        }

        return $key;
    }

    /** Free start times of a host between two days for a length, from their Office Hours minus their live meetings.
     *  $fromDate/$toDate (Y-m-d) are days in $timezone; each slot is in $timezone, every 30 minutes, in the future.
     * @return list<array{date:string, time:string, starts_at:string}> */
    public function freeSlots(User $host, string $fromDate, string $toDate, int $minutes, string $timezone): array
    {
        $zone = UserDateFormatter::zone($timezone);
        try {
            $from = Carbon::parse(substr($fromDate, 0, 10), $zone)->startOfDay();
            $to = Carbon::parse(substr($toDate, 0, 10), $zone)->endOfDay();
        } catch (\Throwable $e) {
            return [];
        }
        if ($to->lessThan($from) || ! in_array($minutes, MeetingsModule::DURATIONS, true)) {
            return [];
        }
        if ($from->diffInDays($to) > 62) {
            $to = $from->copy()->addDays(62)->endOfDay();
        }

        $hours = $this->officeHours($host);
        if (! $hours) {
            return [];
        }
        $busy = $this->busy($host, $from->copy()->utc()->subHours(3), $to->copy()->utc()->addHours(3));
        $now = now()->utc();
        $slots = [];
        foreach ($hours as $range) {
            $day = $from->copy()->setTimezone($range['zone'])->startOfDay()->subDay();
            $last = $to->copy()->setTimezone($range['zone'])->endOfDay();
            for (; $day->lessThanOrEqualTo($last); $day->addDay()) {
                if (strcasecmp($day->format('l'), $range['day']) !== 0) {
                    continue;
                }
                for ($m = $range['start']; $m + $minutes <= $range['end']; $m += 30) {
                    $start = $day->copy()->addMinutes($m)->utc();
                    if (! $start->greaterThan($now)) {
                        continue;
                    }
                    $local = $start->copy()->setTimezone($zone);
                    if ($local->lessThan($from) || $local->greaterThan($to)) {
                        continue;
                    }
                    $end = $start->copy()->addMinutes($minutes);
                    if ($this->overlapsAny($busy, $start, $end)) {
                        continue;
                    }
                    $slots[$start->timestamp] = ['date' => $local->format('Y-m-d'), 'time' => $local->format('H:i'), 'starts_at' => $start->toIso8601String()];
                }
            }
        }
        ksort($slots);

        return array_values($slots);
    }

    /** Does the host have any Office Hours at all? */
    public function hasOfficeHours(User $host): bool
    {
        return $this->officeHours($host) !== [];
    }

    /** The host's default meeting link for sessions booked in their hours (Office Hours), or null */
    public function defaultLink(User $host): ?string
    {
        if (! MeetingsModule::schedulesReady()) {
            return null;
        }
        $link = Schedule::where('user_id', $host->id)->whereNotNull('meeting_link')->latest()->value('meeting_link');

        return $link !== null && trim((string) $link) !== '' ? (string) $link : null;
    }

    // ── Rules ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** The host's live meetings (hosted and not cancelled or declined, or accepted invitations) overlapping [start, start+minutes) */
    public function clashes(User $host, Carbon $start, int $minutes, array $exceptIds = []): bool
    {
        $end = $start->copy()->addMinutes($minutes);

        return $this->overlapsAny($this->busy($host, $start->copy()->subMinutes(120), $end, $exceptIds), $start, $end);
    }

    /** Is [start, start+minutes) inside one of the host's Office Hours ranges (in the schedule's own time zone)? */
    public function insideOfficeHours(User $host, Carbon $start, int $minutes): bool
    {
        foreach ($this->officeHours($host) as $range) {
            $local = $start->copy()->setTimezone($range['zone']);
            if (strcasecmp($local->format('l'), $range['day']) !== 0) {
                continue;
            }
            $from = (int) $local->format('G') * 60 + (int) $local->format('i');
            if ($from >= $range['start'] && $from + $minutes <= $range['end']) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{start:Carbon, end:Carbon}> the host's busy times that start in the window */
    private function busy(User $host, Carbon $from, Carbon $to, array $exceptIds = []): array
    {
        $rows = Meeting::query()
            ->where(function ($q) use ($host) {
                $q->where(fn ($q) => $q->where('host_id', $host->id)->whereNotIn('status', ['cancelled', 'declined']))
                    ->orWhere(fn ($q) => $q->where('client_id', $host->id)->where('status', 'accepted'));
            })
            ->whereBetween('starts_at', [$from->copy()->utc()->toDateTimeString(), $to->copy()->utc()->toDateTimeString()])
            ->when($exceptIds, fn ($q) => $q->whereNotIn('id', $exceptIds))
            ->get();

        return $rows->map(function (Meeting $row) {
            $start = MeetingsModule::startsAt($row);

            return $start ? ['start' => $start, 'end' => $start->copy()->addMinutes(MeetingsModule::durationOf($row))] : null;
        })->filter()->values()->all();
    }

    private function overlapsAny(array $busy, Carbon $start, Carbon $end): bool
    {
        foreach ($busy as $slot) {
            if ($slot['start']->lessThan($end) && $slot['end']->greaterThan($start)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The host's Office Hours as ranges: [{zone, day (Monday..), start, end (minutes from midnight)}]. Saved by
     * create-schedule as JSON lists (stored JSON-encoded twice: both forms are read).
     */
    public function officeHours(User $host): array
    {
        $ranges = [];
        foreach (Schedule::where('user_id', $host->id)->get() as $schedule) {
            $days = $this->list($schedule->day);
            $starts = $this->list($schedule->start_hour);
            $ends = $this->list($schedule->end_hour);
            $zone = UserDateFormatter::zone($schedule->timezone);
            foreach ($days as $i => $day) {
                $start = $this->minutes($starts[$i] ?? null);
                $end = $this->minutes($ends[$i] ?? null);
                if (! is_string($day) || $start === null || $end === null) {
                    continue;
                }
                if ($end === 0) {
                    $end = 1440; // "until midnight"
                }
                if ($end <= $start) {
                    continue;
                }
                $ranges[] = ['zone' => $zone, 'day' => ucfirst(strtolower(trim($day))), 'start' => $start, 'end' => $end];
            }
        }

        return $ranges;
    }

    private function list($value): array
    {
        for ($i = 0; $i < 3 && is_string($value); $i++) {
            $decoded = json_decode($value, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return [];
            }
            $value = $decoded;
        }

        return is_array($value) ? array_values($value) : [];
    }

    private function minutes($value): ?int
    {
        if (! is_string($value) || ! preg_match('/^(\d{1,2}):(\d{2})/', trim($value), $m)) {
            return null;
        }
        $h = (int) $m[1];
        $min = (int) $m[2];
        if ($h > 24 || $min > 59) {
            return null;
        }

        return min(1440, $h * 60 + $min);
    }
}
