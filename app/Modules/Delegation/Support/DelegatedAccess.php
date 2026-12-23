<?php

namespace App\Modules\Delegation\Support;

use App\Models\Auth\User;
use App\Modules\Access\Features;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\Modules;
use App\Modules\Access\SystemRoles;
use App\Modules\Delegation\Models\Delegation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a temporary delegation gives while it works, through the access engine (AccessEngine::addRoleSource):
 * the recipient holds the delegated roles with the delegation's scope, and only while
 *   - the module is on for the organization, the delegation is accepted, started and not ended;
 *   - both people are still active members;
 *   - the delegator still holds each role directly (their own extra role, never one delegated to them, so
 *     delegations never chain) and the delegation's scope stays inside it.
 * Super Admin is never passed on. key() changes whenever that answer could change, so the engine's cache never serves
 * an old copy.
 */
final class DelegatedAccess
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('delegations') && Schema::hasTable('delegation_roles');
    }

    /** @return list<array{role: \App\Modules\Access\Models\AccessRole, scope_type: string, targets: list<int>}> */
    public static function rolesFor(User $user, int $organizationId): array
    {
        if (! Modules::platformOn('delegation') || ! self::ready() || ! Modules::on('delegation', $organizationId)) {
            return [];
        }
        $delegations = Delegation::effective()->where('organization_id', $organizationId)->where('to_user_id', $user->id)
            ->with(['targets', 'roles.role.permissions'])->get();
        if ($delegations->isEmpty()) {
            return [];
        }
        $fromIds = $delegations->pluck('from_user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $active = self::activeMembers($organizationId, $fromIds);
        $held = AccessRoleAssignment::where('organization_id', $organizationId)->whereIn('user_id', $fromIds)->with('targets')->get()
            ->groupBy('user_id');

        $out = [];
        foreach ($delegations as $delegation) {
            $from = (int) $delegation->from_user_id;
            if (! in_array($from, $active, true)) {
                continue;
            }
            $targets = $delegation->targetIds();
            foreach ($delegation->roles as $item) {
                $role = $item->role;
                if (! $role || ($role->is_system && $role->key === SystemRoles::SUPER_ADMIN)) {
                    continue;
                }
                $assignment = ($held[$from] ?? collect())->firstWhere('access_role_id', $role->id);
                if (! $assignment || ! Scope::covers($assignment, (string) $delegation->scope_type, $targets)) {
                    continue; // the delegator no longer holds it there: nothing passes on
                }
                $out[] = ['role' => $role, 'scope_type' => (string) $delegation->scope_type, 'targets' => $targets];
            }
        }

        return $out;
    }

    /**
     * The people holding this role through a working temporary delegation now (Phase 10A: a role switched off or on
     * refreshes them and tells them). Read straight from the tables; empty while the module is off everywhere.
     *
     * @return list<int>
     */
    public static function holdersOf(\App\Modules\Access\Models\AccessRole $role): array
    {
        if (! Modules::platformOn('delegation') || ! self::ready()) {
            return [];
        }
        $now = now();

        return DB::table('delegations as d')->join('delegation_roles as dr', 'dr.delegation_id', '=', 'd.id')
            ->where('dr.access_role_id', $role->id)->where('d.kind', Delegation::TEMPORARY)->where('d.status', Delegation::ACTIVE)
            ->where('d.starts_at', '<=', $now)->where('d.ends_at', '>', $now)
            ->distinct()->pluck('d.to_user_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** Changes whenever rolesFor() could answer differently: the working delegations, their roles, the delegators' access */
    public static function key(User $user): string
    {
        if (! Modules::platformOn('delegation') || ! self::ready()) {
            return '';
        }
        $now = now();
        $rows = DB::table('delegations as d')->leftJoin('delegation_roles as dr', 'dr.delegation_id', '=', 'd.id')
            ->leftJoin('access_roles as r', 'r.id', '=', 'dr.access_role_id')
            ->where('d.to_user_id', $user->id)->where('d.kind', Delegation::TEMPORARY)->where('d.status', Delegation::ACTIVE)
            ->where('d.starts_at', '<=', $now)->where('d.ends_at', '>', $now)
            ->orderBy('d.id')->get(['d.id', 'd.from_user_id', 'd.updated_at', 'r.id as role_id', 'r.updated_at as role_updated_at']);
        if ($rows->isEmpty()) {
            return '0';
        }
        $fromIds = $rows->pluck('from_user_id')->unique()->values()->all();
        $organizationId = Features::organizationOf($user);

        return md5(json_encode([
            $rows,
            $organizationId && Modules::on('delegation', $organizationId),
            DB::table('access_versions')->whereIn('user_id', $fromIds)->orderBy('user_id')->get(['user_id', 'version']),
            DB::table('organization_user_roles')->whereIn('user_id', $fromIds)->orderBy('id')->get(['user_id', 'status', 'role_id', 'updated_at']),
            DB::table('access_role_assignments')->whereIn('user_id', $fromIds)->orderBy('id')->get(['id', 'access_role_id', 'scope_type', 'updated_at']),
        ]));
    }

    /**
     * Who may decide this approver's approval for them right now: the recipient of a working temporary delegation
     * that includes approvals and reaches the program (Approvals' resolver). null: nobody.
     */
    public static function delegateFor(int $approverId, int $organizationId, string $permission, ?int $programId): ?int
    {
        if (! Modules::platformOn('delegation') || ! self::ready() || ! Modules::on('delegation', $organizationId)) {
            return null;
        }
        $candidates = Delegation::effective()->where('organization_id', $organizationId)->where('from_user_id', $approverId)
            ->where('include_approvals', true)->with('targets')->orderByDesc('id')->get();
        foreach ($candidates as $delegation) {
            if (! Scope::reachesProgram((string) $delegation->scope_type, $delegation->targetIds(), $programId)) {
                continue;
            }
            if (self::activeMembers($organizationId, [(int) $delegation->to_user_id]) && self::activeMembers($organizationId, [$approverId])) {
                return (int) $delegation->to_user_id;
            }
        }

        return null;
    }

    /** @return list<int> those of these people who are active members of the organization (the owner counts) */
    public static function activeMembers(int $organizationId, array $userIds): array
    {
        if (! $userIds) {
            return [];
        }
        $owner = (int) DB::table('organizations')->where('id', $organizationId)->value('owner_user_id');
        $active = DB::table('organization_user_roles as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.organization_id', $organizationId)->where('m.status', 'active')->where('u.organization_id', $organizationId)
            ->whereIn('m.user_id', $userIds)->pluck('m.user_id')->map(fn ($id) => (int) $id)->all();
        if ($owner && in_array($owner, array_map('intval', $userIds), true)) {
            $active[] = $owner;
        }

        return array_values(array_unique($active));
    }
}
