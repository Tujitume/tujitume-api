<?php

namespace App\Service\Program;

use App\Models\Auth\User;
use App\Models\Communication\Meeting;
use App\Models\Programs\Monitoring\MESiteVisit;
use App\Models\Programs\Program;
use App\Modules\Meetings\Linkables\SiteVisitLinkable;
use App\Modules\Meetings\Services\MeetingService;
use App\Modules\Meetings\Support\MeetingsModule;
use App\Support\UserDateFormatter;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Online site visits (program expansion, Phase 10D). While the meetings module is on for the program's organization, a
 * site visit is in person or online and has a start time, time zone and length. A visit with a time gets one meeting,
 * linked to it (linkable type `site_visit`): the officer hosts, the applicant is invited and it is accepted at once,
 * online with the officer's link (added later shows "link coming") or in person at the visit's location. It is booked
 * once the checkpoint is sent (before that the visit is the owner's set-up), moved when the visit moves and cancelled
 * when the visit is cancelled or the officer declines.
 *
 * Off, nothing here runs: the site visit routes, answers and emails stay as they were.
 */
class SiteVisitMeetings
{
    public const TYPES = [MESiteVisit::TYPE_IN_PERSON, MESiteVisit::TYPE_ONLINE];

    public const DEFAULT_DURATION = 60;

    /** Order states in which a visit can still be moved or cancelled: the report was not handed in */
    public const OPEN_WORK = ['pending', 'assigned', 'in_progress'];

    /** The program organization of a visit (per request: lists show many visits of a few programs) */
    public static function organizationIdOf(MESiteVisit $visit): ?int
    {
        static $byRequest = null;
        $byRequest ??= new \WeakMap();
        $request = app()->bound('request') ? request() : null;
        $memo = $request ? ($byRequest[$request] ?? []) : [];
        $appId = (int) $visit->app_id;
        if ($appId && array_key_exists($appId, $memo)) {
            return $memo[$appId];
        }
        $program = $visit->relationLoaded('checkpoint') && $visit->checkpoint?->relationLoaded('application')
            ? $visit->checkpoint->application?->program_id
            : null;
        $programId = $program ?: \App\Models\Programs\ProgramApplication::whereKey($visit->app_id)->value('program_id');
        $organizationId = $programId ? Program::find($programId)?->organizationId() : null;
        if ($request && $appId) {
            $memo[$appId] = $organizationId;
            $byRequest[$request] = $memo;
        }

        return $organizationId;
    }

    /** Is the meetings module on for the visit's program organization? */
    public static function on(MESiteVisit $visit): bool
    {
        return MeetingsModule::onFor(self::organizationIdOf($visit));
    }

    public static function onForProgram(?Program $program): bool
    {
        return $program !== null && MeetingsModule::onFor($program->organizationId());
    }

    /** What the assign and reschedule routes also accept while the module is on */
    public static function rules(): array
    {
        return [
            'visit_type' => 'sometimes|in:'.implode(',', self::TYPES),
            'start_time' => 'nullable|date_format:H:i|required_if:visit_type,'.MESiteVisit::TYPE_ONLINE,
            'timezone' => 'nullable|string|timezone:all',
            'duration_minutes' => 'nullable|integer|in:'.implode(',', MeetingsModule::DURATIONS),
            'meeting_link' => 'nullable|url|max:500',
        ];
    }

    /**
     * Fills the visit fields from validated input: in person, the person's own time zone and an hour unless given; the
     * link is kept for online visits only. Keys the input does not name keep the visit's values.
     */
    public static function fields(array $input, User $actor, ?MESiteVisit $visit = null): array
    {
        $type = $input['visit_type'] ?? ($visit?->visit_type ?: MESiteVisit::TYPE_IN_PERSON);
        $fields = [
            'visit_type' => $type,
            'start_time' => array_key_exists('start_time', $input) ? ($input['start_time'] ?: null) : $visit?->start_time,
            'timezone' => UserDateFormatter::zone(($input['timezone'] ?? null) ?: ($visit?->timezone ?: MeetingsModule::zoneOf($actor))),
            'duration_minutes' => (int) (($input['duration_minutes'] ?? null) ?: ($visit?->duration_minutes ?: self::DEFAULT_DURATION)),
            'meeting_link' => array_key_exists('meeting_link', $input) ? ($input['meeting_link'] ?: null) : $visit?->meeting_link,
        ];
        if ($type !== MESiteVisit::TYPE_ONLINE) {
            $fields['meeting_link'] = null;
        }

        return $fields;
    }

    /** The visit can still be moved or cancelled: scheduled, and the officer has not handed in the report */
    public static function changeable(MESiteVisit $visit): bool
    {
        $order = $visit->reviewerOrder;

        return $visit->status === 'scheduled'
            && ($order === null || ($order->acceptance_status !== 'declined' && in_array($order->work_status, self::OPEN_WORK, true)));
    }

    /** The officer can set or change the link of an online visit that is still to happen */
    public static function linkSettable(MESiteVisit $visit): bool
    {
        return $visit->isOnline() && self::changeable($visit) && (bool) $visit->checkpoint?->sent_at;
    }

    /**
     * Does the visit get a meeting now? It needs a time, a sent checkpoint, a scheduled visit and someone to invite.
     * An in-person visit also needs a place (an address or a map pin), and one the applicant is not told about
     * ("internal planning") gets none, so it stays unannounced.
     */
    public function wantsMeeting(MESiteVisit $visit): bool
    {
        $checkpoint = $visit->checkpoint;
        $application = $checkpoint?->application;
        $hasPlace = filled($visit->location) || ($visit->gps_lat !== null && $visit->gps_lng !== null);

        return $visit->start_date && $visit->start_time && $visit->reviewer_id
            && $visit->status === 'scheduled' && $checkpoint && $checkpoint->sent_at
            && $application && $application->user_id && (int) $application->user_id !== (int) $visit->reviewer_id
            && ($visit->isOnline() || ((bool) $checkpoint->should_notify_applicant && $hasPlace));
    }

    /** The visit's meeting (its first row), live or not, or null */
    public function meetingOf(MESiteVisit $visit): ?Meeting
    {
        if (! $visit->meeting_group_key || ! MeetingsModule::ready()) {
            return null;
        }

        return Meeting::where('group_key', $visit->meeting_group_key)->orderBy('id')->first();
    }

    public static function live(?Meeting $meeting): bool
    {
        return $meeting !== null && ! in_array($meeting->status, ['cancelled', 'declined'], true);
    }

    /**
     * Books, moves or re-books the visit's meeting so it matches the visit; cancels it when the visit no longer wants
     * one. Returns what happened: booked, changed, cancelled, or null (nothing to do).
     *
     * @throws \App\Modules\Meetings\Exceptions\MeetingException clash, in_past, invalid_place...
     */
    public function sync(MESiteVisit $visit, User $by): ?string
    {
        $visit->loadMissing(['checkpoint.application.user', 'reviewer']);
        $meeting = $this->meetingOf($visit);
        $live = self::live($meeting);

        if (! $this->wantsMeeting($visit)) {
            if ($live) {
                $this->service()->cancel($meeting, $by, 'The site visit no longer has a meeting.');
            }
            if ($visit->meeting_group_key) {
                $visit->forceFill(['meeting_group_key' => null])->saveQuietly();
            }

            return $live ? 'cancelled' : null;
        }

        $applicant = $visit->checkpoint->application->user;
        $samePeople = $live && (int) $meeting->host_id === (int) $visit->reviewer_id && (int) $meeting->client_id === (int) $applicant->id;
        if ($samePeople) {
            $changes = $this->differences($meeting, $this->meetingData($visit));
            if (! $changes) {
                return null;
            }
            $this->service()->change($meeting, $changes, $by);

            return 'changed';
        }
        if ($live) {
            // Another officer (or applicant): the old meeting goes, a new one is booked with the right people
            $this->service()->cancel($meeting, $by, 'The site visit was given to someone else.');
        }

        $rows = $this->service()->book($this->meetingData($visit) + [
            'host' => $visit->reviewer,
            'invitees' => [$applicant],
            'booked_by' => $by,
            'linkable_type' => SiteVisitLinkable::TYPE,
            'linkable_id' => (int) $visit->id,
            'status' => 'accepted',
            // The visit's own notices and the applicant's site visit email say it (with the date, place or link)
            'notify' => false,
        ]);
        $visit->forceFill(['meeting_group_key' => $rows->first()?->group_key])->saveQuietly();

        return 'booked';
    }

    /** Cancels the visit's live meeting, if it has one */
    public function cancelMeeting(MESiteVisit $visit, User $by, ?string $reason = null, bool $notify = false): bool
    {
        $meeting = $this->meetingOf($visit);
        if (! self::live($meeting)) {
            return false;
        }
        $this->service()->cancel($meeting, $by, $reason);

        return true;
    }

    /** The meeting fields of a visit (book() data and change() changes share these keys) */
    public function meetingData(MESiteVisit $visit): array
    {
        $online = $visit->isOnline();
        $checkpoint = $visit->checkpoint?->checkpoint_name ?: 'Checkpoint '.$visit->checkpoint_id;

        return [
            'date' => Carbon::parse($visit->start_date)->toDateString(),
            'time' => substr((string) $visit->start_time, 0, 5),
            'timezone' => UserDateFormatter::zone($visit->timezone),
            'duration_minutes' => (int) ($visit->duration_minutes ?: self::DEFAULT_DURATION),
            'title' => Str::limit('Site visit: '.$checkpoint, 250, ''),
            'description' => $visit->objective ? Str::limit((string) $visit->objective, 1000, '') : null,
            'place_type' => $online ? 'online' : 'in_person',
            'link' => $online ? ($visit->meeting_link ?: null) : null,
            'location_address' => $online ? null : ($visit->location ?: null),
            'location_lat' => $online ? null : $visit->gps_lat,
            'location_lng' => $online ? null : $visit->gps_lng,
        ];
    }

    /** Only what differs, so an unchanged visit never re-sends a "changed" meeting */
    private function differences(Meeting $meeting, array $data): array
    {
        $current = [
            'date' => substr((string) $meeting->getRawOriginal('date'), 0, 10),
            'time' => substr((string) $meeting->getRawOriginal('time'), 0, 5),
            'timezone' => (string) $meeting->getRawOriginal('timezone'),
            'duration_minutes' => (int) ($meeting->getRawOriginal('duration_minutes') ?: 30),
            'title' => (string) $meeting->getRawOriginal('title'),
            'description' => $meeting->getRawOriginal('description'),
            'place_type' => (string) ($meeting->getRawOriginal('place_type') ?: 'online'),
            'link' => $meeting->getRawOriginal('link') ?: null,
            'location_address' => $meeting->getRawOriginal('location_address') ?: null,
            'location_lat' => $meeting->getRawOriginal('location_lat'),
            'location_lng' => $meeting->getRawOriginal('location_lng'),
        ];
        $changes = [];
        foreach ($data as $key => $value) {
            $old = $current[$key] ?? null;
            $same = in_array($key, ['location_lat', 'location_lng'], true)
                ? ($old === null && $value === null) || ($old !== null && $value !== null && abs((float) $old - (float) $value) < 0.0000001)
                : (string) ($old ?? '') === (string) ($value ?? '');
            if (! $same) {
                $changes[$key] = $value;
            }
        }

        return $changes;
    }

    /**
     * What the API shows about a visit's type, time and meeting (MESiteVisitResource, while the module is on).
     */
    public function present(MESiteVisit $visit, ?Request $request = null): array
    {
        $online = $visit->isOnline();
        $meeting = $this->meetingOf($visit);

        return [
            'meetings_enabled' => true,
            'visit_type' => $visit->visit_type ?: MESiteVisit::TYPE_IN_PERSON,
            'start_time' => $visit->start_time ? substr((string) $visit->start_time, 0, 5) : null,
            'timezone' => $visit->timezone,
            'duration_minutes' => (int) ($visit->duration_minutes ?: self::DEFAULT_DURATION),
            'meeting_link' => $online ? $visit->meeting_link : null,
            'starts_at' => $this->startsAt($visit)?->toIso8601String(),
            'meeting' => $meeting ? [
                'id' => (int) $meeting->id,
                'group_key' => $meeting->group_key,
                'status' => self::live($meeting) ? 'accepted' : (string) $meeting->status,
                'date' => substr((string) $meeting->getRawOriginal('date'), 0, 10),
                'time' => substr((string) $meeting->getRawOriginal('time'), 0, 5),
                'timezone' => $meeting->getRawOriginal('timezone'),
                'starts_at' => MeetingsModule::startsAt($meeting)?->toIso8601String(),
                'duration_minutes' => MeetingsModule::durationOf($meeting),
                'place_type' => $meeting->getRawOriginal('place_type') ?: 'online',
                'link' => $meeting->getRawOriginal('link') ?: null,
                'location_address' => $meeting->getRawOriginal('location_address'),
            ] : null,
            'meeting_rules' => [
                'can_change' => self::changeable($visit),
                'can_set_link' => self::linkSettable($visit),
            ],
            // Set when the program owner cancelled the visit (the reason went to the officer with the cancel notice)
            'cancelled_at' => $visit->cancelled_at?->toIso8601String(),
            'cancel_reason' => $visit->cancelled_at ? $visit->cancel_reason : null,
        ];
    }

    /** The exact start of a visit with a time (UTC), else null */
    public function startsAt(MESiteVisit $visit): ?Carbon
    {
        if (! $visit->start_date || ! $visit->start_time) {
            return null;
        }
        try {
            return Carbon::parse(Carbon::parse($visit->start_date)->toDateString().' '.substr((string) $visit->start_time, 0, 5), UserDateFormatter::zone($visit->timezone))->utc();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * What the applicant's site visit email and notices say: the date, time, time zone, length, and the link (online)
     * or the address (in person). Empty for a visit without a time.
     */
    public function details(MESiteVisit $visit): array
    {
        if (! $visit->start_date || ! $visit->start_time) {
            return [];
        }
        $online = $visit->isOnline();

        return [
            'visit_type' => $online ? 'online' : 'in_person',
            'visit_date' => Carbon::parse($visit->start_date)->format('l, j F Y'),
            'visit_time' => substr((string) $visit->start_time, 0, 5),
            'visit_timezone' => UserDateFormatter::zone($visit->timezone),
            'visit_length' => MeetingsModule::lengthLabel((int) ($visit->duration_minutes ?: self::DEFAULT_DURATION)),
            'visit_link' => $online ? ($visit->meeting_link ?: '') : '',
            'visit_address' => $online ? '' : (string) ($visit->location ?: ''),
        ];
    }

    private function service(): MeetingService
    {
        return app(MeetingService::class);
    }
}
