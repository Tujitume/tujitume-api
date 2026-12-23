<?php

namespace App\Modules\Access\Http\Controllers;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Programs\Program;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\Services\AssignmentService;
use App\Modules\Access\SystemRoles;
use Illuminate\Http\Request;

/**
 * A member's roles: their base role (today's team role, changed on the Team page as before) and the extra roles they
 * hold, each for the whole organization or for some programs (Q-11).
 */
class MemberRoleController extends AccessController
{
    public function __construct(private AssignmentService $assignments)
    {
    }

    /** GET access/members/{user}/roles */
    public function index(Request $request, $user)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'team.view');
        $member = $this->member($organizationId, $user);

        $ownerId = (int) \App\Models\Organizations\Organization::whereKey($organizationId)->value('owner_user_id');
        $membership = OrganizationUserRole::where('organization_id', $organizationId)->where('user_id', $member->id)->with('role')->first();
        $ended = $membership && in_array($membership->status, ['revoked', 'declined'], true);
        $baseKey = (int) $member->id === $ownerId ? 'owner' : ($ended ? 'none' : SystemRoles::forMembershipRole($membership?->role?->name));
        $baseRole = in_array($baseKey, ['owner', 'none'], true) ? null : AccessRole::whereNull('organization_id')->where('key', $baseKey)->first();

        $assignments = AccessRoleAssignment::where('organization_id', $organizationId)->where('user_id', $member->id)
            ->with(['role', 'targets'])->orderBy('id')->get();

        return $this->ok('Member roles.', [
            'member' => ['id' => (int) $member->id, 'name' => self::personName($member), 'email' => $member->email, 'status' => $membership?->status ?? 'active'],
            'base_role' => ['key' => $baseKey, 'id' => $baseRole?->id ? (int) $baseRole->id : null, 'name' => $baseRole?->name ?? ($baseKey === 'owner' ? 'Owner' : null)],
            'roles' => $assignments->map(fn (AccessRoleAssignment $a) => $this->payload($a))->values()->all(),
            'permissions' => (object) AccessEngine::forBrowser($member),
        ]);
    }

    /** POST access/members/{user}/roles */
    public function store(Request $request, $user)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'team.assign');
        $member = $this->member($organizationId, $user);
        $data = $this->validated($request, true);
        $role = AccessRole::availableTo($organizationId)->with('permissions')->find($data['role_id']);
        if (! $role) {
            throw new AccessRefused('Role not found.', 'not_found', 404);
        }

        $assignment = $this->assignments->give($request->user(), $organizationId, $member, $role, $data['scope_type'], $this->targets($data));

        return $this->ok('Role given.', $this->payload($assignment), 201);
    }

    /** PATCH access/members/{user}/roles/{assignment}: change where the role reaches */
    public function update(Request $request, $user, $assignment)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'team.assign');
        $member = $this->member($organizationId, $user);
        $assignment = $this->find($organizationId, (int) $member->id, $assignment);
        $data = $this->validated($request, false);

        $assignment = $this->assignments->change($request->user(), $assignment, $data['scope_type'], $this->targets($data));

        return $this->ok('Role updated.', $this->payload($assignment));
    }

    /** DELETE access/members/{user}/roles/{assignment} */
    public function destroy(Request $request, $user, $assignment)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'team.assign');
        $member = $this->member($organizationId, $user);
        $this->assignments->take($request->user(), $this->find($organizationId, (int) $member->id, $assignment));

        return $this->ok('Role taken.');
    }

    private function validated(Request $request, bool $withRole): array
    {
        return $request->validate(array_filter([
            'role_id' => $withRole ? ['required', 'integer'] : null,
            'scope_type' => ['required', 'string', 'in:'.implode(',', AccessRoleAssignment::SCOPE_TYPES)],
            'program_ids' => ['nullable', 'array', 'max:200'],
            'program_ids.*' => ['integer', 'distinct'],
            // Phase 3: the cohorts of a "cohorts" scope (Cohort Management on)
            'cohort_ids' => ['nullable', 'array', 'max:200'],
            'cohort_ids.*' => ['integer', 'distinct'],
        ]));
    }

    /** The program ids of a programs scope, or the cohort ids of a cohorts scope */
    private function targets(array $data): array
    {
        return $data['scope_type'] === 'cohorts' ? ($data['cohort_ids'] ?? []) : ($data['program_ids'] ?? []);
    }

    private function find(int $organizationId, int $userId, $id): AccessRoleAssignment
    {
        $assignment = is_numeric($id) ? AccessRoleAssignment::where('organization_id', $organizationId)->where('user_id', $userId)
            ->with(['role.permissions', 'targets', 'user'])->find((int) $id) : null;
        if (! $assignment) {
            throw new AccessRefused('Role not found for this member.', 'not_found', 404);
        }

        return $assignment;
    }

    private function payload(AccessRoleAssignment $a): array
    {
        $programIds = $a->targetIds();
        $programs = $a->scope_type === 'programs'
            ? Program::whereIn('id', $programIds)->orderBy('id')->get(['id', 'program_title'])->map(fn ($p) => ['id' => (int) $p->id, 'title' => $p->program_title])->all()
            : [];
        $cohorts = $a->scope_type === 'cohorts'
            ? \App\Modules\Cohorts\Models\Cohort::whereIn('id', $programIds)->orderBy('id')->get(['id', 'name', 'program_id'])
                ->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name, 'program_id' => (int) $c->program_id])->all()
            : [];

        return [
            'id' => (int) $a->id,
            'role' => $a->role ? ['id' => (int) $a->role->id, 'key' => $a->role->key, 'name' => $a->role->name, 'is_system' => (bool) $a->role->is_system, 'deleted' => $a->role->trashed(), 'status' => $a->role->statusValue()] : null,
            'scope_type' => $a->scope_type,
            'programs' => $programs,
            'cohorts' => $cohorts,
            'assigned_by' => $a->assigned_by ? (int) $a->assigned_by : null,
            'created_at' => $a->created_at?->toISOString(),
            'updated_at' => $a->updated_at?->toISOString(),
        ];
    }
}
