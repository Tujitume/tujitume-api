<?php

namespace App\Modules\Calendar\Http\Controllers;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\Organizations\OrganizationProvider;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Calendar\Contracts\CalendarSync;
use App\Modules\Calendar\Contracts\LibraryLookup;
use App\Modules\Calendar\Contracts\SurveyLookup;
use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionAttendee;
use App\Modules\Calendar\Models\SessionMaterial;
use App\Modules\Calendar\Models\SessionParticipant;
use App\Modules\Calendar\Services\AttendeeService;
use App\Modules\Calendar\Services\ConflictFinder;
use App\Modules\Calendar\Services\SessionService;
use App\Modules\Calendar\Support\ActivityTypes;
use App\Modules\Calendar\Support\CalendarAccess;
use App\Modules\Calendar\Support\CoachLimit;
use App\Modules\Calendar\Support\CheckinToken;
use App\Modules\Calendar\Support\CheckinWindow;
use App\Modules\Calendar\Support\Ics;
use App\Modules\Calendar\Support\SessionPayload;
use App\Service\Notification\RecipientUrl;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Sessions on the organization's calendar: lists, the editor, life cycle, invitations, calendar files, QR code. */
class SessionController extends CalendarController
{
    public function __construct(private SessionService $sessions)
    {
    }

    /** GET calendar/options: the choices the editor shows */
    public function options(Request $request)
    {
        $this->organizationId($request);
        $this->need($request, 'calendar.view');

        return $this->ok('Calendar options.', [
            'round_activity_types' => ActivityTypes::ROUND,
            'session_types' => ActivityTypes::SESSION,
            'formats' => CalendarSession::FORMATS,
            'statuses' => CalendarSession::STATUSES,
            'checkin_methods' => CalendarSession::CHECKIN_METHODS,
            'completion_rules' => CalendarSession::COMPLETION_RULES,
            'attendance_statuses' => SessionAttendee::STATUSES,
            'participant_types' => SessionParticipant::KINDS,
            'material_kinds' => SessionMaterial::KINDS,
            'default_reminders' => array_values((array) config('calendar_module.default_reminders', [1440, 60])),
            'checkin_window' => (array) config('calendar_module.checkin', []),
            'completion_min_percent' => (int) config('calendar_module.completion_min_percent', 80),
            'max_attendees' => (int) config('calendar_module.max_attendees', 1000),
            // A Business Coach without another calendar role: their own sessions only, no reports or exports (CoachLimit)
            'own_sessions_only' => CoachLimit::applies($request->user()),
            'integrations' => [
                'google_sync' => (bool) config('calendar_module.google_sync') && app(CalendarSync::class)->enabled(),
                'library' => app(LibraryLookup::class)->available($this->organizationId($request)),
                'surveys' => app(SurveyLookup::class)->available($this->organizationId($request)),
            ],
        ]);
    }

    /** GET calendar/facilitators?search=: active team members (and the owner) and the organization's linked providers */
    public function facilitators(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'calendar.view');
        CoachLimit::refuse($request->user());
        $search = strtolower(trim((string) $request->query('search', '')));

        $team = OrganizationUserRole::where('organization_id', $organizationId)->where('status', 'active')->pluck('user_id')
            ->push(Organization::whereKey($organizationId)->value('owner_user_id'))->filter()->unique();
        $providers = OrganizationProvider::available() ? OrganizationProvider::where('organization_id', $organizationId)->pluck('user_id')->filter()->unique() : collect();
        // Active trainers (the Trainers module, Phase 5, when installed): internal ones are on the team already
        $directory = 'App\\Modules\\Trainers\\Support\\TrainerDirectory';
        if (class_exists($directory)) {
            try {
                $providers = $providers->merge(collect($directory::trainersOf($organizationId))->pluck('user_id'))->filter()->unique();
            } catch (\Throwable) {
                // the trainers tables may still be waiting for their migration
            }
        }
        $people = User::whereIn('id', $team->merge($providers)->unique()->values())->get();

        $items = $people->map(fn (User $u) => [
            'id' => (int) $u->id,
            'name' => AttendeeService::nameOf($u),
            'email' => $u->email,
            'kind' => $team->contains($u->id) ? 'team' : 'provider',
        ])->filter(fn ($p) => $search === '' || str_contains(strtolower($p['name'].' '.$p['email']), $search))
            ->sortBy('name')->values()->all();

        return $this->ok('Facilitators.', ['items' => $items]);
    }

    /**
     * GET calendar/sessions: the organization's calendar; program or cohort calendar with program_id / cohort_id.
     * ?from&to (days in the reader's zone), program_id, cohort_id, round_id, status, type, facilitator_id, search
     */
    public function index(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'calendar.view');
        [$from, $to] = $this->range($request);
        $request->validate([
            'program_id' => ['nullable', 'integer'], 'cohort_id' => ['nullable', 'integer'], 'round_id' => ['nullable', 'integer'],
            'facilitator_id' => ['nullable', 'integer'], 'status' => ['nullable', Rule::in(CalendarSession::STATUSES)],
            'type' => ['nullable', Rule::in(ActivityTypes::SESSION)], 'search' => ['nullable', 'string', 'max:100'],
        ]);

        $query = $this->filtered($request, $organizationId)
            ->where('starts_at', '<=', $to)->where('ends_at', '>=', $from)
            ->orderBy('starts_at')->limit(1000);
        $sessions = $query->get();

        return $this->ok('Sessions.', [
            'items' => SessionPayload::list($sessions),
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
        ]);
    }

    /** GET calendar/upcoming?days=14: the dashboard (today, this week, the next sessions, sessions waiting for attendance) */
    public function upcoming(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'calendar.view');
        $days = max(1, min(90, (int) $request->query('days', 14)));
        $now = now()->utc();
        $zone = \App\Support\ProgramSchedule::forUser($request->user());

        $base = fn () => $this->filtered($request, $organizationId);
        $next = $base()->where('status', 'scheduled')->where('ends_at', '>=', $now)->where('starts_at', '<=', $now->copy()->addDays($days))
            ->orderBy('starts_at')->limit(10)->get();
        $waiting = $base()->where('status', 'scheduled')->where('starts_at', '<', $now)->orderByDesc('starts_at')->limit(10)->get();

        return $this->ok('Upcoming sessions.', [
            'today' => $base()->where('status', 'scheduled')->whereBetween('starts_at', [now($zone)->startOfDay()->utc(), now($zone)->endOfDay()->utc()])->count(),
            'this_week' => $base()->where('status', 'scheduled')->whereBetween('starts_at', [$now, $now->copy()->addDays(7)])->count(),
            'drafts' => $base()->where('status', 'draft')->count(),
            'needs_attendance' => $base()->where('status', 'scheduled')->where('starts_at', '<', $now)->count(),
            'next' => SessionPayload::list($next),
            'waiting_for_attendance' => SessionPayload::list($waiting),
        ]);
    }

    /** POST calendar/sessions/conflicts: the editor's live warnings, without saving */
    public function conflicts(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'calendar.create', 'calendar.edit');
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'], 'start_time' => ['required', 'date_format:H:i'],
            'duration_minutes' => ['required', 'integer', 'min:5', 'max:1440'], 'timezone' => ['required', 'string', 'timezone'],
            'format' => ['nullable', Rule::in(CalendarSession::FORMATS)], 'venue_name' => ['nullable', 'string', 'max:200'],
            'facilitator_user_id' => ['nullable', 'integer'], 'cohort_ids' => ['nullable', 'array', 'max:100'], 'cohort_ids.*' => ['integer'],
            'session_id' => ['nullable', 'integer'],
        ]);
        $startsAt = Carbon::createFromFormat('Y-m-d H:i', $data['date'].' '.$data['start_time'], $data['timezone']);
        $ignore = ! empty($data['session_id']) ? (int) CalendarAccess::find($organizationId, $data['session_id'])->id : null;
        $conflicts = app(ConflictFinder::class)->find($organizationId, [
            'starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addMinutes((int) $data['duration_minutes']),
            'facilitator_user_id' => $data['facilitator_user_id'] ?? null, 'format' => $data['format'] ?? 'physical',
            'venue_name' => $data['venue_name'] ?? null, 'cohort_ids' => $data['cohort_ids'] ?? [],
        ], $ignore);

        return $this->ok($conflicts ? 'This time clashes with other sessions.' : 'No clashes.', ['conflicts' => $conflicts]);
    }

    /** POST calendar/sessions */
    public function store(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'calendar.create');
        $data = $request->validate(SessionService::rules(false));
        if (! empty($data['participants']) || ! empty($data['facilitator_user_id'])) {
            $this->need($request, 'calendar.assign');
        }
        if (! empty($data['publish'])) {
            $this->need($request, 'calendar.publish');
        }
        $this->assertProgramScope($request, $data['program_id'] ?? null, 'calendar.create');

        $session = $this->sessions->create($request->user(), $organizationId, $data);

        return $this->ok('Session saved.', SessionPayload::detail($session), 201);
    }

    /** GET calendar/sessions/{session} */
    public function show(Request $request, $session)
    {
        $session = $this->session($request, $session, 'calendar.view');
        $payload = SessionPayload::detail($session);
        // A Business Coach invited to the session sees it like an invitee: not who else is invited
        if (CoachLimit::applies($request->user()) && ! CoachLimit::leads($request->user(), $session)) {
            $payload['participants'] = [];
        }

        return $this->ok('Session.', $payload + ['register_visible' => ! CoachLimit::applies($request->user()) || CoachLimit::leads($request->user(), $session)]);
    }

    /** PATCH calendar/sessions/{session} */
    public function update(Request $request, $session)
    {
        $session = $this->session($request, $session, 'calendar.edit');
        $data = $request->validate(SessionService::rules(true));
        if (array_key_exists('participants', $data) || array_key_exists('facilitator_user_id', $data)) {
            CalendarAccess::need($request->user(), 'calendar.assign', $session);
        }
        if (array_key_exists('program_id', $data) && $data['program_id']) {
            $this->assertProgramScope($request, $data['program_id'], 'calendar.edit');
        }

        return $this->ok('Session saved.', SessionPayload::detail($this->sessions->update($request->user(), $session, $data)));
    }

    /** DELETE calendar/sessions/{session}: a draft or a cancelled session */
    public function destroy(Request $request, $session)
    {
        $session = $this->session($request, $session, 'calendar.delete');
        $this->sessions->delete($request->user(), $session);

        return $this->ok('Session deleted.', ['id' => (int) $session->id]);
    }

    /** POST calendar/sessions/{session}/publish: invitations go out (.ics by email, in-app notices) */
    public function publish(Request $request, $session)
    {
        $session = $this->session($request, $session, 'calendar.publish');

        return $this->ok('Session published. Invitations are on their way.', SessionPayload::detail($this->sessions->publish($request->user(), $session)));
    }

    /** POST calendar/sessions/{session}/reschedule {date, start_time, duration_minutes?, timezone?, reason?, override_conflicts?, override_reason?} */
    public function reschedule(Request $request, $session)
    {
        $session = $this->session($request, $session, 'calendar.edit');
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'], 'start_time' => ['required', 'date_format:H:i'],
            'duration_minutes' => ['nullable', 'integer', 'min:5', 'max:1440'], 'timezone' => ['nullable', 'string', 'timezone'],
            'reason' => ['nullable', 'string', 'max:500'], 'override_conflicts' => ['sometimes', 'boolean'], 'override_reason' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->ok('Session rescheduled. Everyone has been told.', SessionPayload::detail($this->sessions->reschedule($request->user(), $session, array_filter($data, fn ($v) => $v !== null))));
    }

    /** POST calendar/sessions/{session}/cancel {reason} */
    public function cancel(Request $request, $session)
    {
        $session = $this->session($request, $session, 'calendar.edit');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return $this->ok('Session cancelled. Everyone has been told.', SessionPayload::detail($this->sessions->cancel($request->user(), $session, $data['reason'])));
    }

    /** POST calendar/sessions/{session}/complete */
    public function complete(Request $request, $session)
    {
        $session = $this->session($request, $session, 'calendar.edit');

        return $this->ok('Session completed.', SessionPayload::detail($this->sessions->complete($request->user(), $session)));
    }

    /** PUT calendar/sessions/{session}/participants {participants: [...]} */
    public function participants(Request $request, $session)
    {
        $session = $this->session($request, $session, 'calendar.assign');
        $rules = array_intersect_key(SessionService::rules(false), array_flip(['participants.*.type', 'participants.*.id', 'participants.*.name', 'participants.*.email', 'override_conflicts', 'override_reason']));
        $data = $request->validate(['participants' => ['present', 'array', 'max:200']] + $rules);

        return $this->ok('Participants saved.', SessionPayload::detail($this->sessions->update($request->user(), $session, $data)));
    }

    /** POST calendar/sessions/{session}/invitations {attendee_ids?}: send the invitation again */
    public function invitations(Request $request, $session)
    {
        $session = $this->session($request, $session, 'calendar.invite');
        $data = $request->validate(['attendee_ids' => ['nullable', 'array', 'max:1000'], 'attendee_ids.*' => ['integer']]);
        $count = $this->sessions->resendInvitations($request->user(), $session, $data['attendee_ids'] ?? null);

        return $this->ok('Invitations sent.', ['recipients' => $count]);
    }

    /** GET calendar/sessions/{session}/ics: the calendar file */
    public function ics(Request $request, $session)
    {
        $session = $this->session($request, $session, 'calendar.view');

        return response(Ics::forSession($session, $session->status === 'cancelled' ? Ics::CANCEL : Ics::PUBLISH), 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.Ics::filename($session).'"',
        ]);
    }

    /** GET calendar/sessions/{session}/checkin-code: the QR to show at the session (never logged) */
    public function checkinCode(Request $request, $session)
    {
        $session = $this->session($request, $session, 'calendar.edit');

        return $this->ok('Check-in code.', self::codePayload($session));
    }

    /** POST calendar/sessions/{session}/checkin-code/rotate: every old QR stops working */
    public function rotateCode(Request $request, $session)
    {
        $session = $this->session($request, $session, 'calendar.edit');

        return $this->ok('New check-in code.', self::codePayload($this->sessions->rotateCheckinCode($request->user(), $session)));
    }

    public static function codePayload(CalendarSession $session): array
    {
        if (! in_array($session->checkin_method, ['qr', 'both'], true)) {
            throw new AccessRefused('This session takes attendance by hand.', 'manual_only', 422);
        }
        $token = CheckinToken::forSession($session);
        $window = CheckinWindow::for($session);

        return [
            'token' => $token,
            'url' => RecipientUrl::main().'/calendar/check-in/'.$token,
            'opens_at' => $window['opens']->toIso8601String(),
            'closes_at' => $window['closes']->toIso8601String(),
            'open_now' => $session->status === 'scheduled' && CheckinWindow::isOpen($session),
        ];
    }

    /** Sessions of the organization the person's calendar.view reaches, with the list filters */
    private function filtered(Request $request, int $organizationId)
    {
        $query = CalendarSession::where('organization_id', $organizationId);
        CalendarAccess::filter($query, $request->user(), 'calendar.view');

        return $query
            ->when($request->query('program_id'), fn ($q, $v) => $q->where('program_id', (int) $v))
            ->when($request->query('round_id'), fn ($q, $v) => $q->where('round_id', (int) $v))
            ->when($request->query('cohort_id'), fn ($q, $v) => $q->whereIn('id', SessionParticipant::where('kind', 'cohort')->where('cohort_id', (int) $v)->select('session_id')))
            ->when($request->query('facilitator_id'), fn ($q, $v) => $q->where('facilitator_user_id', (int) $v))
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($request->query('type'), fn ($q, $v) => $q->where('activity_type', $v))
            ->when(trim((string) $request->query('search', '')), fn ($q, $v) => $q->where(fn ($w) => $w->where('title', 'like', '%'.addcslashes($v, '%_\\').'%')
                ->orWhere('venue_name', 'like', '%'.addcslashes($v, '%_\\').'%')));
    }

    /** A role given for some programs creates sessions only in them (an organization-wide session needs organization scope) */
    private function assertProgramScope(Request $request, $programId, string $permission): void
    {
        $scope = AccessEngine::scopeOf($request->user(), $permission);
        if ($scope['all'] || $scope['own'] || $scope['cohorts']) {
            return; // "own": they reach what they create; cohorts: the session reaches them through the cohorts it invites
        }
        if (! $programId || ! in_array((int) $programId, $scope['programs'], true)) {
            throw new AccessRefused('You can add sessions only to the programs your role covers.', 'forbidden', 403, ['permission' => $permission]);
        }
    }
}
