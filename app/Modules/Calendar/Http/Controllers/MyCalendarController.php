<?php

namespace App\Modules\Calendar\Http\Controllers;

use App\Models\Auth\User;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Modules;
use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionAttendee;
use App\Modules\Calendar\Services\SessionService;
use App\Modules\Calendar\Support\Ics;
use App\Modules\Calendar\Support\SessionPayload;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The audience side (program.module:calendar,audience): participants see the sessions they are invited to and check
 * in; facilitators (a team member or an external service provider) see the sessions they facilitate and take
 * attendance. Only published sessions of organizations with the module on; anything else is "not found".
 */
class MyCalendarController extends CalendarController
{
    public function __construct(private SessionService $sessions)
    {
    }

    /** GET my/calendar/sessions?role=participant|facilitator&from&to */
    public function index(Request $request)
    {
        $user = $request->user();
        $request->validate(['role' => ['nullable', Rule::in(['participant', 'facilitator'])]]);
        [$from, $to] = $this->range($request, 60);
        $role = $request->query('role');

        $invited = SessionAttendee::where('user_id', $user->id)->select('session_id');
        $sessions = CalendarSession::whereNotNull('published_at')->whereIn('status', ['scheduled', 'completed', 'cancelled'])
            ->where('starts_at', '<=', $to)->where('ends_at', '>=', $from)
            ->where(function ($q) use ($role, $invited, $user) {
                if ($role !== 'facilitator') {
                    $q->orWhereIn('id', $invited);
                }
                if ($role !== 'participant') {
                    $q->orWhere('facilitator_user_id', $user->id);
                }
            })
            ->orderBy('starts_at')->limit(500)->get()
            ->filter(fn (CalendarSession $s) => Modules::on('calendar', (int) $s->organization_id))->values();

        $mine = SessionAttendee::whereIn('session_id', $sessions->pluck('id'))->where('user_id', $user->id)->get()->keyBy('session_id');

        return $this->ok('My sessions.', [
            'items' => $sessions->map(fn (CalendarSession $s) => SessionPayload::forAudience($s, $user, $mine[$s->id] ?? null))->values()->all(),
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
        ]);
    }

    /** GET my/calendar/sessions/{session} */
    public function show(Request $request, $session)
    {
        [$session, $mine] = $this->mine($request, $session);

        return $this->ok('Session.', SessionPayload::forAudience($session, $request->user(), $mine));
    }

    /** GET my/calendar/sessions/{session}/ics */
    public function ics(Request $request, $session)
    {
        [$session] = $this->mine($request, $session);

        return response(Ics::forSession($session, $session->status === 'cancelled' ? Ics::CANCEL : Ics::PUBLISH, $request->user()->email, \App\Modules\Calendar\Services\AttendeeService::nameOf($request->user())), 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.Ics::filename($session).'"',
        ]);
    }

    /** POST my/calendar/check-in {token}: the QR shown at the session */
    public function checkIn(Request $request)
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:120']]);
        [$session, $attendee] = $this->sessions->checkInWithCode($request->user(), $data['token']);

        return $this->ok($attendee->status === 'late' ? 'Checked in (late).' : 'Checked in.', SessionPayload::forAudience($session->fresh(), $request->user(), $attendee->fresh()));
    }

    // ── Facilitators (@assignee: the session's facilitator only) ─────────────────────────────────────────

    /** GET my/calendar/sessions/{session}/attendance */
    public function register(Request $request, $session)
    {
        $session = $this->facilitated($request, $session);

        return $this->ok('Attendance register.', [
            'session' => SessionPayload::forAudience($session, $request->user(), null),
            'items' => SessionPayload::register($session, $this->isTeam($request->user(), $session)),
        ]);
    }

    /** PATCH my/calendar/sessions/{session}/attendance {marks: [...]} */
    public function mark(Request $request, $session)
    {
        $session = $this->facilitated($request, $session);
        $changed = $this->sessions->mark($request->user(), $session, AttendanceController::validateMarks($request));

        return $this->ok('Attendance saved.', ['changed' => $changed, 'items' => SessionPayload::register($session, $this->isTeam($request->user(), $session))]);
    }

    /** GET my/calendar/sessions/{session}/checkin-code: the QR the facilitator shows */
    public function checkinCode(Request $request, $session)
    {
        $session = $this->facilitated($request, $session);

        return $this->ok('Check-in code.', SessionController::codePayload($session));
    }

    /** POST my/calendar/sessions/{session}/complete */
    public function complete(Request $request, $session)
    {
        $session = $this->facilitated($request, $session);

        return $this->ok('Session completed.', SessionPayload::forAudience($this->sessions->complete($request->user(), $session), $request->user(), null));
    }

    /** @return array{0: CalendarSession, 1: ?SessionAttendee} an invited person's or the facilitator's published session */
    private function mine(Request $request, $id): array
    {
        $user = $request->user();
        $session = is_numeric($id) ? CalendarSession::find((int) $id) : null;
        $mine = $session ? SessionAttendee::where('session_id', $session->id)->where('user_id', $user->id)->first() : null;
        $facilitator = $session && (int) $session->facilitator_user_id === (int) $user->id;
        if (! $session || ! $session->published_at || ! ($mine || $facilitator) || ! Modules::on('calendar', (int) $session->organization_id)) {
            throw new AccessRefused('Session not found.', 'not_found', 404);
        }

        return [$session, $mine];
    }

    private function facilitated(Request $request, $id): CalendarSession
    {
        $session = is_numeric($id) ? CalendarSession::find((int) $id) : null;
        if (! $session || ! $session->published_at || (int) $session->facilitator_user_id !== (int) $request->user()->id
            || ! Modules::on('calendar', (int) $session->organization_id)) {
            throw new AccessRefused('Session not found.', 'not_found', 404);
        }

        return $session;
    }

    /** A team facilitator sees emails in the register; an external one sees names and statuses */
    private function isTeam(User $user, CalendarSession $session): bool
    {
        return $session->facilitator_kind === 'team';
    }
}
