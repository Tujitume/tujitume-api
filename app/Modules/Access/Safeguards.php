<?php

namespace App\Modules\Access;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\Programs\Program;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleAssignment;
use Illuminate\Support\Facades\DB;

/**
 * The guide's safeguards, in one place (PHASE1_DESIGN.md section 6):
 *   - the last Super Admin cannot be removed (counted inside a locked transaction);
 *   - no self-escalation: nobody changes their own roles, and you give only what you hold, as wide or wider;
 *   - only the owner and Super Admins give or take Super Admin, or change anything about someone who holds it;
 *   - the owner is never changed here.
 * Each check throws AccessRefused with a plain message.
 */
final class Safeguards
{
    /** Is the person a Super Admin of the organization: the owner, an active Super Admin member, or given the role? */
    public static function holdsSuperAdmin(int $organizationId, int $userId): bool
    {
        if ((int) Organization::whereKey($organizationId)->value('owner_user_id') === $userId) {
            return true;
        }

        return in_array($userId, self::superAdminMemberIds($organizationId), true);
    }

    /** Active members who are Super Admins by their base role or by the system role given as an extra role */
    public static function superAdminMemberIds(int $organizationId, bool $lock = false): array
    {
        $memberships = DB::table('organization_user_roles as m')
            ->leftJoin('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.organization_id', $organizationId)->where('m.status', 'active');
        if ($lock) {
            $memberships->lockForUpdate();
        }
        $rows = $memberships->get(['m.user_id', 'r.name']);
        $active = $rows->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $byBase = $rows->filter(fn ($r) => in_array(str_replace('-', '_', strtolower((string) $r->name)), ['super_admin', 'superadmin', 'admin'], true))
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        $superAdminRole = AccessRole::whereNull('organization_id')->where('key', SystemRoles::SUPER_ADMIN)->value('id');
        $byExtra = $superAdminRole ? AccessRoleAssignment::where('organization_id', $organizationId)->where('access_role_id', $superAdminRole)
            ->whereIn('user_id', $active)->pluck('user_id')->map(fn ($id) => (int) $id)->all() : [];

        return array_values(array_unique(array_merge($byBase, $byExtra)));
    }

    /**
     * Refuse when taking Super Admin power from this person would leave the organization with none. Call it inside the
     * transaction that makes the change: the membership rows are locked, so two people demoting each other at the
     * same moment cannot both succeed.
     */
    public static function assertNotLastSuperAdmin(int $organizationId, int $userId): void
    {
        $ownerId = (int) Organization::whereKey($organizationId)->lockForUpdate()->value('owner_user_id');
        $holders = self::superAdminMemberIds($organizationId, lock: true);
        if ($ownerId) {
            $holders[] = $ownerId;
        }
        $remaining = array_diff(array_unique($holders), [$userId]);
        if (in_array($userId, $holders, true) && count($remaining) === 0) {
            throw new AccessRefused('This is the last Super Admin of the organization. Make someone else a Super Admin first.', 'last_super_admin', 422);
        }
    }

    /**
     * May the actor change this member's access at all? Not themselves, never the owner, and someone who holds Super
     * Admin only by the owner or another Super Admin.
     */
    public static function assertCanTouch(User $actor, int $organizationId, int $memberId): void
    {
        if ((int) $actor->id === $memberId) {
            throw new AccessRefused('You cannot change your own access. Ask another Super Admin.', 'self_change', 422);
        }
        if ((int) Organization::whereKey($organizationId)->value('owner_user_id') === $memberId) {
            throw new AccessRefused("The organization owner's access cannot be changed.", 'owner', 422);
        }
        if (self::holdsSuperAdmin($organizationId, $memberId) && ! AccessEngine::isSuperAdmin($actor)) {
            throw new AccessRefused('Only the owner or a Super Admin can change a Super Admin.', 'super_admin_protected', 403);
        }
    }

    /** Giving or taking the Super Admin role itself: the owner and Super Admins only */
    public static function assertCanHandleRole(User $actor, AccessRole $role): void
    {
        if ($role->is_system && in_array($role->key, SystemRoles::PROTECTED, true) && ! AccessEngine::isSuperAdmin($actor)) {
            throw new AccessRefused('Only the owner or a Super Admin can give or take the Super Admin role.', 'super_admin_protected', 403);
        }
    }

    /**
     * No self-escalation: the actor must hold every permission of the role as wide as it would be given: across the
     * organization for an organization assignment, over each of the programs for a programs assignment, or over each
     * of the cohorts (that cohort, or its program) for a cohorts assignment (Phase 3; $programIds then holds cohort ids).
     *
     * @param  array<string,string>  $permissions  permission => scope
     */
    public static function assertCanGive(User $actor, array $permissions, string $scopeType, array $programIds = []): void
    {
        $held = AccessEngine::entitlements($actor);
        if ($held['__owner'] ?? false) {
            return;
        }
        $missing = [];
        foreach ($permissions as $permission => $scope) {
            $g = $held[$permission] ?? null;
            $wide = $g && $g['organization'];
            if (! $wide && $g && $scope === Catalog::SCOPE_ASSIGNMENT && $scopeType === 'programs' && $programIds) {
                $wide = count(array_diff($programIds, $g['programs'])) === 0;
            }
            if (! $wide && $g && $scope === Catalog::SCOPE_ASSIGNMENT && $scopeType === 'cohorts' && $programIds) {
                $wide = self::reachesCohorts($actor, $g, $programIds);
            }
            if (! $wide && $g && in_array($scope, [Catalog::SCOPE_ASSIGNED, Catalog::SCOPE_OWN], true)) {
                $wide = $g['organization'] || $g[$scope === Catalog::SCOPE_ASSIGNED ? 'assigned' : 'own'];
            }
            if (! $wide) {
                $missing[] = $permission;
            }
        }
        if ($missing) {
            sort($missing);
            throw new AccessRefused('You can only give permissions you hold yourself. Missing: '.implode(', ', array_slice($missing, 0, 8)).(count($missing) > 8 ? '…' : '').'.', 'self_escalation', 403, ['missing' => $missing]);
        }
    }

    /** Each cohort is one the giver's permission reaches, or sits in one of its programs (while Cohort Management is on) */
    private static function reachesCohorts(User $actor, array $g, array $cohortIds): bool
    {
        if (! Modules::on('cohorts', Features::organizationOf($actor))) {
            return false;
        }
        $programOf = \App\Modules\Cohorts\Models\Cohort::whereIn('id', $cohortIds)->pluck('program_id', 'id');
        foreach ($cohortIds as $id) {
            if (! in_array((int) $id, array_map('intval', $g['cohorts']), true)
                && ! in_array((int) ($programOf[$id] ?? 0), array_map('intval', $g['programs']), true)) {
                return false;
            }
        }

        return true;
    }

    /** Every cohort id must be a cohort of this organization (not deleted) */
    public static function assertCohortsOf(int $organizationId, array $cohortIds): void
    {
        $found = \App\Modules\Cohorts\Models\Cohort::where('organization_id', $organizationId)->whereIn('id', $cohortIds)->count();
        if ($found !== count(array_unique($cohortIds))) {
            throw new AccessRefused('One of the cohorts was not found.', 'not_found', 422);
        }
    }

    /** Every program id must be a program of this organization */
    public static function assertProgramsOf(int $organizationId, array $programIds): void
    {
        foreach (Program::whereIn('id', $programIds)->get() as $program) {
            if ($program->organizationId() !== $organizationId) {
                throw new AccessRefused('One of the programs was not found.', 'not_found', 422);
            }
        }
        if (Program::whereIn('id', $programIds)->count() !== count(array_unique($programIds))) {
            throw new AccessRefused('One of the programs was not found.', 'not_found', 422);
        }
    }
}
