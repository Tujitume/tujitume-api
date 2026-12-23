<?php

namespace App\Modules\Access\Http\Controllers;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Models\OrganizationMemberProfile;
use App\Modules\Access\Models\OrganizationUnit;
use App\Modules\Access\Services\ProfileService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Organization structure: units (departments, divisions or teams, offices or locations) and each member's profile
 * (their units, job title, staff number, reporting manager), with their last sign-in from the audit log.
 */
class StructureController extends AccessController
{
    // ── Units ──────────────────────────────────────────────────────────────────────────────────────────

    /** GET access/units?kind=department */
    public function units(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'team.view');
        $kind = $request->query('kind');
        if ($kind !== null && ! in_array($kind, OrganizationUnit::KINDS, true)) {
            throw new AccessRefused('Unknown kind.', 'invalid', 422, ['errors' => ['kind' => ['Choose department, division or office.']]]);
        }

        $units = OrganizationUnit::where('organization_id', $organizationId)->when($kind, fn ($q) => $q->where('kind', $kind))
            ->orderBy('kind')->orderBy('name')->get();
        $counts = [];
        foreach (OrganizationUnit::PROFILE_COLUMN as $unitKind => $column) {
            $counts[$unitKind] = OrganizationMemberProfile::where('organization_id', $organizationId)->whereNull('offboarded_at')
                ->whereNotNull($column)->selectRaw("{$column} as unit_id, count(*) as c")->groupBy($column)->pluck('c', 'unit_id')->all();
        }
        $heads = User::whereIn('id', $units->pluck('head_user_id')->filter())->get()->keyBy('id');

        return $this->ok('Units.', ['items' => $units->map(fn (OrganizationUnit $u) => $this->unitPayload($u, (int) ($counts[$u->kind][$u->id] ?? 0), $heads[$u->head_user_id] ?? null))->values()->all()]);
    }

    /** POST access/units */
    public function storeUnit(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'team.edit');
        $data = $request->validate([
            'kind' => ['required', Rule::in(OrganizationUnit::KINDS)],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'head_user_id' => ['nullable', 'integer'],
        ]);
        $this->assertNameFree($organizationId, $data['kind'], $data['name']);
        if (! empty($data['head_user_id'])) {
            $this->assertActiveMember($organizationId, (int) $data['head_user_id'], 'head_user_id');
        }

        $unit = OrganizationUnit::create([
            'organization_id' => $organizationId,
            'kind' => $data['kind'],
            'name' => trim($data['name']),
            'description' => isset($data['description']) ? trim($data['description']) : null,
            'head_user_id' => $data['head_user_id'] ?? null,
            'created_by' => $request->user()->id,
        ]);
        AccessAudit::log($organizationId, $request->user(), 'unit_created', 'unit', (int) $unit->id, $unit->name, [
            'kind' => ['old' => null, 'new' => $unit->kind],
            'name' => ['old' => null, 'new' => $unit->name],
        ]);

        return $this->ok('Saved.', $this->unitPayload($unit, 0, $unit->head_user_id ? User::find($unit->head_user_id) : null), 201);
    }

    /** PATCH access/units/{unit} */
    public function updateUnit(Request $request, $unit)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'team.edit');
        $unit = $this->findUnit($organizationId, $unit);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'head_user_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        if (isset($data['name'])) {
            $this->assertNameFree($organizationId, $unit->kind, $data['name'], (int) $unit->id);
        }
        if (! empty($data['head_user_id'])) {
            $this->assertActiveMember($organizationId, (int) $data['head_user_id'], 'head_user_id');
        }

        $old = $unit->only(['name', 'description', 'head_user_id']);
        $unit->fill(array_intersect_key([
            'name' => isset($data['name']) ? trim($data['name']) : null,
            'description' => array_key_exists('description', $data) ? (trim((string) $data['description']) ?: null) : null,
            'head_user_id' => $data['head_user_id'] ?? null,
        ], $data))->save();
        $changes = AccessAudit::diff($old, $unit->only(['name', 'description', 'head_user_id']));
        if ($changes) {
            AccessAudit::log($organizationId, $request->user(), 'unit_updated', 'unit', (int) $unit->id, $unit->name, $changes);
        }

        return $this->ok('Saved.', $this->unitPayload($unit, $this->memberCount($organizationId, $unit), $unit->head_user_id ? User::find($unit->head_user_id) : null));
    }

    /** DELETE access/units/{unit}: members in it keep their profile, without this unit */
    public function destroyUnit(Request $request, $unit)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'team.edit');
        $unit = $this->findUnit($organizationId, $unit);
        $column = OrganizationUnit::PROFILE_COLUMN[$unit->kind];

        $moved = DB::transaction(function () use ($organizationId, $unit, $column, $request) {
            $moved = OrganizationMemberProfile::where('organization_id', $organizationId)->where($column, $unit->id)->update([$column => null]);
            $unit->delete();
            AccessAudit::log($organizationId, $request->user(), 'unit_deleted', 'unit', (int) $unit->id, $unit->name, [
                'name' => ['old' => $unit->name, 'new' => null],
                'members' => ['old' => $moved, 'new' => 0],
            ]);

            return $moved;
        });

        return $this->ok('Deleted.', ['members_updated' => $moved]);
    }

    // ── Member profile ─────────────────────────────────────────────────────────────────────────────────

    /** GET access/members/{user}/profile */
    public function profile(Request $request, $user)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'team.view');
        $member = $this->member($organizationId, $user);

        return $this->ok('Member profile.', $this->profilePayload($organizationId, $member));
    }

    /**
     * PATCH access/members/{user}/profile: their place in the organization, and (Phase 10A) their biography, expertise
     * and their roles' profile fields. The member is told when someone else changed their profile.
     */
    public function updateProfile(Request $request, $user)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'team.edit');
        $member = $this->member($organizationId, $user);
        $data = $request->validate([
            'department_id' => ['sometimes', 'nullable', 'integer'],
            'division_id' => ['sometimes', 'nullable', 'integer'],
            'office_id' => ['sometimes', 'nullable', 'integer'],
            'job_title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'staff_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'manager_user_id' => ['sometimes', 'nullable', 'integer'],
        ] + ProfileService::rules());
        $profiles = app(ProfileService::class);
        $touchesDetails = array_intersect_key($data, array_flip(['biography', 'expertise', 'fields'])) !== [];
        if ($touchesDetails) {
            $profiles->assertActiveMember($organizationId, $member);
        }

        foreach (OrganizationUnit::PROFILE_COLUMN as $kind => $column) {
            if (! empty($data[$column]) && ! OrganizationUnit::where('organization_id', $organizationId)->where('kind', $kind)->whereKey($data[$column])->exists()) {
                throw new AccessRefused('That '.$kind.' was not found.', 'invalid', 422, ['errors' => [$column => ['Choose one of your organization\'s '.$kind.'s.']]]);
            }
        }
        if (isset($data['staff_number'])) {
            $data['staff_number'] = trim($data['staff_number']) ?: null;
            if ($data['staff_number'] && OrganizationMemberProfile::where('organization_id', $organizationId)->where('staff_number', $data['staff_number'])->where('user_id', '!=', $member->id)->exists()) {
                throw new AccessRefused('Another member has this staff number.', 'invalid', 422, ['errors' => ['staff_number' => ['Another member has this staff number.']]]);
            }
        }
        if (isset($data['job_title'])) {
            $data['job_title'] = trim($data['job_title']) ?: null;
        }
        if (! empty($data['manager_user_id'])) {
            $this->assertManager($organizationId, (int) $member->id, (int) $data['manager_user_id']);
        }

        $changes = DB::transaction(function () use ($organizationId, $member, $data, $profiles, $touchesDetails, $request) {
            $profile = OrganizationMemberProfile::firstOrNew(['organization_id' => $organizationId, 'user_id' => $member->id]);
            $fields = ['department_id', 'division_id', 'office_id', 'job_title', 'staff_number', 'manager_user_id'];
            $old = $profile->exists ? $profile->only($fields) : array_fill_keys($fields, null);
            $structure = array_intersect_key($data, array_flip($fields));
            if ($structure || ! $touchesDetails) {
                $profile->fill($structure)->save(); // as before; a biography-only change adds no structure row
            }
            $changes = AccessAudit::diff($this->labels($old), $this->labels($profile->exists ? $profile->only($fields) : $old));

            return $touchesDetails ? $changes + $profiles->apply($organizationId, $request->user(), $member, $data) : $changes;
        });
        if ($changes) {
            AccessAudit::log($organizationId, $request->user(), 'profile_updated', 'member', (int) $member->id, self::personName($member), $changes);
            $profiles->notifyMember($request->user(), $member);
        }

        return $this->ok('Saved.', $this->profilePayload($organizationId, $member));
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────────────────────

    private function findUnit(int $organizationId, $id): OrganizationUnit
    {
        $unit = is_numeric($id) ? OrganizationUnit::where('organization_id', $organizationId)->find((int) $id) : null;
        if (! $unit) {
            throw new AccessRefused('Not found.', 'not_found', 404);
        }

        return $unit;
    }

    private function assertNameFree(int $organizationId, string $kind, string $name, ?int $exceptId = null): void
    {
        $taken = OrganizationUnit::where('organization_id', $organizationId)->where('kind', $kind)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
        if ($taken) {
            throw new AccessRefused('This name is already used.', 'name_taken', 422, ['errors' => ['name' => ['This name is already used.']]]);
        }
    }

    private function assertActiveMember(int $organizationId, int $userId, string $field): void
    {
        $owner = (int) \App\Models\Organizations\Organization::whereKey($organizationId)->value('owner_user_id') === $userId;
        if (! $owner && ! OrganizationUserRole::where('organization_id', $organizationId)->where('user_id', $userId)->where('status', 'active')->exists()) {
            throw new AccessRefused('Choose an active member of your organization.', 'invalid', 422, ['errors' => [$field => ['Choose an active member of your organization.']]]);
        }
    }

    /** An active member, not the person themselves, and no reporting loop (A reports to B who reports to A) */
    private function assertManager(int $organizationId, int $memberId, int $managerId): void
    {
        if ($managerId === $memberId) {
            throw new AccessRefused('A person cannot report to themselves.', 'invalid', 422, ['errors' => ['manager_user_id' => ['Choose someone else.']]]);
        }
        $this->assertActiveMember($organizationId, $managerId, 'manager_user_id');
        $seen = [$memberId => true];
        $current = $managerId;
        for ($i = 0; $i < 50 && $current; $i++) {
            if (isset($seen[$current])) {
                throw new AccessRefused('This would make a reporting loop.', 'invalid', 422, ['errors' => ['manager_user_id' => ['This would make a reporting loop.']]]);
            }
            $seen[$current] = true;
            $current = (int) OrganizationMemberProfile::where('organization_id', $organizationId)->where('user_id', $current)->value('manager_user_id');
        }
    }

    private function memberCount(int $organizationId, OrganizationUnit $unit): int
    {
        return OrganizationMemberProfile::where('organization_id', $organizationId)->whereNull('offboarded_at')
            ->where(OrganizationUnit::PROFILE_COLUMN[$unit->kind], $unit->id)->count();
    }

    private function unitPayload(OrganizationUnit $unit, int $members, ?User $head): array
    {
        return [
            'id' => (int) $unit->id,
            'kind' => $unit->kind,
            'name' => $unit->name,
            'description' => $unit->description,
            'head' => $head ? ['id' => (int) $head->id, 'name' => self::personName($head)] : null,
            'members_count' => $members,
            'created_at' => $unit->created_at?->toISOString(),
            'updated_at' => $unit->updated_at?->toISOString(),
        ];
    }

    private function profilePayload(int $organizationId, User $member): array
    {
        $profile = OrganizationMemberProfile::where('organization_id', $organizationId)->where('user_id', $member->id)
            ->with(['department', 'division', 'office'])->first();
        $unit = fn ($u) => $u ? ['id' => (int) $u->id, 'name' => $u->name, 'deleted' => $u->trashed()] : null;
        $manager = $profile?->manager_user_id ? User::find($profile->manager_user_id) : null;
        $lastSignIn = DB::table('organization_audit_logs')->where('organization_id', $organizationId)
            ->where('actor_user_id', $member->id)->where('action', 'signed_in')->max('created_at');

        $base = [
            'user_id' => (int) $member->id,
            'department' => $unit($profile?->department),
            'division' => $unit($profile?->division),
            'office' => $unit($profile?->office),
            'job_title' => $profile?->job_title,
            'staff_number' => $profile?->staff_number,
            'manager' => $manager ? ['id' => (int) $manager->id, 'name' => self::personName($manager)] : null,
            'last_sign_in_at' => $lastSignIn ? \Illuminate\Support\Carbon::parse($lastSignIn)->toISOString() : null,
            'offboarded_at' => $profile?->offboarded_at?->toISOString(),
            'offboard_reason' => $profile?->offboard_reason,
        ];

        // Phase 10A: biography, expertise, the fields of the roles they hold, and what is still to complete
        return $base + app(ProfileService::class)->payload($organizationId, $member);
    }

    /** Names instead of ids in the audit entry */
    private function labels(array $values): array
    {
        foreach (['department_id', 'division_id', 'office_id'] as $column) {
            if (array_key_exists($column, $values)) {
                $values[$column] = $values[$column] ? OrganizationUnit::withTrashed()->whereKey($values[$column])->value('name') : null;
            }
        }
        if (array_key_exists('manager_user_id', $values)) {
            $values['manager_user_id'] = $values['manager_user_id'] ? self::personName(User::find($values['manager_user_id'])) : null;
        }

        return $values;
    }
}
