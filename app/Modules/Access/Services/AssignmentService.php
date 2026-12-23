<?php

namespace App\Modules\Access\Services;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Modules;
use App\Modules\Access\Models\AccessAssignmentTarget;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\Revocation;
use App\Modules\Access\Safeguards;
use App\Modules\Access\SystemRoles;
use Illuminate\Support\Facades\DB;

/**
 * Extra roles of a member (Q-11): Admin or a custom role, for the whole organization, for some programs, or (Phase 3,
 * while Cohort Management is on) for some cohorts; for a cohorts scope the target ids are cohort ids. The base
 * role (today's team role) is changed on the Team page as before. Every change is checked by the safeguards, raises the
 * member's version, refreshes their open browser and is audited.
 */
class AssignmentService
{
    public function give(User $actor, int $organizationId, User $member, AccessRole $role, string $scopeType, array $programIds = []): AccessRoleAssignment
    {
        // Self and the owner first (a clear "no" for them), then whether the person is on this team at all
        Safeguards::assertCanTouch($actor, $organizationId, (int) $member->id);
        $this->assertMember($organizationId, $member);
        $this->assertRoleOf($organizationId, $role);
        $this->assertActive($role);
        Safeguards::assertCanHandleRole($actor, $role);
        [$scopeType, $programIds] = $this->scope($organizationId, $role, $scopeType, $programIds);
        Safeguards::assertCanGive($actor, $role->permissionMap(), $scopeType, $programIds);

        if (AccessRoleAssignment::where('organization_id', $organizationId)->where('user_id', $member->id)->where('access_role_id', $role->id)->exists()) {
            throw new AccessRefused('This person already holds this role. Change its scope instead.', 'duplicate', 422);
        }

        return DB::transaction(function () use ($actor, $organizationId, $member, $role, $scopeType, $programIds) {
            $assignment = AccessRoleAssignment::create([
                'organization_id' => $organizationId,
                'user_id' => $member->id,
                'access_role_id' => $role->id,
                'scope_type' => $scopeType,
                'assigned_by' => $actor->id,
            ]);
            $this->writeTargets($assignment, $programIds);
            AccessAudit::log($organizationId, $actor, 'role_given', 'member', (int) $member->id, $this->name($member), [
                'role' => ['old' => null, 'new' => $role->name],
                'scope' => ['old' => null, 'new' => $this->scopeLabel($scopeType, $programIds)],
            ]);
            Revocation::refresh((int) $member->id);

            return $assignment->load(['role', 'targets']);
        });
    }

    public function change(User $actor, AccessRoleAssignment $assignment, string $scopeType, array $programIds = []): AccessRoleAssignment
    {
        $organizationId = (int) $assignment->organization_id;
        $role = $assignment->role;
        Safeguards::assertCanTouch($actor, $organizationId, (int) $assignment->user_id);
        Safeguards::assertCanHandleRole($actor, $role);
        [$scopeType, $programIds] = $this->scope($organizationId, $role, $scopeType, $programIds);
        Safeguards::assertCanGive($actor, $role->permissionMap(), $scopeType, $programIds);

        return DB::transaction(function () use ($actor, $assignment, $scopeType, $programIds, $organizationId, $role) {
            $old = $this->scopeLabel((string) $assignment->scope_type, $assignment->targetIds());
            $assignment->update(['scope_type' => $scopeType, 'assigned_by' => $actor->id]);
            $this->writeTargets($assignment, $programIds);
            $assignment->load('targets');
            $new = $this->scopeLabel($scopeType, $programIds);
            if ($old !== $new) {
                AccessAudit::log($organizationId, $actor, 'role_changed', 'member', (int) $assignment->user_id, $this->name($assignment->user), [
                    'role' => ['old' => $role->name, 'new' => $role->name],
                    'scope' => ['old' => $old, 'new' => $new],
                ]);
            }
            Revocation::refresh((int) $assignment->user_id);

            return $assignment->load(['role', 'targets']);
        });
    }

    public function take(User $actor, AccessRoleAssignment $assignment): void
    {
        $organizationId = (int) $assignment->organization_id;
        $role = $assignment->role;
        Safeguards::assertCanTouch($actor, $organizationId, (int) $assignment->user_id);
        Safeguards::assertCanHandleRole($actor, $role);

        DB::transaction(function () use ($actor, $assignment, $organizationId, $role) {
            if ($role->is_system && $role->key === SystemRoles::SUPER_ADMIN) {
                Safeguards::assertNotLastSuperAdmin($organizationId, (int) $assignment->user_id);
            }
            $scope = $this->scopeLabel((string) $assignment->scope_type, $assignment->targetIds());
            $member = $assignment->user;
            $assignment->targets()->delete();
            $assignment->delete();
            AccessAudit::log($organizationId, $actor, 'role_taken', 'member', (int) $assignment->user_id, $this->name($member), [
                'role' => ['old' => $role->name, 'new' => null],
                'scope' => ['old' => $scope, 'new' => null],
            ]);
            Revocation::refresh((int) $assignment->user_id);
        });
    }

    /**
     * Cohort staff (Phase 3): add one cohort to a member's cohorts assignment of this role. Only the new cohort is
     * checked against what the actor holds (the cohorts already there were checked when they were given).
     */
    public function addTarget(User $actor, AccessRoleAssignment $assignment, int $cohortId): AccessRoleAssignment
    {
        $organizationId = (int) $assignment->organization_id;
        $role = $assignment->role;
        Safeguards::assertCanTouch($actor, $organizationId, (int) $assignment->user_id);
        Safeguards::assertCanHandleRole($actor, $role);
        if ($assignment->scope_type !== 'cohorts') {
            throw new AccessRefused('This person already holds this role for the organization or for programs. Change it on the Team page.', 'duplicate', 422);
        }
        $this->assertActive($role);
        [, $ids] = $this->scope($organizationId, $role, 'cohorts', [$cohortId]);
        Safeguards::assertCanGive($actor, $role->permissionMap(), 'cohorts', $ids);
        $old = $assignment->targetIds();
        if (in_array($cohortId, $old, true)) {
            throw new AccessRefused('This person already holds this role for this cohort.', 'duplicate', 422);
        }

        return DB::transaction(function () use ($actor, $assignment, $cohortId, $old, $organizationId, $role) {
            AccessAssignmentTarget::create(['assignment_id' => $assignment->id, 'target_type' => 'cohort', 'target_id' => $cohortId]);
            $assignment->update(['assigned_by' => $actor->id]);
            $assignment->load('targets');
            AccessAudit::log($organizationId, $actor, 'role_changed', 'member', (int) $assignment->user_id, $this->name($assignment->user), [
                'role' => ['old' => $role->name, 'new' => $role->name],
                'scope' => ['old' => $this->scopeLabel('cohorts', $old), 'new' => $this->scopeLabel('cohorts', $assignment->targetIds())],
            ]);
            Revocation::refresh((int) $assignment->user_id);

            return $assignment->load(['role', 'targets']);
        });
    }

    /** Cohort staff (Phase 3): take one cohort from a cohorts assignment; the last one takes the role */
    public function removeTarget(User $actor, AccessRoleAssignment $assignment, int $cohortId): void
    {
        $organizationId = (int) $assignment->organization_id;
        $role = $assignment->role;
        Safeguards::assertCanTouch($actor, $organizationId, (int) $assignment->user_id);
        Safeguards::assertCanHandleRole($actor, $role);
        $old = $assignment->targetIds();
        if ($assignment->scope_type !== 'cohorts' || ! in_array($cohortId, $old, true)) {
            throw new AccessRefused('This person does not hold this role for this cohort.', 'not_found', 404);
        }
        if ($old === [$cohortId]) {
            $this->take($actor, $assignment);

            return;
        }

        DB::transaction(function () use ($actor, $assignment, $cohortId, $old, $organizationId, $role) {
            $assignment->targets()->where('target_type', 'cohort')->where('target_id', $cohortId)->delete();
            $assignment->load('targets');
            AccessAudit::log($organizationId, $actor, 'role_changed', 'member', (int) $assignment->user_id, $this->name($assignment->user), [
                'role' => ['old' => $role->name, 'new' => $role->name],
                'scope' => ['old' => $this->scopeLabel('cohorts', $old), 'new' => $this->scopeLabel('cohorts', $assignment->targetIds())],
            ]);
            Revocation::refresh((int) $assignment->user_id);
        });
    }

    /**
     * A cohort was deleted (Phase 3): every role given for it stops reaching it (the last cohort of an assignment takes
     * the role). Part of deleting the cohort, so it runs inside that transaction; audited per member.
     *
     * @return list<int> the members whose access changed
     */
    public function dropCohort(User $actor, int $organizationId, int $cohortId): array
    {
        $assignments = AccessRoleAssignment::where('organization_id', $organizationId)->where('scope_type', 'cohorts')
            ->whereHas('targets', fn ($q) => $q->where('target_type', 'cohort')->where('target_id', $cohortId))
            ->with(['role', 'targets', 'user'])->get();
        $touched = [];
        foreach ($assignments as $assignment) {
            $old = $assignment->targetIds();
            $assignment->targets()->where('target_type', 'cohort')->where('target_id', $cohortId)->delete();
            $assignment->load('targets');
            $left = $assignment->targetIds();
            $roleName = $assignment->role?->name;
            if ($left === []) {
                $assignment->delete();
            }
            AccessAudit::log($organizationId, $actor, $left === [] ? 'role_taken' : 'role_changed', 'member', (int) $assignment->user_id, $this->name($assignment->user), [
                'role' => ['old' => $roleName, 'new' => $left === [] ? null : $roleName],
                'scope' => ['old' => $this->scopeLabel('cohorts', $old), 'new' => $left === [] ? null : $this->scopeLabel('cohorts', $left)],
            ]);
            $touched[] = (int) $assignment->user_id;
        }
        foreach (array_unique($touched) as $userId) {
            Revocation::refresh($userId);
        }

        return array_values(array_unique($touched));
    }

    /** Only team members whose membership has not ended can be given roles (the owner already holds everything) */
    private function assertMember(int $organizationId, User $member): void
    {
        $membership = OrganizationUserRole::where('organization_id', $organizationId)->where('user_id', $member->id)->first();
        if (! $membership || (int) $member->organization_id !== $organizationId) {
            throw new AccessRefused('Team member not found in your organization.', 'not_found', 404);
        }
        if (in_array($membership->status, ['revoked', 'declined'], true)) {
            throw new AccessRefused("This person's access has ended. Activate them first.", 'member_ended', 422);
        }
    }

    private function assertRoleOf(int $organizationId, AccessRole $role): void
    {
        if ($role->organization_id !== null && (int) $role->organization_id !== $organizationId) {
            throw new AccessRefused('Role not found.', 'not_found', 404);
        }
        if ($role->is_system && $role->legacy_role !== null && $role->key !== SystemRoles::SUPER_ADMIN) {
            // Editor, Viewer and Business Coach are base roles: change the base role on the Team page instead
            throw new AccessRefused('This is a base role. Change the person\'s base role on the Team page instead.', 'base_role', 422);
        }
    }

    /** Phase 10A: a switched-off role gives nothing, so nobody is newly given it (people who hold it keep it) */
    private function assertActive(AccessRole $role): void
    {
        if (! $role->isActive()) {
            throw new AccessRefused('This role is inactive. Activate it on the Roles page first.', 'role_inactive', 422, ['errors' => ['role_id' => ['This role is inactive.']]]);
        }
    }

    /** @return array{0:string,1:list<int>} */
    private function scope(int $organizationId, AccessRole $role, string $scopeType, array $programIds): array
    {
        if ($scopeType === 'cohorts' && ! Modules::on('cohorts', $organizationId)) {
            throw new AccessRefused('Cohort Management is not switched on for this organization. Choose the organization or programs.', 'invalid', 422, ['errors' => ['scope_type' => ['Choose the organization or programs.']]]);
        }
        if (! in_array($scopeType, ['organization', 'programs', 'cohorts'], true)) {
            throw new AccessRefused('Choose the organization, programs or cohorts.', 'invalid', 422, ['errors' => ['scope_type' => ['Choose the organization, programs or cohorts.']]]);
        }
        if ($role->is_system && $scopeType !== 'organization') {
            throw new AccessRefused('System roles apply to the whole organization.', 'invalid', 422, ['errors' => ['scope_type' => ['System roles apply to the whole organization.']]]);
        }
        $programIds = array_values(array_unique(array_map('intval', $programIds)));
        if ($scopeType === 'programs') {
            if (! $programIds) {
                throw new AccessRefused('Choose at least one program.', 'invalid', 422, ['errors' => ['program_ids' => ['Choose at least one program.']]]);
            }
            Safeguards::assertProgramsOf($organizationId, $programIds);
        } elseif ($scopeType === 'cohorts') {
            if (! $programIds) {
                throw new AccessRefused('Choose at least one cohort.', 'invalid', 422, ['errors' => ['cohort_ids' => ['Choose at least one cohort.']]]);
            }
            Safeguards::assertCohortsOf($organizationId, $programIds);
        } else {
            $programIds = [];
        }

        return [$scopeType, $programIds];
    }

    private function writeTargets(AccessRoleAssignment $assignment, array $programIds): void
    {
        $assignment->targets()->delete();
        $type = $assignment->scope_type === 'cohorts' ? 'cohort' : 'program';
        foreach ($programIds as $id) {
            AccessAssignmentTarget::create(['assignment_id' => $assignment->id, 'target_type' => $type, 'target_id' => $id]);
        }
    }

    public function scopeLabel(string $scopeType, array $programIds): string
    {
        if ($scopeType === 'cohorts') {
            $names = \App\Modules\Cohorts\Models\Cohort::withTrashed()->whereIn('id', $programIds)->orderBy('id')->pluck('name')->all();

            return 'cohorts: '.implode(', ', $names);
        }
        if ($scopeType !== 'programs') {
            return 'organization';
        }
        $titles = Program::whereIn('id', $programIds)->orderBy('id')->pluck('program_title')->all();

        return 'programs: '.implode(', ', $titles);
    }

    private function name(?User $user): string
    {
        if (! $user) {
            return '';
        }

        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->display_name ?: (string) $user->email);
    }
}
