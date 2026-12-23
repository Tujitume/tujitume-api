<?php

namespace App\Modules\Calendar\Http\Controllers;

use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Calendar\Models\AttendanceRequirement;
use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionAttendee;
use App\Modules\Calendar\Models\SessionParticipant;
use App\Modules\Calendar\Services\AttendeeService;
use App\Modules\Calendar\Services\CompletionService;
use App\Modules\Calendar\Services\ReportService;
use App\Modules\Calendar\Services\SessionService;
use App\Modules\Calendar\Support\CalendarAccess;
use App\Modules\Calendar\Support\CoachLimit;
use App\Modules\Calendar\Support\SessionPayload;
use App\Modules\Cohorts\Support\CohortDirectory;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The attendance register, attendance reports and their export, and the attendance requirement for completion. */
class AttendanceController extends CalendarController
{
    public function __construct(private SessionService $sessions)
    {
    }

    /** GET calendar/sessions/{session}/attendance */
    public function register(Request $request, $session)
    {
        $session = $this->session($request, $session, 'calendar.view');
        if (! CoachLimit::leads($request->user(), $session)) {
            CoachLimit::refuse($request->user()); // a Business Coach sees the register of the sessions they lead only
        }

        return $this->ok('Attendance register.', [
            'session' => SessionPayload::detail($session),
            'items' => SessionPayload::register($session, true),
        ]);
    }

    /** PATCH calendar/sessions/{session}/attendance {marks: [{attendee_id, status, note?}]} */
    public function mark(Request $request, $session)
    {
        $session = $this->session($request, $session, 'calendar.edit');
        $marks = self::validateMarks($request);
        $changed = $this->sessions->mark($request->user(), $session, $marks);

        return $this->ok('Attendance saved.', ['changed' => $changed, 'items' => SessionPayload::register($session, true)]);
    }

    public static function validateMarks(Request $request): array
    {
        return $request->validate([
            'marks' => ['required', 'array', 'min:1', 'max:1000'],
            'marks.*.attendee_id' => ['required', 'integer', 'distinct'],
            'marks.*.status' => ['required', Rule::in(SessionAttendee::MARKS)],
            'marks.*.note' => ['nullable', 'string', 'max:500'],
        ])['marks'];
    }

    /** GET calendar/reports/attendance?from&to&program_id&cohort_id */
    public function report(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'calendar.view');
        CoachLimit::refuse($request->user());

        return $this->ok('Attendance report.', app(ReportService::class)->attendance($this->reportQuery($request, $organizationId, 'calendar.view')));
    }

    /** GET calendar/reports/attendance/export: CSV, one row per person per session (audited, Q-06) */
    public function export(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'calendar.export');
        CoachLimit::refuse($request->user(), 'calendar.export');
        $result = app(ReportService::class)->csv($this->reportQuery($request, $organizationId, 'calendar.export'));
        AccessAudit::log($organizationId, $request->user(), 'attendance_exported', 'calendar_session', null, 'Attendance export', [
            'filters' => ['old' => null, 'new' => array_filter($request->only(['from', 'to', 'program_id', 'cohort_id']))],
            'rows' => ['old' => null, 'new' => $result['rows']],
        ]);

        return response($result['csv'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="attendance-'.now()->format('Y-m-d').'.csv"',
        ]);
    }

    /** GET calendar/cohorts/{cohort}/completion: each member's attendance against the requirement */
    public function completion(Request $request, $cohort)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'calendar.view');
        CoachLimit::refuse($request->user());
        $found = CohortDirectory::find($organizationId, $cohort);
        if (! $found) {
            throw new AccessRefused('Cohort not found.', 'not_found', 404);
        }
        $scope = AccessEngine::scopeOf($request->user(), 'calendar.view');
        if (! $scope['all'] && ! in_array((int) $found->program_id, $scope['programs'], true) && ! in_array((int) $found->id, $scope['cohorts'], true)) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => 'calendar.view']);
        }

        return $this->ok('Attendance for completion.', ['cohort' => ['id' => (int) $found->id, 'name' => $found->name, 'program_id' => (int) $found->program_id]]
            + app(CompletionService::class)->forCohort($organizationId, (int) $found->id, (int) $found->program_id));
    }

    /** GET calendar/requirements?program_id&cohort_id */
    public function requirements(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'calendar.view');
        $rows = AttendanceRequirement::where('organization_id', $organizationId)
            ->when($request->query('program_id'), fn ($q, $v) => $q->where('program_id', (int) $v))
            ->when($request->query('cohort_id'), fn ($q, $v) => $q->where('cohort_id', (int) $v))
            ->orderBy('id')->get();

        return $this->ok('Attendance requirements.', [
            'default_min_percent' => (int) config('calendar_module.completion_min_percent', 80),
            'items' => $rows->map(fn (AttendanceRequirement $r) => [
                'id' => (int) $r->id, 'program_id' => $r->program_id ? (int) $r->program_id : null, 'cohort_id' => $r->cohort_id ? (int) $r->cohort_id : null,
                'min_percent' => (int) $r->min_percent, 'updated_at' => $r->updated_at?->toDateTimeString(),
            ])->values()->all(),
        ]);
    }

    /** PUT calendar/requirements {program_id | cohort_id, min_percent (null removes it)} */
    public function saveRequirement(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'calendar.edit');
        $data = $request->validate([
            'program_id' => ['nullable', 'integer', 'required_without:cohort_id'],
            'cohort_id' => ['nullable', 'integer', 'required_without:program_id'],
            'min_percent' => ['present', 'nullable', 'integer', 'min:0', 'max:100'],
        ]);
        $programId = null;
        $cohortId = null;
        if (! empty($data['cohort_id'])) {
            $cohort = CohortDirectory::find($organizationId, $data['cohort_id']);
            if (! $cohort) {
                throw new AccessRefused('This cohort was not found in your organization.', 'invalid', 422, ['errors' => ['cohort_id' => ['This cohort was not found in your organization.']]]);
            }
            $cohortId = (int) $cohort->id;
            $programId = (int) $cohort->program_id;
        } else {
            if (! app(AttendeeService::class)->programInOrganization($data['program_id'], $organizationId)) {
                throw new AccessRefused('This program was not found in your organization.', 'invalid', 422, ['errors' => ['program_id' => ['This program was not found in your organization.']]]);
            }
            $programId = (int) $data['program_id'];
        }
        $scope = AccessEngine::scopeOf($request->user(), 'calendar.edit');
        if (! $scope['all'] && ! in_array($programId, $scope['programs'], true) && ! ($cohortId && in_array($cohortId, $scope['cohorts'], true))) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => 'calendar.edit']);
        }

        $row = AttendanceRequirement::where('organization_id', $organizationId)->where('program_id', $programId)
            ->when($cohortId, fn ($q) => $q->where('cohort_id', $cohortId), fn ($q) => $q->whereNull('cohort_id'))->first();
        $old = $row ? (int) $row->min_percent : null;
        if ($data['min_percent'] === null) {
            $row?->delete();
        } elseif ($row) {
            $row->fill(['min_percent' => (int) $data['min_percent'], 'updated_by' => $request->user()->id])->save();
        } else {
            $row = AttendanceRequirement::create(['organization_id' => $organizationId, 'program_id' => $programId, 'cohort_id' => $cohortId,
                'min_percent' => (int) $data['min_percent'], 'updated_by' => $request->user()->id]);
        }
        AccessAudit::log($organizationId, $request->user(), 'attendance_requirement_changed', 'attendance_requirement', $row ? (int) $row->id : null,
            $cohortId ? 'Cohort '.$cohortId : 'Program '.$programId, ['min_percent' => ['old' => $old, 'new' => $data['min_percent']]]);

        return $this->ok('Attendance requirement saved.', [
            'program_id' => $programId, 'cohort_id' => $cohortId,
            'min_percent' => $data['min_percent'] === null ? null : (int) $data['min_percent'],
        ]);
    }

    private function reportQuery(Request $request, int $organizationId, string $permission)
    {
        $request->validate(['program_id' => ['nullable', 'integer'], 'cohort_id' => ['nullable', 'integer']]);
        [$from, $to] = $this->range($request, 90);
        if (! $request->query('from')) {
            $from = $from->copy()->subDays(90);
        }
        $query = CalendarSession::where('organization_id', $organizationId)->where('starts_at', '>=', $from)->where('starts_at', '<=', $to);
        CalendarAccess::filter($query, $request->user(), $permission);

        return $query
            ->when($request->query('program_id'), fn ($q, $v) => $q->where('program_id', (int) $v))
            ->when($request->query('cohort_id'), fn ($q, $v) => $q->whereIn('id', SessionParticipant::where('kind', 'cohort')->where('cohort_id', (int) $v)->select('session_id')));
    }
}
