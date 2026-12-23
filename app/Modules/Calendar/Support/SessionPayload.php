<?php

namespace App\Modules\Calendar\Support;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Models\Programs\Rounds\ProgramRound;
use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionAttendee;
use App\Modules\Calendar\Models\SessionMaterial;
use App\Modules\Calendar\Models\SessionParticipant;
use App\Modules\Calendar\Services\AttendeeService;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Support\ApiContract;
use Illuminate\Support\Collection;

/**
 * What the API shows of a session. starts_at / ends_at stay ISO 8601 in UTC (moments, UserDateFormatter::MOMENT_FIELDS);
 * local_start / local_end are the clock times in the session's own zone, as they were typed.
 */
final class SessionPayload
{
    /** @param Collection<int,CalendarSession> $sessions */
    public static function list(Collection $sessions): array
    {
        $ids = $sessions->pluck('id');
        $counts = SessionAttendee::whereIn('session_id', $ids)->selectRaw('session_id, status, count(*) as c')->groupBy('session_id', 'status')->get()
            ->groupBy('session_id');
        $programs = Program::whereIn('id', $sessions->pluck('program_id')->filter()->unique())->get(['id', 'program_title'])->keyBy('id');
        $people = User::whereIn('id', $sessions->pluck('facilitator_user_id')->filter()->unique())->get()->keyBy('id');

        return $sessions->map(fn (CalendarSession $s) => self::summary($s, self::countsFrom($counts[$s->id] ?? collect()), $programs[$s->program_id] ?? null, $people[$s->facilitator_user_id] ?? null))->values()->all();
    }

    public static function summary(CalendarSession $s, array $counts, ?Program $program = null, ?User $facilitator = null): array
    {
        $zone = $s->timezone ?: 'UTC';

        return [
            'id' => (int) $s->id,
            'title' => $s->title,
            'activity_type' => $s->activity_type,
            'status' => ApiContract::statusMeta('calendar_session', $s->status),
            'program' => $program ? ['id' => (int) $program->id, 'title' => $program->program_title] : ($s->program_id ? ['id' => (int) $s->program_id, 'title' => null] : null),
            'round_id' => $s->round_id ? (int) $s->round_id : null,
            'starts_at' => $s->starts_at->copy()->utc()->toIso8601String(),
            'ends_at' => $s->ends_at->copy()->utc()->toIso8601String(),
            'local_start' => $s->starts_at->copy()->setTimezone($zone)->format('Y-m-d\TH:i'),
            'local_end' => $s->ends_at->copy()->setTimezone($zone)->format('Y-m-d\TH:i'),
            'duration_minutes' => (int) $s->duration_minutes,
            'timezone' => $zone,
            'format' => $s->format,
            'venue' => $s->isPhysical() ? ['name' => $s->venue_name, 'address' => $s->venue_address, 'map_url' => $s->map_url,
                'latitude' => $s->latitude, 'longitude' => $s->longitude] : null,
            'virtual' => $s->isVirtual() ? ['url' => $s->virtual_url, 'notes' => $s->virtual_notes] : null,
            'facilitator' => $s->facilitator_user_id ? ['id' => (int) $s->facilitator_user_id, 'name' => $facilitator ? AttendeeService::nameOf($facilitator) : null, 'kind' => $s->facilitator_kind] : null,
            'capacity' => $s->capacity,
            'counts' => $counts,
        ];
    }

    /** Everything staff see (the session editor and detail page) */
    public static function detail(CalendarSession $s): array
    {
        $counts = self::countsFrom(SessionAttendee::where('session_id', $s->id)->selectRaw('status, count(*) as c')->groupBy('status')->get());
        $base = self::summary($s, $counts, $s->program_id ? Program::find($s->program_id, ['id', 'program_title']) : null, $s->facilitator_user_id ? User::find($s->facilitator_user_id) : null);
        $round = $s->round_id ? ProgramRound::find($s->round_id, ['id', 'round_name', 'round_number']) : null;
        $creator = $s->created_by ? User::find($s->created_by) : null;

        return $base + [
            'round' => $round ? ['id' => (int) $round->id, 'name' => $round->round_name, 'number' => (int) $round->round_number] : null,
            'instructions' => $s->instructions,
            'attendance_required' => (bool) $s->attendance_required,
            'checkin_method' => $s->checkin_method,
            'completion_rule' => $s->completion_rule,
            'completion_notes' => $s->completion_notes,
            'reminders' => array_values(array_map('intval', (array) ($s->reminders ?? []))),
            'feedback_survey_id' => $s->feedback_survey_id ? (int) $s->feedback_survey_id : null,
            'sequence' => (int) $s->sequence,
            'materials' => self::materials($s),
            'participants' => self::participants($s),
            'published_at' => $s->published_at?->toDateTimeString(),
            'cancelled_at' => $s->cancelled_at?->toDateTimeString(),
            'cancel_reason' => $s->cancel_reason,
            'completed_at' => $s->completed_at?->toDateTimeString(),
            'created_by' => $creator ? ['id' => (int) $creator->id, 'name' => AttendeeService::nameOf($creator)] : null,
            'created_at' => $s->created_at?->toDateTimeString(),
            'updated_at' => $s->updated_at?->toDateTimeString(),
        ];
    }

    /** What an invited person or an external facilitator sees: no participant list, no emails */
    public static function forAudience(CalendarSession $s, User $user, ?SessionAttendee $mine): array
    {
        $facilitator = $s->facilitator_user_id ? User::find($s->facilitator_user_id) : null;
        $isFacilitator = (int) $s->facilitator_user_id === (int) $user->id;
        $counts = $isFacilitator ? self::countsFrom(SessionAttendee::where('session_id', $s->id)->selectRaw('status, count(*) as c')->groupBy('status')->get()) : [];
        $organization = \App\Models\Organizations\Organization::find($s->organization_id);
        $base = self::summary($s, $counts, $s->program_id ? Program::find($s->program_id, ['id', 'program_title']) : null, $facilitator);
        $window = CheckinWindow::for($s);

        return $base + [
            'organization' => $organization ? ['id' => (int) $organization->id, 'name' => $organization->display_name ?: $organization->name] : null,
            'role' => $isFacilitator ? 'facilitator' : 'participant',
            'instructions' => $s->instructions,
            'checkin_method' => $s->checkin_method,
            'completion_rule' => $s->completion_rule,
            'materials' => array_values(array_filter(self::materials($s), fn ($m) => $m['phase'] === 'before' || $s->status === 'completed' || $isFacilitator)),
            'feedback_survey_id' => $s->status === 'completed' && $s->feedback_survey_id ? (int) $s->feedback_survey_id : null,
            'my_attendance' => $mine ? [
                'status' => ApiContract::statusMeta('calendar_attendance', $mine->status),
                'checked_in_at' => $mine->checked_in_at?->toDateTimeString(),
                'method' => $mine->checkin_method,
            ] : null,
            'checkin' => [
                'opens_at' => $window['opens']->toIso8601String(),
                'closes_at' => $window['closes']->toIso8601String(),
                'open_now' => $s->status === 'scheduled' && CheckinWindow::isOpen($s),
                'qr' => in_array($s->checkin_method, ['qr', 'both'], true),
            ],
            'cancel_reason' => $s->status === 'cancelled' ? $s->cancel_reason : null,
        ];
    }

    public static function materials(CalendarSession $s): array
    {
        return SessionMaterial::where('session_id', $s->id)->orderBy('phase')->orderBy('position')->get()->map(fn (SessionMaterial $m) => [
            'id' => (int) $m->id,
            'phase' => $m->phase,
            'kind' => $m->kind,
            'title' => $m->title,
            'url' => $m->url,
            'library_item_id' => $m->library_item_id ? (int) $m->library_item_id : null,
        ])->values()->all();
    }

    public static function participants(CalendarSession $s): array
    {
        $attendees = SessionAttendee::where('session_id', $s->id)->get();

        return SessionParticipant::where('session_id', $s->id)->orderBy('id')->get()->map(function (SessionParticipant $p) use ($s, $attendees) {
            $row = ['type' => $p->kind];
            switch ($p->kind) {
                case 'cohort':
                    $cohort = CohortDirectory::find((int) $s->organization_id, (int) $p->cohort_id);
                    $row += ['id' => (int) $p->cohort_id, 'name' => $cohort?->name, 'people' => $attendees->where('cohort_id', $p->cohort_id)->count()];
                    break;
                case 'round':
                    $round = ProgramRound::find($p->round_id, ['id', 'round_name']);
                    $row += ['id' => (int) $p->round_id, 'name' => $round?->round_name, 'people' => $attendees->where('source', 'round')->count()];
                    break;
                case 'application':
                    $application = \App\Models\Programs\ProgramApplication::find($p->application_id, ['id', 'startup_name']);
                    $row += ['id' => (int) $p->application_id, 'name' => $application?->startup_name];
                    break;
                case 'user':
                    $user = User::find($p->user_id);
                    $row += ['id' => (int) $p->user_id, 'name' => $user ? AttendeeService::nameOf($user) : null];
                    break;
                case 'guest':
                    $row += ['name' => $p->guest_name, 'email' => $p->guest_email];
                    break;
            }

            return $row;
        })->values()->all();
    }

    /** The attendance register. Staff see emails; an external facilitator sees names and statuses only. */
    public static function register(CalendarSession $s, bool $withEmails): array
    {
        return SessionAttendee::where('session_id', $s->id)->orderBy('name')->orderBy('id')->get()->map(fn (SessionAttendee $a) => array_filter([
            'id' => (int) $a->id,
            'user_id' => $a->user_id ? (int) $a->user_id : null,
            'application_id' => $a->application_id ? (int) $a->application_id : null,
            'name' => $a->name,
            'email' => $withEmails ? $a->email : null,
            'guest' => ! $a->user_id,
            'source' => $a->source,
            'cohort_id' => $a->cohort_id ? (int) $a->cohort_id : null,
            'status' => ApiContract::statusMeta('calendar_attendance', $a->status),
            'checked_in_at' => $a->checked_in_at?->toDateTimeString(),
            'method' => $a->checkin_method,
            'marked_at' => $a->marked_at?->toDateTimeString(),
            'note' => $a->note,
        ], fn ($v, $k) => $withEmails || $k !== 'email', ARRAY_FILTER_USE_BOTH))->values()->all();
    }

    public static function countsFrom(Collection $rows): array
    {
        $counts = array_fill_keys(SessionAttendee::STATUSES, 0);
        foreach ($rows as $row) {
            $counts[$row->status] = (int) $row->c;
        }
        $counts['invited'] = array_sum($counts);

        return $counts;
    }
}
