<?php

namespace App\Modules\Commercial\Support;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\OrgFlag;
use App\Service\Organization\OrganizationPermission;
use Illuminate\Support\Collection;

/**
 * Tenant scoping for organization endpoints. The account administrator (Q-CONTROLDEFAULT) is the organization owner
 * or an active super_admin member (role 10001) — the same rule the existing subscription screens use.
 */
class OrgAccess
{
    public static function organizationId(?User $user): ?int
    {
        if (! $user || (int) $user->user_type_id !== 4 || ! $user->organization_id) return null;
        if (OrganizationPermission::roleOf($user) === 'none') return null;

        return (int) $user->organization_id;
    }

    public static function isAccountAdmin(?User $user): bool
    {
        return $user && self::organizationId($user) !== null
            // Access engine on (A3): billing.pay
            && \App\Modules\Access\Access::decide($user, 'billing.pay', fn () => OrganizationPermission::isAdmin($user));
    }

    /** @return Collection<int,User> */
    public static function accountAdmins(int $organizationId): Collection
    {
        $org = Organization::find($organizationId);
        if (! $org) return collect();
        $ids = collect([$org->owner_user_id]);
        $ids = $ids->merge(\App\Models\Auth\OrganizationUserRole::where('organization_id', $organizationId)->where('role_id', 10001)->where('status', 'active')->pluck('user_id'));

        return User::whereIn('id', $ids->filter()->unique())->get();
    }

    /** The contract that governs usage now: active first, else the newest suspended one. */
    public static function contractFor(?int $organizationId): ?Contract
    {
        if (! $organizationId) return null;

        return Contract::where('organization_id', $organizationId)->whereIn('status', ['active', 'suspended'])
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")->orderByDesc('id')->first();
    }

    /** off | warn | enforce for this organization (per-org override, else global). */
    public static function enforcement(?int $organizationId): string
    {
        $mode = $organizationId ? OrgFlag::where('organization_id', $organizationId)->value('enforcement') : null;
        $mode = $mode ?: (string) config('commercial.enforcement', 'off');

        return in_array($mode, ['off', 'warn', 'enforce'], true) ? $mode : 'off';
    }

    public static function isInternal(?int $organizationId): bool
    {
        if (! $organizationId) return false;
        if (OrgFlag::where('organization_id', $organizationId)->value('is_internal')) return true;

        return (bool) Organization::whereKey($organizationId)->value('is_trial');
    }
}
