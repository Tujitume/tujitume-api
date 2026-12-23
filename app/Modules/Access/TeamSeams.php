<?php

namespace App\Modules\Access;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Modules\Access\Models\AccessAssignmentTarget;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\Models\OrganizationMemberProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A3: the existing Team page endpoints (list, invite, change role, deactivate, remove) ask here while the access
 * engine is on for the person's organization. Each method returns null (go ahead) or the refusal to send, so the
 * existing controllers keep their own flow and messages; with the engine off every method is a no-op.
 */
final class TeamSeams
{
    /**
     * May the person do this for this organization? Engine on: the engine's answer, and only for their own
     * organization. Engine off: the old rule.
     */
    public static function allows(?User $user, int $organizationId, string $permission, callable $legacy): bool
    {
        if ($user && Features::onFor($user)) {
            return (int) Features::organizationOf($user) === $organizationId && AccessEngine::can($user, $permission);
        }

        return (bool) $legacy();
    }

    /** Removing or deactivating a member: Super Admins are changed only by the owner or a Super Admin; never the last one */
    public static function touchRefusal(User $actor, User $member): ?JsonResponse
    {
        if (! Features::onFor($actor)) {
            return null;
        }
        try {
            $organizationId = (int) Features::organizationOf($actor);
            Safeguards::assertCanTouch($actor, $organizationId, (int) $member->id);
            Safeguards::assertNotLastSuperAdmin($organizationId, (int) $member->id);

            return null;
        } catch (AccessRefused $e) {
            return $e->render();
        }
    }

    /**
     * Changing a member's base role (roles.id): no self-escalation (the actor holds every permission of the new role),
     * Super Admin given or taken only by the owner or a Super Admin, never the last Super Admin.
     */
    public static function baseRoleRefusal(User $actor, User $member, int $roleId): ?JsonResponse
    {
        if (! Features::onFor($actor)) {
            return null;
        }
        try {
            $organizationId = (int) Features::organizationOf($actor);
            Safeguards::assertCanTouch($actor, $organizationId, (int) $member->id);
            $newKey = SystemRoles::forMembershipRole(DB::table('roles')->where('id', $roleId)->value('name'));
            self::assertCanGive($actor, $newKey);

            $current = OrganizationUserRole::where('organization_id', $organizationId)->where('user_id', $member->id)->with('role')->first();
            if (SystemRoles::forMembershipRole($current?->role?->name) === SystemRoles::SUPER_ADMIN && $newKey !== SystemRoles::SUPER_ADMIN) {
                Safeguards::assertNotLastSuperAdmin($organizationId, (int) $member->id);
            }

            return null;
        } catch (AccessRefused $e) {
            return $e->render();
        }
    }

    /**
     * Giving access back (activate a deactivated member, or re-invite them): the same rules as giving their roles
     * again. Super Admin only by the owner or a Super Admin, and no permission the actor does not hold, for the base
     * role and every extra role the person still has.
     */
    public static function restoreRefusal(User $actor, User $member): ?JsonResponse
    {
        if (! Features::onFor($actor)) {
            return null;
        }
        try {
            $organizationId = (int) Features::organizationOf($actor);
            Safeguards::assertCanTouch($actor, $organizationId, (int) $member->id);
            $membership = OrganizationUserRole::where('organization_id', $organizationId)->where('user_id', $member->id)->with('role')->first();
            self::assertCanGive($actor, SystemRoles::forMembershipRole($membership?->role?->name));
            $assignments = AccessRoleAssignment::where('organization_id', $organizationId)->where('user_id', $member->id)
                ->with(['role.permissions', 'targets'])->get();
            foreach ($assignments as $assignment) {
                if ($assignment->role) {
                    Safeguards::assertCanHandleRole($actor, $assignment->role);
                    Safeguards::assertCanGive($actor, $assignment->role->permissionMap(), (string) $assignment->scope_type, $assignment->targetIds());
                }
            }

            return null;
        } catch (AccessRefused $e) {
            return $e->render();
        }
    }

    /** Activated or re-invited after offboarding: the profile stops saying offboarded (the audit log keeps the story) */
    public static function restored(int $organizationId, int $userId): void
    {
        if (! Schema::hasTable('organization_member_profiles')) {
            return;
        }
        OrganizationMemberProfile::where('organization_id', $organizationId)->where('user_id', $userId)->whereNotNull('offboarded_at')
            ->update(['offboarded_at' => null, 'offboarded_by' => null, 'offboard_reason' => null, 'work_transferred_to' => null]);
    }

    /** Inviting someone with a base role (roles.id): the same rules as giving it */
    public static function inviteRefusal(User $actor, int $roleId): ?JsonResponse
    {
        if (! Features::onFor($actor)) {
            return null;
        }
        try {
            self::assertCanGive($actor, SystemRoles::forMembershipRole(DB::table('roles')->where('id', $roleId)->value('name')));

            return null;
        } catch (AccessRefused $e) {
            return $e->render();
        }
    }

    /** After a member's access changed: their open browser signs out (ended) or reloads its permissions */
    public static function changed(User $actor, User $member, bool $ended): void
    {
        if (! Features::onFor($actor)) {
            return;
        }
        $ended ? Revocation::end($member) : Revocation::refresh((int) $member->id);
    }

    /** A member's account was deleted: their extra roles and profile go too (whatever the switch says) */
    public static function forget(int $organizationId, int $userId): void
    {
        if (! Schema::hasTable('access_role_assignments')) {
            return;
        }
        $ids = AccessRoleAssignment::where('organization_id', $organizationId)->where('user_id', $userId)->pluck('id');
        AccessAssignmentTarget::whereIn('assignment_id', $ids)->delete();
        AccessRoleAssignment::whereIn('id', $ids)->delete();
        OrganizationMemberProfile::where('organization_id', $organizationId)->where('user_id', $userId)->delete();
        DB::table('access_versions')->where('user_id', $userId)->delete();
    }

    private static function assertCanGive(User $actor, string $systemKey): void
    {
        $role = AccessRole::whereNull('organization_id')->where('key', $systemKey)->with('permissions')->first();
        if (! $role) {
            return;
        }
        Safeguards::assertCanHandleRole($actor, $role);
        Safeguards::assertCanGive($actor, $role->permissionMap(), 'organization');
    }
}
