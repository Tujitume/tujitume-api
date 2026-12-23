<?php

namespace App\Modules\Cohorts\Services;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Catalog;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\Safeguards;
use App\Modules\Access\Services\AssignmentService;
use App\Modules\Cohorts\Jobs\SendCohortNotices;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Support\CohortAccess;
use Illuminate\Support\Collection;

/**
 * Cohort staff: a team member given one of the organization's custom roles for a cohort, through the access engine's
 * cohort scope (an assignment with scope "cohorts"). Every engine safeguard applies: nobody changes their own access,
 * the owner and Super Admins are protected, and nobody gives a permission they do not hold for that cohort.
 */
class CohortStaffService
{
    public function __construct(private AssignmentService $assignments)
    {
    }

    /** @return Collection<int, AccessRoleAssignment> the assignments that reach this cohort by name */
    public function of(Cohort $cohort): Collection
    {
        return AccessRoleAssignment::where('organization_id', $cohort->organization_id)->where('scope_type', 'cohorts')
            ->whereHas('targets', fn ($q) => $q->where('target_type', 'cohort')->where('target_id', $cohort->id))
            ->with(['role', 'user', 'targets'])->orderBy('id')->get();
    }

    public function give(User $actor, Cohort $cohort, User $member, AccessRole $role): AccessRoleAssignment
    {
        if ($cohort->status === 'archived') {
            throw new AccessRefused('This cohort is archived.', 'cohort_archived', 422);
        }
        if ($role->is_system) {
            throw new AccessRefused('System roles apply to the whole organization. Choose one of your custom roles.', 'system_role', 422,
                ['errors' => ['role_id' => ['Choose one of your custom roles.']]]);
        }
        $existing = AccessRoleAssignment::where('organization_id', $cohort->organization_id)->where('user_id', $member->id)
            ->where('access_role_id', $role->id)->with(['role.permissions', 'targets', 'user'])->first();
        $assignment = $existing
            ? $this->assignments->addTarget($actor, $existing, (int) $cohort->id)
            : $this->assignments->give($actor, (int) $cohort->organization_id, $member, $role, 'cohorts', [(int) $cohort->id]);

        SendCohortNotices::dispatch([SendCohortNotices::staff((int) $member->id, (int) $actor->id, (string) CohortAccess::personName($actor), $role->name, $cohort->loadMissing('program'))]);

        return $assignment;
    }

    public function take(User $actor, Cohort $cohort, AccessRoleAssignment $assignment): void
    {
        $this->assignments->removeTarget($actor, $assignment, (int) $cohort->id);
    }

    /**
     * What the Add staff form offers: the organization's active team members (not the owner, who holds everything,
     * nor the person asking, who cannot change their own access) and its custom roles, each saying whether the person
     * asking may give it for this cohort.
     */
    public function options(User $actor, Cohort $cohort): array
    {
        $organizationId = (int) $cohort->organization_id;
        $ownerId = (int) Organization::whereKey($organizationId)->value('owner_user_id');
        $memberships = OrganizationUserRole::where('organization_id', $organizationId)->where('status', 'active')
            ->whereNotIn('user_id', array_filter([$ownerId, (int) $actor->id]))->with('user')->get();
        $members = $memberships->filter(fn ($m) => $m->user && (int) $m->user->organization_id === $organizationId)
            ->map(fn ($m) => ['id' => (int) $m->user->id, 'name' => CohortAccess::personName($m->user), 'email' => $m->user->email])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        $roles = AccessRole::where('organization_id', $organizationId)->where('is_system', false)->with('permissions')->orderBy('name')->get()
            ->map(function (AccessRole $role) use ($actor, $cohort) {
                $map = $role->permissionMap();
                $reaches = collect($map)->contains(fn ($scope, $permission) => $scope === Catalog::SCOPE_ASSIGNMENT
                    && in_array(Catalog::moduleOf($permission), Catalog::PROGRAM_MODULES, true));
                try {
                    Safeguards::assertCanGive($actor, $map, 'cohorts', [(int) $cohort->id]);
                    $allowed = true;
                } catch (AccessRefused) {
                    $allowed = false;
                }

                return ['id' => (int) $role->id, 'name' => $role->name, 'description' => $role->description, 'permissions' => count($map),
                    'reaches_cohort' => $reaches, 'can_give' => $allowed];
            })->values()->all();

        return ['members' => $members, 'roles' => $roles];
    }

    public static function payload(AccessRoleAssignment $a): array
    {
        return [
            'id' => (int) $a->id,
            'user' => $a->user ? ['id' => (int) $a->user->id, 'name' => CohortAccess::personName($a->user), 'email' => $a->user->email] : null,
            'role' => $a->role ? ['id' => (int) $a->role->id, 'name' => $a->role->name, 'deleted' => $a->role->trashed()] : null,
            'cohort_ids' => $a->targetIds(),
            'assigned_by' => $a->assigned_by ? (int) $a->assigned_by : null,
            'updated_at' => $a->updated_at?->toISOString(),
        ];
    }
}
