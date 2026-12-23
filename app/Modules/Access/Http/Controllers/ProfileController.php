<?php

namespace App\Modules\Access\Http\Controllers;

use App\Modules\Access\AccessRefused;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleProfileField;
use App\Modules\Access\Services\ProfileService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phase 10A: the profile fields a role defines (roles.view to read, roles.edit to change; a system role's fields are
 * set per organization) and the person's own team profile (biography, expertise, their roles' fields). Someone else's
 * profile is read and changed through access/members/{user}/profile (team.view / team.edit).
 */
class ProfileController extends AccessController
{
    public function __construct(private ProfileService $profiles)
    {
    }

    // ── A role's fields ────────────────────────────────────────────────────────────────────────────────

    /** GET access/roles/{role}/profile-fields */
    public function index(Request $request, $role)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'roles.view');
        $role = $this->role($organizationId, $role);

        return $this->ok('Profile fields.', ['items' => $this->items($organizationId, $role)]);
    }

    /** POST access/roles/{role}/profile-fields { label, key?, type, options?, required?, sort? } */
    public function store(Request $request, $role)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'roles.edit');
        $role = $this->role($organizationId, $role);
        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'key' => ['nullable', 'string', 'max:60'],
            'type' => ['required', Rule::in(AccessRoleProfileField::TYPES)],
            'options' => ['nullable', 'array', 'max:'.ProfileService::OPTIONS_MAX],
            'options.*' => ['nullable', 'string', 'max:'.ProfileService::LIST_ITEM_MAX],
            'required' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000'],
        ]);
        $field = $this->profiles->createField($request->user(), $organizationId, $role, $data);

        return $this->ok('Field added.', $this->profiles->fieldPayload($field), 201);
    }

    /** PATCH access/roles/{role}/profile-fields/{field} (the key never changes: values are kept by it) */
    public function update(Request $request, $role, $field)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'roles.edit');
        $role = $this->role($organizationId, $role);
        $field = $this->field($organizationId, $role, $field);
        $data = $request->validate([
            'label' => ['sometimes', 'required', 'string', 'max:120'],
            'key' => ['prohibited'],
            'type' => ['sometimes', 'required', Rule::in(AccessRoleProfileField::TYPES)],
            'options' => ['sometimes', 'nullable', 'array', 'max:'.ProfileService::OPTIONS_MAX],
            'options.*' => ['nullable', 'string', 'max:'.ProfileService::LIST_ITEM_MAX],
            'required' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000'],
        ]);
        $field = $this->profiles->updateField($request->user(), $organizationId, $role, $field, $data);

        return $this->ok('Field saved.', $this->profiles->fieldPayload($field));
    }

    /** DELETE access/roles/{role}/profile-fields/{field}: people's answers stay hidden, and come back with the key */
    public function destroy(Request $request, $role, $field)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'roles.edit');
        $role = $this->role($organizationId, $role);
        $this->profiles->deleteField($request->user(), $organizationId, $role, $this->field($organizationId, $role, $field));

        return $this->ok('Field removed.');
    }

    /** PUT access/roles/{role}/profile-fields/order { ids: [every field id, in order] } */
    public function reorder(Request $request, $role)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'roles.edit');
        $role = $this->role($organizationId, $role);
        $data = $request->validate(['ids' => ['required', 'array', 'max:'.ProfileService::FIELDS_PER_ROLE], 'ids.*' => ['integer']]);
        $this->profiles->reorder($request->user(), $organizationId, $role, $data['ids']);

        return $this->ok('Order saved.', ['items' => $this->items($organizationId, $role)]);
    }

    // ── The person's own profile ───────────────────────────────────────────────────────────────────────

    /** GET access/me/profile */
    public function me(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $me = $request->user();
        $this->profiles->assertActiveMember($organizationId, $me);

        return $this->ok('Your profile.', ['user_id' => (int) $me->id] + $this->profiles->payload($organizationId, $me));
    }

    /** PATCH access/me/profile { biography?, expertise?, fields?: [{ role_id, key, value }] } */
    public function updateMe(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $me = $request->user();
        $this->profiles->assertActiveMember($organizationId, $me);
        $data = $request->validate(ProfileService::rules());
        $changes = $this->profiles->apply($organizationId, $me, $me, $data);
        $this->profiles->record($organizationId, $me, $me, $changes);

        return $this->ok('Saved.', ['user_id' => (int) $me->id] + $this->profiles->payload($organizationId, $me));
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────────────────────

    private function role(int $organizationId, $id): AccessRole
    {
        $role = is_numeric($id) ? AccessRole::availableTo($organizationId)->find((int) $id) : null;
        if (! $role) {
            throw new AccessRefused('Role not found.', 'not_found', 404);
        }

        return $role;
    }

    private function field(int $organizationId, AccessRole $role, $id): AccessRoleProfileField
    {
        $field = is_numeric($id) ? AccessRoleProfileField::where('organization_id', $organizationId)->where('access_role_id', $role->id)->find((int) $id) : null;
        if (! $field) {
            throw new AccessRefused('Field not found.', 'not_found', 404);
        }

        return $field;
    }

    private function items(int $organizationId, AccessRole $role): array
    {
        return $this->profiles->fields($organizationId, $role)->map(fn ($f) => $this->profiles->fieldPayload($f))->values()->all();
    }
}
