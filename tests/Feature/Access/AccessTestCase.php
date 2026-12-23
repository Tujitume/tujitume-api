<?php

namespace Tests\Feature\Access;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\Programs\Program;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\Events\AccessChanged;
use App\Modules\Access\Features;
use App\Modules\Access\Modules;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\Services\AssignmentService;
use App\Modules\Access\Services\RoleService;
use App\Modules\Access\Services\SystemRoleSync;
use App\Modules\Access\SystemRoles;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Programs\ProgramTestCase;

/**
 * The access engine switched on for the fixture organization (ProgramTestCase: its owner, program, round,
 * application). Broadcasts are faked: "your access changed" is asserted, never sent.
 */
abstract class AccessTestCase extends ProgramTestCase
{
    protected const ROLE_IDS = ['super_admin' => 10001, 'editor' => 10002, 'viewer' => 10003, 'internal_reviewer' => 10004];

    protected function setUp(): void
    {
        parent::setUp();
        config(['access.enabled' => true, 'access.all_organizations' => false, 'broadcasting.default' => 'null']);
        AccessEngine::forgetMemo();
        Features::forget();
        SystemRoleSync::run();
        // As in production (RegisterService, OrganizationController): the owner also has an active Super Admin membership
        OrganizationUserRole::create([
            'organization_id' => $this->organization->id, 'user_id' => $this->orgUser->id, 'role_id' => $this->legacyRole('super_admin')->id,
            'status' => 'active', 'accepted_at' => now(), 'invited_at' => now(),
        ]);
        Features::switch((int) $this->organization->id, true, null);
        Event::fake([AccessChanged::class]);
    }

    /** Switch a program expansion module on for the fixture organization (its platform switch too) */
    protected function moduleOn(string $module, ?Organization $organization = null): void
    {
        config(['program_modules.modules.'.$module => true]);
        Modules::switch((int) ($organization ?? $this->organization)->id, $module, true, null);
        AccessEngine::forgetMemo();
    }

    protected function moduleOff(string $module): void
    {
        config(['program_modules.modules.'.$module => false]);
        Modules::forget();
    }

    protected function engineOff(): void
    {
        config(['access.enabled' => false]);
        Features::forget();
        AccessEngine::forgetMemo();
    }

    protected function legacyRole(string $name): Role
    {
        return Role::find(self::ROLE_IDS[$name]) ?? Role::forceCreate(['id' => self::ROLE_IDS[$name], 'name' => $name, 'access_types' => '[]']);
    }

    /** A team member of the fixture organization with today's team role */
    protected function member(string $role, string $status = 'active', ?Organization $organization = null): User
    {
        $organization ??= $this->organization;
        $person = User::factory()->create(['user_type_id' => 4, 'organization_id' => $organization->id]);
        OrganizationUserRole::create([
            'organization_id' => $organization->id, 'user_id' => $person->id, 'role_id' => $this->legacyRole($role)->id,
            'status' => $status, 'accepted_at' => $status === 'active' ? now() : null, 'invited_at' => now()->subDay(),
        ]);

        return $person->fresh();
    }

    /** Another organization (engine on too), with its owner and a program */
    protected function otherOrganization(): array
    {
        $owner = User::factory()->create(['user_type_id' => 4]);
        $organization = Organization::factory()->create(['owner_user_id' => $owner->id]);
        $owner->update(['organization_id' => $organization->id]);
        $program = Program::factory()->create(['user_id' => $owner->id, 'status' => 'published', 'visible' => 1]);
        Features::switch((int) $organization->id, true, null);

        return [$owner->fresh(), $organization, $program];
    }

    protected function systemRole(string $key): AccessRole
    {
        return AccessRole::whereNull('organization_id')->where('key', $key)->with('permissions')->firstOrFail();
    }

    /** A custom role of the fixture organization, made by its owner */
    protected function customRole(array $permissions, string $name = 'Program Manager'): AccessRole
    {
        return app(RoleService::class)->create($this->orgUser, (int) $this->organization->id, $name, null, $permissions);
    }

    protected function give(User $member, AccessRole $role, string $scope = 'organization', array $programIds = []): AccessRoleAssignment
    {
        return app(AssignmentService::class)->give($this->orgUser, (int) $this->organization->id, $member, $role, $scope, $programIds);
    }

    /** A member holding Admin as an extra role (base role Viewer) */
    protected function admin(): User
    {
        $person = $this->member('viewer');
        $this->give($person, $this->systemRole(SystemRoles::ADMIN));

        return $person->fresh();
    }

    protected function as(User $user): static
    {
        AccessEngine::forgetMemo();

        return $this->actingAs($user, 'sanctum');
    }

    protected function secondProgram(): Program
    {
        return Program::factory()->create(['user_id' => $this->orgUser->id, 'organization_id' => $this->organization->id, 'status' => 'published', 'visible' => 1]);
    }
}
