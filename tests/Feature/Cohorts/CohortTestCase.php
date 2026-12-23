<?php

namespace Tests\Feature\Cohorts;

use App\Models\Auth\User;
use App\Models\Organizations\OrganizationAuditLog;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Modules\Access\Events\AccessChanged;
use App\Modules\Cohorts\Events\CohortMembershipChanged;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Support\CohortDirectory;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Access\AccessTestCase;

/**
 * Cohort Management switched on for the fixture organization (AccessTestCase: the engine on, its owner, a program, a
 * round, an application). The fixture application is awarded (it is in the deal room), so it may join a cohort.
 * Membership events and "access changed" pushes are faked and asserted.
 */
abstract class CohortTestCase extends AccessTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CohortDirectory::forget();
        $this->moduleOn('cohorts');
        Event::fake([AccessChanged::class, CohortMembershipChanged::class]);
        $this->application->update(['status' => 'awarded']);
    }

    /** A cohort of the fixture program (or another), made directly */
    protected function cohort(array $attributes = [], ?Program $program = null): Cohort
    {
        $program ??= $this->program;

        return Cohort::create($attributes + [
            'organization_id' => $program->organizationId(),
            'program_id' => $program->id,
            'name' => 'Cohort '.uniqid(),
            'status' => 'active',
            'created_by' => $this->orgUser->id,
        ]);
    }

    /** Another application of the program with its own applicant account */
    protected function applicationWith(string $status = 'awarded', ?Program $program = null, ?User $applicant = null): ProgramApplication
    {
        $program ??= $this->program;
        $applicant ??= User::factory()->create(['user_type_id' => 1]);

        return ProgramApplication::factory()->create([
            'program_id' => $program->id, 'user_id' => $applicant->id, 'program_owner_id' => $program->user_id,
            'current_round_id' => $this->round->id, 'status' => $status, 'round_status' => 'advanced',
        ]);
    }

    protected function addVia(Cohort $cohort, array $applicationIds)
    {
        return $this->postJson("/api/v1/cohorts/{$cohort->id}/members", ['application_ids' => $applicationIds]);
    }

    /** The newest audit entry of this action in the fixture organization */
    protected function auditRow(string $action): ?OrganizationAuditLog
    {
        return OrganizationAuditLog::where('organization_id', $this->organization->id)->where('action', $action)->orderByDesc('id')->first();
    }
}
