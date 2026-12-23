<?php

namespace App\Modules\Access\Http\Controllers;

use App\Models\Auth\User;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\Services\RoleService;
use App\Modules\Access\SystemRoles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The organization's roles: the locked system roles and its own custom roles (create from scratch or from a copy of
 * another role, edit with the permission grid, delete when nobody holds it).
 */
class RoleController extends AccessController
{
    public function __construct(private RoleService $roles)
    {
    }

    /** GET access/roles */
    public function index(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'roles.view', 'team.assign');

        $roles = AccessRole::availableTo($organizationId)->with('permissions')->get()
            ->sortBy(fn (AccessRole $r) => $r->is_system ? sprintf('0%02d', array_search($r->key, array_keys(SystemRoles::all()), true)) : '1'.mb_strtolower($r->name))
            ->values();
        $counts = $this->holderCounts($organizationId);

        return $this->ok('Roles.', ['items' => $roles->map(fn (AccessRole $r) => $this->payload($r, $counts[$r->id] ?? 0))->all()]);
    }

    /** GET access/roles/{role}: the role and who holds it */
    public function show(Request $request, $role)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'roles.view');
        $role = $this->find($organizationId, $role);
        $holders = $this->holders($organizationId, $role);
        $fields = app(\App\Modules\Access\Services\ProfileService::class);

        return $this->ok('Role.', $this->payload($role, count($holders)) + [
            'holders' => $holders,
            // Phase 10A: the profile fields the people holding it fill in (a system role's are this organization's)
            'profile_fields' => $fields->fields($organizationId, $role)->map(fn ($f) => $fields->fieldPayload($f))->values()->all(),
        ]);
    }

    /** POST access/roles */
    public function store(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'roles.create');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'permissions' => ['required', 'array', 'max:200'],
            'permissions.*' => ['required', 'string'],
            'based_on_role_id' => ['nullable', 'integer'],
        ]);
        $basedOn = isset($data['based_on_role_id']) ? $this->find($organizationId, $data['based_on_role_id']) : null;

        $role = $this->roles->create($request->user(), $organizationId, $data['name'], $data['description'] ?? null, $data['permissions'], $basedOn);

        return $this->ok('Role created.', $this->payload($role, 0), 201);
    }

    /**
     * POST access/roles/{role}/clone: a custom copy of any role (the way to change a system role, Q-10). Needs
     * roles.duplicate (Phase 10A; held by the same system roles as roles.create).
     */
    public function clone(Request $request, $role)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'roles.duplicate');
        $source = $this->find($organizationId, $role);
        $data = $request->validate(['name' => ['nullable', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:500']]);
        $name = trim((string) ($data['name'] ?? '')) ?: $this->copyName($organizationId, $source->name);

        $copy = $this->roles->create($request->user(), $organizationId, $name, $data['description'] ?? $source->description, $source->permissionMap(), $source);

        return $this->ok('Role copied.', $this->payload($copy, 0), 201);
    }

    /** PATCH access/roles/{role} */
    public function update(Request $request, $role)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'roles.edit');
        $role = $this->find($organizationId, $role);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'permissions' => ['sometimes', 'required', 'array', 'max:200'],
            'permissions.*' => ['required', 'string'],
        ]);

        $role = $this->roles->update($request->user(), $role, $data['name'] ?? null,
            array_key_exists('description', $data) ? (string) ($data['description'] ?? '') : null, $data['permissions'] ?? null);

        return $this->ok('Role updated.', $this->payload($role, count($this->roles->holders($role))));
    }

    /** PATCH access/roles/{role}/status { status: active | inactive } (Phase 10A): switch a custom role off or on */
    public function status(Request $request, $role)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'roles.edit');
        $role = $this->find($organizationId, $role);
        $data = $request->validate(['status' => ['required', 'string', 'in:'.implode(',', AccessRole::STATUSES)]]);

        $role = $this->roles->setStatus($request->user(), $role, $data['status']);

        return $this->ok($role->isActive() ? 'Role activated.' : 'Role deactivated.', $this->payload($role, count($this->roles->holders($role))));
    }

    /** DELETE access/roles/{role} */
    public function destroy(Request $request, $role)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'roles.delete');
        $this->roles->delete($request->user(), $this->find($organizationId, $role));

        return $this->ok('Role deleted.');
    }

    private function find(int $organizationId, $id): AccessRole
    {
        $role = is_numeric($id) ? AccessRole::availableTo($organizationId)->with('permissions')->find((int) $id) : null;
        if (! $role) {
            throw new AccessRefused('Role not found.', 'not_found', 404);
        }

        return $role;
    }

    private function payload(AccessRole $role, int $holders): array
    {
        $permissions = $role->permissionMap();
        ksort($permissions);

        return [
            'id' => (int) $role->id,
            'key' => $role->key,
            'name' => $role->name,
            'description' => $role->description,
            'is_system' => (bool) $role->is_system,
            'locked' => (bool) $role->is_system,
            // Phase 10A: an inactive custom role gives nothing and cannot be given (system roles are always active)
            'status' => $role->statusValue(),
            // Editor, Viewer and Business Coach are base roles (set on the Team page); the rest can be given as extra roles
            // (an inactive role cannot be given until it is switched back on)
            'assignable' => (! $role->is_system || in_array($role->key, [SystemRoles::SUPER_ADMIN, SystemRoles::ADMIN], true)) && $role->isActive(),
            'based_on_role_id' => $role->based_on_role_id ? (int) $role->based_on_role_id : null,
            'permissions' => (object) $permissions,
            'permission_count' => count($permissions),
            'holders_count' => $holders,
            'created_at' => $role->created_at?->toISOString(),
            'updated_at' => $role->updated_at?->toISOString(),
        ];
    }

    /** role id => people holding it (as an extra role, or as their base role for the system roles) */
    private function holderCounts(int $organizationId): array
    {
        $counts = AccessRoleAssignment::where('organization_id', $organizationId)
            ->selectRaw('access_role_id, count(distinct user_id) as c')->groupBy('access_role_id')
            ->pluck('c', 'access_role_id')->map(fn ($c) => (int) $c)->all();

        $systemIds = AccessRole::whereNull('organization_id')->pluck('id', 'key')->all();
        foreach ($this->baseHolders($organizationId) as $key => $userIds) {
            if (isset($systemIds[$key])) {
                $id = $systemIds[$key];
                $extra = AccessRoleAssignment::where('organization_id', $organizationId)->where('access_role_id', $id)->pluck('user_id')->all();
                $counts[$id] = count(array_unique(array_merge($userIds, array_map('intval', $extra))));
            }
        }

        return $counts;
    }

    /** system role key => active members holding it as their base role (the owner counts as a Super Admin) */
    private function baseHolders(int $organizationId): array
    {
        $rows = DB::table('organization_user_roles as m')->leftJoin('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.organization_id', $organizationId)->whereNotIn('m.status', ['revoked', 'declined'])
            ->get(['m.user_id', 'r.name']);
        $byKey = [];
        foreach ($rows as $row) {
            $key = SystemRoles::forMembershipRole($row->name);
            $byKey[$key][] = (int) $row->user_id;
        }
        $owner = (int) DB::table('organizations')->where('id', $organizationId)->value('owner_user_id');
        if ($owner) {
            $byKey[SystemRoles::SUPER_ADMIN][] = $owner;
        }

        return array_map(fn ($ids) => array_values(array_unique($ids)), $byKey);
    }

    /** @return list<array{id:int, name:string, email:?string, as:string, scope_type:string, programs:list<int>, cohorts:list<array>}> */
    private function holders(int $organizationId, AccessRole $role): array
    {
        $out = [];
        $assignments = AccessRoleAssignment::where('organization_id', $organizationId)->where('access_role_id', $role->id)->with(['user', 'targets'])->get();
        foreach ($assignments as $a) {
            if ($a->user) {
                // A role given for cohorts (Cohort Management) lists the cohorts by name instead of programs
                $cohorts = $a->scope_type === 'cohorts'
                    ? \App\Modules\Cohorts\Models\Cohort::withTrashed()->whereIn('id', $a->targetIds())->orderBy('id')->get(['id', 'name'])->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name])->all()
                    : [];
                $out[$a->user_id] = ['id' => (int) $a->user_id, 'name' => self::personName($a->user), 'email' => $a->user->email, 'as' => 'extra', 'scope_type' => $a->scope_type,
                    'programs' => $a->scope_type === 'cohorts' ? [] : $a->targetIds(), 'cohorts' => $cohorts];
            }
        }
        if ($role->is_system) {
            $ids = $this->baseHolders($organizationId)[$role->key] ?? [];
            foreach (User::whereIn('id', $ids)->get() as $user) {
                $out[$user->id] ??= ['id' => (int) $user->id, 'name' => self::personName($user), 'email' => $user->email, 'as' => 'base', 'scope_type' => 'organization', 'programs' => [], 'cohorts' => []];
            }
        }

        return array_values($out);
    }

    private function copyName(int $organizationId, string $name): string
    {
        $base = 'Copy of '.$name;
        $candidate = $base;
        $i = 2;
        while (AccessRole::availableTo($organizationId)->whereRaw('LOWER(name) = ?', [mb_strtolower($candidate)])->exists()) {
            $candidate = $base.' ('.$i++.')';
        }

        return mb_substr($candidate, 0, 120);
    }
}
