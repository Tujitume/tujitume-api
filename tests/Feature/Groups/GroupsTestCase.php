<?php

namespace Tests\Feature\Groups;

use App\Models\Auth\User;
use App\Models\Communication\Notifications;
use App\Models\Organizations\OrganizationAuditLog;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Modules\Access\Events\AccessChanged;
use App\Modules\Cohorts\Events\CohortMembershipChanged;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Models\CohortMember;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Groups\Events\GroupActivity;
use App\Modules\Groups\Models\MessageGroup;
use App\Modules\Groups\Services\GroupService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Access\AccessTestCase;

/**
 * Group messaging switched on for the fixture organization (AccessTestCase: the engine on, its owner, a program, a
 * round, an application by applicantUser, so the applicant is a participant). Live broadcasts and "access changed"
 * pushes are faked and asserted, never sent.
 */
abstract class GroupsTestCase extends AccessTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CohortDirectory::forget();
        $this->moduleOn('groups');
        Event::fake([AccessChanged::class, GroupActivity::class]);
    }

    /** A private group made by the owner (or $by), with these members */
    protected function group(array $attributes = [], array $memberIds = [], ?User $by = null, array $moderatorIds = []): MessageGroup
    {
        return app(GroupService::class)->create($by ?? $this->orgUser, (int) $this->organization->id, $attributes + ['name' => 'Group '.uniqid()], $memberIds, $moderatorIds);
    }

    /** An external Business Coach linked to the organization */
    protected function coach(): User
    {
        $this->reviewerUser->update(['organization_id' => $this->organization->id]);

        return $this->reviewerUser->fresh();
    }

    /** A service provider linked to the organization (an external trainer) */
    protected function trainer(): User
    {
        $user = User::factory()->create(['user_type_id' => 3]);
        DB::table('organization_providers')->insert(['organization_id' => $this->organization->id, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()]);

        return $user;
    }

    /** Another participant: an applicant to the fixture program */
    protected function participant(?Program $program = null): User
    {
        $user = User::factory()->create(['user_type_id' => 1]);
        ProgramApplication::factory()->create([
            'program_id' => ($program ?? $this->program)->id, 'user_id' => $user->id, 'program_owner_id' => $this->orgUser->id,
            'current_round_id' => $this->round->id, 'status' => 'awarded', 'round_status' => 'advanced',
        ]);

        return $user;
    }

    protected function cohort(array $attributes = [], ?Program $program = null): Cohort
    {
        $program ??= $this->program;

        return Cohort::create($attributes + [
            'organization_id' => $program->organizationId(), 'program_id' => $program->id,
            'name' => 'Cohort '.uniqid(), 'status' => 'active', 'created_by' => $this->orgUser->id,
        ]);
    }

    /** The person joins (or leaves) the cohort, and the event the Cohorts module sends is dispatched */
    protected function joinCohort(Cohort $cohort, User $user): CohortMember
    {
        $application = ProgramApplication::where('program_id', $cohort->program_id)->where('user_id', $user->id)->first();
        $member = CohortMember::updateOrCreate(['cohort_id' => $cohort->id, 'application_id' => $application?->id], [
            'organization_id' => $cohort->organization_id, 'program_id' => $cohort->program_id,
            'user_id' => $user->id, 'joined_at' => now(), 'left_at' => null,
        ]);
        event(new CohortMembershipChanged((int) $cohort->organization_id, (int) $cohort->program_id, (int) $cohort->id, (int) $user->id, $application?->id, CohortMembershipChanged::JOINED));

        return $member;
    }

    protected function leaveCohort(Cohort $cohort, User $user, bool $dispatch = true): void
    {
        CohortMember::where('cohort_id', $cohort->id)->where('user_id', $user->id)->update(['left_at' => now(), 'left_reason' => 'Finished']);
        if ($dispatch) {
            event(new CohortMembershipChanged((int) $cohort->organization_id, (int) $cohort->program_id, (int) $cohort->id, (int) $user->id, null, CohortMembershipChanged::LEFT));
        }
    }

    protected function auditRow(string $action): ?OrganizationAuditLog
    {
        return OrganizationAuditLog::where('organization_id', $this->organization->id)->where('action', $action)->orderByDesc('id')->first();
    }

    protected function noticesFor(User $user)
    {
        return Notifications::where('receiver_id', $user->id)->where('type', 'groups')->get();
    }

    protected function say(MessageGroup $group, User $as, array $data)
    {
        return $this->as($as)->postJson("/api/v1/my/groups/{$group->id}/messages", $data);
    }
}
