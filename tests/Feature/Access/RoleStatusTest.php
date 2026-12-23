<?php

namespace Tests\Feature\Access;

use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\Events\AccessChanged;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\SystemRoles;
use App\Modules\Access\Versions;
use Illuminate\Support\Facades\Event;

/**
 * Phase 10A: a custom role switched off gives nothing at once (the engine skips it), cannot be newly given, and gives
 * its access back when switched on. System roles are always active. Audited, holders refreshed and told.
 */
class RoleStatusTest extends AccessTestCase
{
    private function holds($user, string $permission): bool
    {
        AccessEngine::forgetMemo();

        return AccessEngine::holds($user->fresh(), $permission);
    }

    public function test_an_inactive_role_gives_nothing_and_comes_back_when_switched_on(): void
    {
        $role = $this->customRole(['programs.view' => 'organization', 'programs.edit' => 'organization'], 'Program Manager');
        $holder = $this->member('viewer');
        $this->give($holder, $role);
        $this->assertTrue($this->holds($holder, 'programs.edit'));
        $before = Versions::current((int) $holder->id);

        $this->as($this->orgUser)->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'inactive'])->assertOk()
            ->assertJsonPath('data.status', 'inactive')->assertJsonPath('data.assignable', false)->assertJsonPath('data.holders_count', 1);

        // At once: version raised, the open browser told to reload its permissions, the engine skips the role
        $this->assertGreaterThan($before, Versions::current((int) $holder->id));
        Event::assertDispatched(AccessChanged::class, fn ($e) => $e->userId === (int) $holder->id && ! $e->signOut);
        $this->assertFalse($this->holds($holder, 'programs.edit'));
        $me = $this->as($holder)->getJson('/api/v1/access/me')->assertOk()->json('data');
        $this->assertArrayNotHasKey('programs.edit', $me['permissions']);
        $this->assertNotContains('custom:'.$role->id, $me['roles']);
        // The person keeps the assignment, shown as inactive
        $this->assertTrue(AccessRoleAssignment::where('user_id', $holder->id)->where('access_role_id', $role->id)->exists());
        $this->as($this->orgUser)->getJson("/api/v1/access/members/{$holder->id}/roles")->assertOk()->assertJsonPath('data.roles.0.role.status', 'inactive');
        $row = collect($this->getJson('/api/v1/organizations/team-members')->assertOk()->json('users'))->firstWhere('id', $holder->id);
        $this->assertSame('inactive', $row['access']['extra_roles'][0]['status']);
        $listed = collect($this->getJson('/api/v1/access/roles')->json('data.items'))->firstWhere('id', $role->id);
        $this->assertSame('inactive', $listed['status']);
        $this->assertSame('active', collect($this->getJson('/api/v1/access/roles')->json('data.items'))->firstWhere('key', 'editor')['status']);

        $log = OrganizationAuditLog::where('organization_id', $this->organization->id)->where('action', 'role_status_changed')->firstOrFail();
        $this->assertSame(['old' => 'active', 'new' => 'inactive'], $log->changes['status']);
        $this->assertSame('Program Manager', $log->subject_label);
        $this->assertDatabaseHas('notifications', ['receiver_id' => $holder->id, 'link' => 'dashboard.programOrg.settings']);

        // Switched back on: the access is back
        $this->as($this->orgUser)->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'active'])->assertOk()
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.assignable', true);
        $this->assertTrue($this->holds($holder, 'programs.edit'));
        $this->assertSame(2, OrganizationAuditLog::where('action', 'role_status_changed')->count());

        // The same status again changes nothing
        $this->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'active'])->assertOk();
        $this->assertSame(2, OrganizationAuditLog::where('action', 'role_status_changed')->count());
    }

    public function test_an_inactive_role_cannot_be_given(): void
    {
        $role = $this->customRole(['programs.view' => 'assignment'], 'Program Viewer');
        $this->as($this->orgUser)->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'inactive'])->assertOk();
        $member = $this->member('viewer');

        $this->postJson("/api/v1/access/members/{$member->id}/roles", ['role_id' => $role->id, 'scope_type' => 'organization'])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'role_inactive');
        $this->assertFalse(AccessRoleAssignment::where('user_id', $member->id)->exists());
    }

    public function test_system_roles_are_always_active(): void
    {
        $this->as($this->orgUser);
        foreach ([SystemRoles::EDITOR, SystemRoles::ADMIN, SystemRoles::SUPER_ADMIN] as $key) {
            $role = $this->systemRole($key);
            $this->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'inactive'])
                ->assertUnprocessable()->assertJsonPath('errors.code', 'locked');
        }
        $this->assertTrue($this->holds($this->member('editor'), 'programs.edit'));
    }

    public function test_status_needs_roles_edit_valid_input_and_your_own_organization(): void
    {
        $role = $this->customRole(['programs.view' => 'organization']);
        $this->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'inactive'])->assertUnauthorized();

        foreach (['viewer', 'editor'] as $base) {
            $this->as($this->member($base))->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'inactive'])->assertForbidden();
        }
        $viewerOfRoles = $this->member('viewer');
        $this->give($viewerOfRoles, $this->customRole(['roles.view' => 'organization'], 'Role Reader'));
        $this->as($viewerOfRoles)->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'inactive'])->assertForbidden();

        $this->as($this->orgUser)->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'paused'])
            ->assertUnprocessable()->assertJsonValidationErrors(['status']);
        $this->patchJson("/api/v1/access/roles/{$role->id}/status", [])->assertUnprocessable()->assertJsonValidationErrors(['status']);

        [$otherOwner, $otherOrganization] = $this->otherOrganization();
        $theirs = app(\App\Modules\Access\Services\RoleService::class)->create($otherOwner, (int) $otherOrganization->id, 'Theirs', null, ['programs.view' => 'organization']);
        $this->as($this->orgUser)->patchJson("/api/v1/access/roles/{$theirs->id}/status", ['status' => 'inactive'])->assertNotFound();
        $this->assertSame('active', $theirs->fresh()->statusValue());

        $this->engineOff();
        $this->as($this->orgUser)->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'inactive'])->assertNotFound();
    }

    public function test_an_admin_cannot_switch_a_role_a_super_admin_holds(): void
    {
        $role = $this->customRole(['programs.view' => 'organization'], 'Board Reader');
        $superAdmin = $this->member('super_admin');
        $this->give($superAdmin, $role);
        $admin = $this->admin();

        $this->as($admin)->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'inactive'])
            ->assertForbidden()->assertJsonPath('errors.code', 'super_admin_protected');
        $this->assertSame('active', $role->fresh()->statusValue());

        $this->as($this->orgUser)->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'inactive'])->assertOk();
    }

    public function test_switching_a_role_on_needs_every_permission_it_gives(): void
    {
        // Admin holds everything except withdrawing from the organization wallet and deleting programs
        $role = $this->customRole(['wallet.view' => 'organization', 'wallet.withdraw' => 'organization'], 'Treasurer');
        $admin = $this->admin();
        $this->as($admin)->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'inactive'])->assertOk();

        $this->as($admin)->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'active'])
            ->assertForbidden()->assertJsonPath('errors.code', 'self_escalation')->assertJsonPath('errors.missing.0', 'wallet.withdraw');
        $this->as($this->orgUser)->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'active'])->assertOk();
    }

    public function test_a_holder_cannot_switch_their_own_inactive_role_back_on_to_gain_access(): void
    {
        $manager = $this->member('viewer');
        $this->give($manager, $this->customRole(['roles.view' => 'organization', 'roles.edit' => 'organization'], 'Role Editor'));
        $role = $this->customRole(['programs.view' => 'organization', 'programs.edit' => 'organization'], 'Program Manager');
        $this->give($manager, $role);
        $this->as($this->orgUser)->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'inactive'])->assertOk();

        $this->as($manager)->patchJson("/api/v1/access/roles/{$role->id}/status", ['status' => 'active'])
            ->assertForbidden()->assertJsonPath('errors.code', 'self_escalation');
        $this->assertFalse($this->holds($manager, 'programs.edit'));
    }
}
