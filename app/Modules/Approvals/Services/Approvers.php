<?php

namespace App\Modules\Approvals\Services;

use App\Models\Auth\User;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\Anchors;
use App\Modules\Access\Catalog;
use App\Modules\Access\Features;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\SystemRoles;
use App\Modules\Approvals\Models\ApprovalRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Who may decide: active team members (the owner, or a membership that is active) who hold the approved permission's
 * module view on the subject (funding.view for funding.pay, its scope checked on the record), and, for a step given
 * to a role, still hold that role. The owner counts as a Super Admin. Asked when a step starts and again at decision time.
 */
final class Approvers
{
    /** The organization's owner, or a member whose membership is active (an invitee who has not accepted is not) */
    public static function isMember(int $organizationId, int $userId): bool
    {
        if (self::ownerOf($organizationId) === $userId) {
            return true;
        }

        return DB::table('organization_user_roles')->where('organization_id', $organizationId)->where('user_id', $userId)
            ->where('status', 'active')->exists()
            && (int) DB::table('users')->where('id', $userId)->value('organization_id') === $organizationId;
    }

    public static function ownerOf(int $organizationId): int
    {
        return (int) DB::table('organizations')->where('id', $organizationId)->value('owner_user_id');
    }

    /** Holds the module's view of the permission, on this subject when it can be placed */
    public static function canSee(User $user, string $permission, ?Model $subject): bool
    {
        $view = Catalog::moduleOf($permission).'.view';
        $needed = Catalog::exists($view) ? $view : $permission;
        if ($subject !== null && Anchors::organizationOf($subject)) {
            return AccessEngine::can($user, $needed, $subject);
        }

        return AccessEngine::holds($user, $needed);
    }

    /** May this person decide on this request at all (any step)? */
    public static function eligible(?User $user, ApprovalRequest $request, ?Model $subject): bool
    {
        if (! $user || Features::organizationOf($user) !== (int) $request->organization_id) {
            return false;
        }
        if (! self::isMember((int) $request->organization_id, (int) $user->id)) {
            return false;
        }

        return self::canSee($user, (string) $request->permission, $subject);
    }

    /** Does the person hold this access role (base role or extra role) in the organization? The owner holds Super Admin. */
    public static function holdsRole(User $user, int $organizationId, int $roleId): bool
    {
        if (Features::organizationOf($user) !== $organizationId) {
            return false;
        }
        $role = AccessRole::availableTo($organizationId)->find($roleId);
        if (! $role) {
            return false;
        }
        $held = AccessEngine::entitlements($user);
        if ($held['__owner'] ?? false) {
            return $role->is_system && $role->key === SystemRoles::SUPER_ADMIN;
        }
        $key = $role->is_system ? $role->key : 'custom:'.$role->id;

        return ($held['__roles'][$key] ?? false) === true;
    }

    /** @return list<int> the active members holding the role */
    public static function holdersOf(int $organizationId, int $roleId): array
    {
        $role = AccessRole::availableTo($organizationId)->find($roleId);
        if (! $role) {
            return [];
        }
        $ids = AccessRoleAssignment::where('organization_id', $organizationId)->where('access_role_id', $role->id)
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        if ($role->is_system) {
            $rows = DB::table('organization_user_roles as m')->leftJoin('roles as r', 'r.id', '=', 'm.role_id')
                ->where('m.organization_id', $organizationId)->where('m.status', 'active')->get(['m.user_id', 'r.name']);
            foreach ($rows as $row) {
                if (SystemRoles::forMembershipRole($row->name) === $role->key) {
                    $ids[] = (int) $row->user_id;
                }
            }
            if ($role->key === SystemRoles::SUPER_ADMIN && ($owner = self::ownerOf($organizationId))) {
                $ids[] = $owner;
            }
        }

        $out = [];
        foreach (array_unique($ids) as $id) {
            $user = User::find($id);
            if ($user && self::isMember($organizationId, $id) && self::holdsRole($user, $organizationId, (int) $role->id)) {
                $out[] = $id;
            }
        }
        sort($out);

        return $out;
    }

    /**
     * The people a step asks, before delegates: [user id => [source, via role id]]. The submitter is left out when
     * self-approval is off; everyone must be eligible.
     *
     * @return array<int, array{source:string, via_role_id:?int}>
     */
    public static function forStep(ApprovalRequest $request, array $step, ?Model $subject, bool $preventSelf): array
    {
        $organizationId = (int) $request->organization_id;
        $out = [];
        foreach ((array) ($step['approver_role_ids'] ?? []) as $roleId) {
            foreach (self::holdersOf($organizationId, (int) $roleId) as $userId) {
                $out[$userId] ??= ['source' => 'role', 'via_role_id' => (int) $roleId];
            }
        }
        foreach ((array) ($step['approver_user_ids'] ?? []) as $userId) {
            $out[(int) $userId] ??= ['source' => 'person', 'via_role_id' => null];
        }

        return self::keepEligible($out, $request, $subject, $preventSelf);
    }

    /** The escalation target of a step: a person or a role's holders */
    public static function escalationTargets(ApprovalRequest $request, array $step, ?Model $subject, bool $preventSelf): array
    {
        $out = [];
        if (! empty($step['escalate_to_user_id'])) {
            $out[(int) $step['escalate_to_user_id']] = ['source' => 'escalation', 'via_role_id' => null];
        }
        if (! empty($step['escalate_to_role_id'])) {
            foreach (self::holdersOf((int) $request->organization_id, (int) $step['escalate_to_role_id']) as $userId) {
                $out[$userId] ??= ['source' => 'escalation', 'via_role_id' => null];
            }
        }

        return self::keepEligible($out, $request, $subject, $preventSelf);
    }

    private static function keepEligible(array $people, ApprovalRequest $request, ?Model $subject, bool $preventSelf): array
    {
        $out = [];
        foreach ($people as $userId => $why) {
            if ($preventSelf && (int) $userId === (int) $request->submitted_by) {
                continue;
            }
            if (self::eligible(User::find($userId), $request, $subject)) {
                $out[(int) $userId] = $why;
            }
        }
        ksort($out);

        return $out;
    }
}
