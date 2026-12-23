<?php

namespace App\Modules\Cohorts\Support;

use App\Models\Auth\User;
use App\Models\Programs\ProgramApplication;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Models\CohortMember;
use App\Support\ApiContract;

/** The shapes the API answers with (documentation/frontend/api/v1/programs/cohorts/). */
final class CohortPresenter
{
    public static function cohort(Cohort $cohort, User $viewer, bool $withStats = false): array
    {
        $out = [
            'id' => (int) $cohort->id,
            'program' => $cohort->relationLoaded('program') && $cohort->program
                ? ['id' => (int) $cohort->program->id, 'title' => $cohort->program->program_title]
                : ['id' => (int) $cohort->program_id, 'title' => null],
            'name' => $cohort->name,
            'description' => $cohort->description,
            'status' => ApiContract::statusMeta('cohort', $cohort->status),
            'starts_on' => $cohort->starts_on?->format('Y-m-d'),
            'ends_on' => $cohort->ends_on?->format('Y-m-d'),
            // The same dates unformatted, for edit forms (format.dates turns *_on fields into the reader's format)
            'starts_on_value' => $cohort->starts_on?->format('Y-m-d'),
            'ends_on_value' => $cohort->ends_on?->format('Y-m-d'),
            'capacity' => $cohort->capacity !== null ? (int) $cohort->capacity : null,
            'members_count' => (int) ($cohort->active_members_count ?? $cohort->activeMembers()->count()),
            'created_by' => $cohort->created_by ? (int) $cohort->created_by : null,
            'created_at' => $cohort->created_at?->toISOString(),
            'updated_at' => $cohort->updated_at?->toISOString(),
            'can' => CohortAccess::abilities($viewer, $cohort),
        ];
        if ($withStats) {
            $out['stats'] = self::stats($cohort);
        }

        return $out;
    }

    /** Seats, members who left, and where the current members are in the deal room */
    public static function stats(Cohort $cohort): array
    {
        $active = $cohort->activeMembers()->count();
        $left = $cohort->members()->whereNotNull('left_at')->count();
        $byStatus = ProgramApplication::whereIn('id', $cohort->activeMembers()->select('application_id'))
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $setupDone = ProgramApplication::whereIn('id', $cohort->activeMembers()->select('application_id'))
            ->where('funding_setup_status', 'completed')->count();

        return [
            'members' => $active,
            'left' => $left,
            'capacity' => $cohort->capacity !== null ? (int) $cohort->capacity : null,
            'seats_left' => $cohort->capacity !== null ? max(0, (int) $cohort->capacity - $active) : null,
            'by_application_status' => array_map('intval', array_merge(array_fill_keys(CohortAccess::ELIGIBLE, 0), $byStatus->all())),
            'funding_setup_completed' => $setupDone,
        ];
    }

    /** A participant's place in the cohort, with the data to open their deal room workspace */
    public static function member(CohortMember $member): array
    {
        $application = $member->application;
        $person = $member->user;

        return [
            'id' => (int) $member->id,
            'cohort_id' => (int) $member->cohort_id,
            'active' => $member->left_at === null,
            'application' => $application ? [
                'id' => (int) $application->id,
                'business_name' => $application->startup_name,
                'contact_name' => $application->contact_person_name,
                'sector' => $application->sector,
                'status' => ApiContract::statusMeta('program_application', $application->status),
                'funding_setup_status' => ApiContract::statusMeta('funding_setup', $application->funding_setup_status ?: 'not_started'),
            ] : null,
            'participant' => $person ? ['id' => (int) $person->id, 'name' => CohortAccess::personName($person), 'email' => $person->email] : null,
            'joined_at' => $member->joined_at?->toISOString(),
            'left_at' => $member->left_at?->toISOString(),
            'left_reason' => $member->left_reason,
            'added_by' => $member->added_by ? (int) $member->added_by : null,
            'removed_by' => $member->removed_by ? (int) $member->removed_by : null,
            // The deal room workspace (dashboard.programOrg.programDealroomDetail, id = application id) exists once awarded
            'workspace' => [
                'available' => $application !== null && in_array($application->status, CohortAccess::DEAL_ROOM, true),
                'application_id' => $application ? (int) $application->id : null,
            ],
        ];
    }

    /** One export row (flat columns; staff text such as the removal reason included, emails not) */
    public static function exportRow(CohortMember $member): array
    {
        $application = $member->application;

        return [
            'business_name' => $application?->startup_name,
            'participant' => CohortAccess::personName($member->user) ?? $application?->contact_person_name,
            'sector' => $application?->sector,
            'application_status' => $application?->status,
            'funding_setup_status' => $application?->funding_setup_status ?: 'not_started',
            'joined_at' => $member->joined_at?->toISOString(),
            'left_at' => $member->left_at?->toISOString(),
            'left_reason' => $member->left_reason,
        ];
    }
}
