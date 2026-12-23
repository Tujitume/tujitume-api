<?php

namespace App\Modules\Access\Services;

use App\Models\Auth\User;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Catalog;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\Revocation;
use App\Modules\Access\Safeguards;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Custom roles of one organization. System roles are locked (Q-10): they are cloned, never edited. A role's
 * permissions can only be ones the person editing holds (no self-escalation). Every change raises the version of
 * everyone holding the role, so it applies at once, and is audited with old and new values.
 */
class RoleService
{
    /**
     * @param  array<string,string>  $permissions  permission => scope
     */
    public function create(User $actor, int $organizationId, string $name, ?string $description, array $permissions, ?AccessRole $basedOn = null): AccessRole
    {
        $permissions = $this->clean($permissions);
        Safeguards::assertCanGive($actor, $permissions, 'organization');
        if (AccessRole::where('organization_id', $organizationId)->count() >= (int) config('access.max_custom_roles', 50)) {
            throw new AccessRefused('This organization has reached the limit of custom roles. Delete one you no longer use.', 'limit', 422);
        }
        $this->assertNameFree($organizationId, $name);

        return DB::transaction(function () use ($actor, $organizationId, $name, $description, $permissions, $basedOn) {
            $role = AccessRole::create([
                'organization_id' => $organizationId,
                'key' => $this->uniqueKey($organizationId, $name),
                'name' => trim($name),
                'description' => $description !== null ? trim($description) : null,
                'is_system' => false,
                'based_on_role_id' => $basedOn?->id,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $this->writePermissions($role, $permissions);
            AccessAudit::log($organizationId, $actor, 'role_created', 'access_role', $role->id, $role->name, [
                'name' => ['old' => null, 'new' => $role->name],
                'permissions' => ['old' => null, 'new' => $this->describe($permissions)],
                'based_on' => ['old' => null, 'new' => $basedOn?->name],
            ]);

            return $role->load('permissions');
        });
    }

    /** @param array<string,string>|null $permissions */
    public function update(User $actor, AccessRole $role, ?string $name, ?string $description, ?array $permissions): AccessRole
    {
        $this->assertEditable($role);
        $organizationId = (int) $role->organization_id;
        $old = ['name' => $role->name, 'description' => $role->description, 'permissions' => $this->describe($role->permissionMap())];

        if ($permissions !== null) {
            $permissions = $this->clean($permissions);
            // Only what is added must be held: keeping a permission someone else gave is not an escalation
            $added = array_diff_assoc($permissions, $role->permissionMap());
            Safeguards::assertCanGive($actor, $added, 'organization');
        }
        if ($name !== null && trim($name) !== $role->name) {
            $this->assertNameFree($organizationId, $name, $role->id);
        }

        return DB::transaction(function () use ($actor, $role, $name, $description, $permissions, $old, $organizationId) {
            $role->fill(array_filter([
                'name' => $name !== null ? trim($name) : null,
                'updated_by' => $actor->id,
            ], fn ($v) => $v !== null));
            if ($description !== null) {
                $role->description = trim($description) === '' ? null : trim($description);
            }
            $role->save();
            if ($permissions !== null) {
                $this->writePermissions($role, $permissions);
            }
            $role->load('permissions');
            $new = ['name' => $role->name, 'description' => $role->description, 'permissions' => $this->describe($role->permissionMap())];
            $changes = AccessAudit::diff($old, $new);
            if ($changes) {
                AccessAudit::log($organizationId, $actor, 'role_updated', 'access_role', $role->id, $role->name, $changes);
            }
            // Everyone holding it, also through a delegation, gets the change at once (not only on their next request)
            Revocation::refresh($this->allHolders($role));

            return $role;
        });
    }

    /**
     * Switch a custom role off or back on (Phase 10A). Off: it gives nothing at once (the engine skips it, its holders'
     * versions go up) and cannot be newly given; people keep their assignment, so switching it on restores access.
     * Safeguards, as for editing a role: system roles are locked (always active); switching on gives back every
     * permission, so the actor must hold them all (no self-escalation); a role a Super Admin holds is changed only by the
     * owner or a Super Admin. Audited (old and new) and the holders are told.
     */
    public function setStatus(User $actor, AccessRole $role, string $status): AccessRole
    {
        if ($role->is_system || $role->organization_id === null) {
            throw new AccessRefused('System roles are always active.', 'locked', 422);
        }
        if (! in_array($status, AccessRole::STATUSES, true)) {
            throw new AccessRefused('Choose active or inactive.', 'invalid', 422, ['errors' => ['status' => ['Choose active or inactive.']]]);
        }
        $old = $role->statusValue();
        if ($old === $status) {
            return $role->load('permissions');
        }
        $organizationId = (int) $role->organization_id;
        $holders = $this->allHolders($role);
        if (! AccessEngine::isSuperAdmin($actor)) {
            foreach ($holders as $holderId) {
                if (Safeguards::holdsSuperAdmin($organizationId, $holderId)) {
                    throw new AccessRefused('A Super Admin holds this role. Only the owner or a Super Admin can switch it on or off.', 'super_admin_protected', 403);
                }
            }
        }
        if ($status === AccessRole::ACTIVE) {
            Safeguards::assertCanGive($actor, $role->permissionMap(), 'organization');
        }

        $role = DB::transaction(function () use ($actor, $role, $status, $old, $organizationId, $holders) {
            $role->forceFill(['status' => $status, 'updated_by' => $actor->id])->save();
            AccessAudit::log($organizationId, $actor, 'role_status_changed', 'access_role', (int) $role->id, $role->name, [
                'status' => ['old' => $old, 'new' => $status],
                'holders' => ['old' => count($holders), 'new' => count($holders)],
            ]);
            Revocation::refresh($holders);

            return $role->load('permissions');
        });

        $text = $status === AccessRole::ACTIVE
            ? 'The role "'.$role->name.'" is active again. Its access is back.'
            : 'The role "'.$role->name.'" was switched off. It gives no access until it is active again.';
        foreach ($holders as $holderId) {
            if ($holderId === (int) $actor->id) {
                continue;
            }
            try {
                (new NotificationService())->create($holderId, $actor->id, $text, 'dashboard.programOrg.settings', 'organization');
            } catch (\Throwable $e) {
                ErrorLogService::report($e, ['role_status_notice' => $holderId]);
            }
        }

        return $role;
    }

    /** @return list<int> everyone holding the role: as an extra role, or through a role source (a delegation) */
    public function allHolders(AccessRole $role): array
    {
        return array_values(array_unique(array_merge($this->holders($role), AccessEngine::sourceHolders($role))));
    }

    public function delete(User $actor, AccessRole $role): void
    {
        $this->assertEditable($role);
        $holders = $this->holders($role);
        if ($holders) {
            throw new AccessRefused('People still hold this role. Take it from them first, or give them another role.', 'role_in_use', 422, ['holders' => count($holders)]);
        }
        DB::transaction(function () use ($actor, $role) {
            $role->update(['updated_by' => $actor->id]);
            $role->delete();
            AccessAudit::log((int) $role->organization_id, $actor, 'role_deleted', 'access_role', $role->id, $role->name, [
                'name' => ['old' => $role->name, 'new' => null],
            ]);
        });
    }

    /** @return list<int> */
    public function holders(AccessRole $role): array
    {
        return AccessRoleAssignment::where('access_role_id', $role->id)->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    private function assertEditable(AccessRole $role): void
    {
        if ($role->is_system || $role->organization_id === null) {
            throw new AccessRefused('System roles are locked. Clone it into a custom role to change it.', 'locked', 422);
        }
    }

    private function assertNameFree(int $organizationId, string $name, ?int $exceptId = null): void
    {
        $taken = AccessRole::query()->where(fn ($q) => $q->whereNull('organization_id')->orWhere('organization_id', $organizationId))
            ->whereRaw('LOWER(name) = ?', [Str::lower(trim($name))])
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
        if ($taken) {
            throw new AccessRefused('A role with this name already exists.', 'name_taken', 422, ['errors' => ['name' => ['A role with this name already exists.']]]);
        }
    }

    private function uniqueKey(int $organizationId, string $name): string
    {
        $base = Str::limit(Str::slug($name, '_') ?: 'role', 50, '');
        $key = $base;
        $i = 2;
        while (AccessRole::withTrashed()->where('organization_id', $organizationId)->where('key', $key)->exists()) {
            $key = $base.'_'.$i++;
        }

        return $key;
    }

    /** @param array<string,string> $permissions */
    private function writePermissions(AccessRole $role, array $permissions): void
    {
        $role->permissions()->whereNotIn('permission', array_keys($permissions))->delete();
        $have = $role->permissions()->pluck('scope', 'permission')->all();
        foreach ($permissions as $permission => $scope) {
            if (! array_key_exists($permission, $have)) {
                $role->permissions()->create(['permission' => $permission, 'scope' => $scope]);
            } elseif ($have[$permission] !== $scope) {
                $role->permissions()->where('permission', $permission)->update(['scope' => $scope]);
            }
        }
    }

    /**
     * Only real permissions and scopes; a role needs at least one.
     *
     * @param  array<string,string>  $permissions
     * @return array<string,string>
     */
    public function clean(array $permissions): array
    {
        $clean = [];
        foreach ($permissions as $permission => $scope) {
            if (! is_string($permission) || ! Catalog::exists($permission)) {
                throw new AccessRefused("Unknown permission: {$permission}.", 'invalid', 422, ['errors' => ['permissions' => ["Unknown permission: {$permission}."]]]);
            }
            if (! in_array($scope, Catalog::SCOPES, true)) {
                throw new AccessRefused("Unknown scope for {$permission}.", 'invalid', 422, ['errors' => ['permissions' => ["Unknown scope for {$permission}."]]]);
            }
            $clean[$permission] = $scope;
        }
        if (! $clean) {
            throw new AccessRefused('Choose at least one permission.', 'invalid', 422, ['errors' => ['permissions' => ['Choose at least one permission.']]]);
        }
        $missing = [];
        foreach (array_keys($clean) as $permission) {
            foreach (Catalog::requires($permission) as $needed) {
                if (! isset($clean[$needed])) {
                    $missing[] = "{$permission} needs {$needed}";
                }
            }
        }
        if ($missing) {
            $message = ucfirst(implode('; ', array_slice($missing, 0, 6))).'.';
            throw new AccessRefused($message, 'invalid', 422, ['errors' => ['permissions' => [$message]]]);
        }
        ksort($clean);

        return $clean;
    }

    /** "funding.pay (organization), rounds.edit (assignment)" for the audit */
    private function describe(array $permissions): string
    {
        ksort($permissions);

        return Str::limit(implode(', ', array_map(fn ($p, $s) => "{$p} ({$s})", array_keys($permissions), $permissions)), 4000);
    }
}
