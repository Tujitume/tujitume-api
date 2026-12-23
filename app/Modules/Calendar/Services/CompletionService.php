<?php

namespace App\Modules\Calendar\Services;

use App\Models\Auth\User;
use App\Modules\Calendar\Models\AttendanceRequirement;
use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionAttendee;
use App\Modules\Calendar\Models\SessionParticipant;
use App\Modules\Cohorts\Support\CohortDirectory;

/**
 * Attendance requirement for completion, per cohort member: of the completed sessions that require attendance,
 * invite the cohort and expected this person, how many they attended (each session's completion rule: present or
 * late, or present only), as a percent, against the cohort's requirement, else the program's, else the default (80).
 */
class CompletionService
{
    /** @return array{min_percent: int, source: string} */
    public function requirementFor(int $organizationId, ?int $programId, ?int $cohortId): array
    {
        if ($cohortId) {
            $row = AttendanceRequirement::where('organization_id', $organizationId)->where('cohort_id', $cohortId)->first();
            if ($row) {
                return ['min_percent' => (int) $row->min_percent, 'source' => 'cohort'];
            }
        }
        if ($programId) {
            $row = AttendanceRequirement::where('organization_id', $organizationId)->where('program_id', $programId)->whereNull('cohort_id')->first();
            if ($row) {
                return ['min_percent' => (int) $row->min_percent, 'source' => 'program'];
            }
        }

        return ['min_percent' => (int) config('calendar_module.completion_min_percent', 80), 'source' => 'default'];
    }

    /** The completed sessions that count for this cohort */
    public function requiredSessions(int $cohortId)
    {
        return CalendarSession::where('status', 'completed')->where('attendance_required', true)
            ->whereIn('id', SessionParticipant::where('kind', 'cohort')->where('cohort_id', $cohortId)->select('session_id'))
            ->orderBy('starts_at')->get(['id', 'title', 'starts_at', 'completion_rule', 'organization_id', 'program_id']);
    }

    /**
     * @return array{cohort_id: int, min_percent: int, source: string, sessions_required: int, members: list<array<string,mixed>>}
     */
    public function forCohort(int $organizationId, int $cohortId, ?int $programId): array
    {
        $requirement = $this->requirementFor($organizationId, $programId, $cohortId);
        $sessions = $this->requiredSessions($cohortId)->where('organization_id', $organizationId)->values();
        $rules = $sessions->pluck('completion_rule', 'id');
        $memberIds = CohortDirectory::memberUserIds($cohortId);
        $rows = SessionAttendee::whereIn('session_id', $sessions->pluck('id'))->whereIn('user_id', $memberIds ?: [0])->get()->groupBy('user_id');
        $users = User::whereIn('id', $memberIds ?: [0])->get()->keyBy('id');

        $members = [];
        foreach ($memberIds as $userId) {
            $mine = $rows[$userId] ?? collect();
            $required = $mine->count();
            $attended = $mine->filter(fn (SessionAttendee $a) => $a->attended((string) ($rules[$a->session_id] ?? 'attended')))->count();
            $percent = $required > 0 ? round($attended * 100 / $required, 1) : null;
            $members[] = [
                'user_id' => $userId,
                'name' => isset($users[$userId]) ? AttendeeService::nameOf($users[$userId]) : null,
                'required' => $required,
                'attended' => $attended,
                'excused' => $mine->where('status', 'excused')->count(),
                'percent' => $percent,
                'meets_requirement' => $percent === null ? null : $percent >= $requirement['min_percent'],
            ];
        }

        return [
            'cohort_id' => $cohortId,
            'min_percent' => $requirement['min_percent'],
            'source' => $requirement['source'],
            'sessions_required' => $sessions->count(),
            'members' => $members,
        ];
    }

    public function percentFor(int $userId, int $cohortId): ?float
    {
        $sessions = $this->requiredSessions($cohortId);
        $rows = SessionAttendee::whereIn('session_id', $sessions->pluck('id'))->where('user_id', $userId)->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $rules = $sessions->pluck('completion_rule', 'id');
        $attended = $rows->filter(fn (SessionAttendee $a) => $a->attended((string) ($rules[$a->session_id] ?? 'attended')))->count();

        return round($attended * 100 / $rows->count(), 1);
    }
}
