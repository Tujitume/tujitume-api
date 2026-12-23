<?php

namespace App\Modules\Access;

use App\Models\Auth\User;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\Models\OrganizationMemberProfile;
use App\Modules\Access\Models\OrganizationUnit;
use Illuminate\Support\Facades\DB;

/**
 * The Team list's new fields while the access engine is on (new fields only, under `access`): department, division,
 * office, job title, staff number, manager, last sign-in (from the audit log), extra roles and offboarding.
 */
final class TeamExtras
{
    /**
     * @param  list<array>  $rows  TeamMemberList::payload rows (each has 'id', the member's user id)
     * @return list<array>
     */
    public static function enrich(int $organizationId, array $rows): array
    {
        $ids = array_values(array_filter(array_map(fn ($r) => (int) ($r['id'] ?? 0), $rows)));
        if (! $ids) {
            return $rows;
        }

        $profiles = OrganizationMemberProfile::where('organization_id', $organizationId)->whereIn('user_id', $ids)->get()->keyBy('user_id');
        $unitIds = $profiles->flatMap(fn ($p) => [$p->department_id, $p->division_id, $p->office_id])->filter()->unique()->all();
        $units = $unitIds ? OrganizationUnit::withTrashed()->whereIn('id', $unitIds)->get()->keyBy('id') : collect();
        $managerIds = $profiles->pluck('manager_user_id')->filter()->unique()->all();
        $managers = $managerIds ? User::whereIn('id', $managerIds)->get(['id', 'first_name', 'last_name', 'display_name', 'email'])->keyBy('id') : collect();
        $signIns = DB::table('organization_audit_logs')->where('organization_id', $organizationId)->where('action', 'signed_in')
            ->whereIn('actor_user_id', $ids)->groupBy('actor_user_id')->selectRaw('actor_user_id, max(created_at) as at')->pluck('at', 'actor_user_id');
        $assignments = AccessRoleAssignment::where('organization_id', $organizationId)->whereIn('user_id', $ids)->with('role')->get()->groupBy('user_id');
        // Phase 10A: a short line of the biography, the first expertise tags and how many required fields are empty
        $summaries = app(\App\Modules\Access\Services\ProfileService::class)->summaries($organizationId, $ids);

        $unit = fn ($id) => $id && isset($units[$id]) ? ['id' => (int) $id, 'name' => $units[$id]->name] : null;

        foreach ($rows as &$row) {
            $id = (int) ($row['id'] ?? 0);
            $profile = $profiles[$id] ?? null;
            $manager = $profile?->manager_user_id ? ($managers[$profile->manager_user_id] ?? null) : null;
            $row['access'] = [
                'department' => $unit($profile?->department_id),
                'division' => $unit($profile?->division_id),
                'office' => $unit($profile?->office_id),
                'job_title' => $profile?->job_title,
                'staff_number' => $profile?->staff_number,
                'manager' => $manager ? ['id' => (int) $manager->id, 'name' => trim(($manager->first_name ?? '').' '.($manager->last_name ?? '')) ?: ($manager->display_name ?: $manager->email)] : null,
                'last_sign_in_at' => isset($signIns[$id]) ? \Illuminate\Support\Carbon::parse($signIns[$id])->toISOString() : null,
                'offboarded_at' => $profile?->offboarded_at?->toISOString(),
                'extra_roles' => ($assignments[$id] ?? collect())->filter(fn ($a) => $a->role && ! $a->role->trashed())
                    ->map(fn ($a) => ['assignment_id' => (int) $a->id, 'role_id' => (int) $a->role->id, 'name' => $a->role->name, 'scope_type' => $a->scope_type, 'status' => $a->role->statusValue()])->values()->all(),
                'profile' => $summaries[$id] ?? ['biography' => null, 'expertise' => [], 'to_complete' => 0],
            ];
        }
        unset($row);

        return $rows;
    }
}
