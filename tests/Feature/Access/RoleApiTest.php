<?php

namespace Tests\Feature\Access;

use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Access\Events\AccessChanged;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\SystemRoles;
use App\Modules\Access\Versions;
use Illuminate\Support\Facades\Event;

/** Roles: the locked system roles, custom roles, the safeguards on them, and the switch. */
class RoleApiTest extends AccessTestCase
{
    public function test_every_access_route_is_hidden_while_the_engine_is_off(): void
    {
        $this->engineOff();
        $this->as($this->orgUser)->getJson('/api/v1/access/roles')->assertNotFound();
        $this->getJson('/api/v1/access/me')->assertNotFound();

        // On for the platform but not for this organization: still hidden
        config(['access.enabled' => true]);
        \App\Modules\Access\Features::switch((int) $this->organization->id, false, null);
        $this->as($this->orgUser)->getJson('/api/v1/access/roles')->assertNotFound();
    }

    public function test_a_guest_is_refused(): void
    {
        $this->getJson('/api/v1/access/roles')->assertUnauthorized();
        $this->postJson('/api/v1/access/roles', [])->assertUnauthorized();
    }

    public function test_the_owner_sees_the_system_roles_and_the_catalog(): void
    {
        $catalog = $this->as($this->orgUser)->getJson('/api/v1/access/catalog')
            ->assertOk()->assertJsonPath('data.permission_count', 147)->json('data');
        $this->assertSame(['funding.view'], $catalog['requires']['funding.pay']);
        $this->assertSame(['team.view', 'roles.view'], $catalog['requires']['team.assign']);

        $roles = $this->getJson('/api/v1/access/roles')->assertOk()->json('data.items');
        $this->assertSame(['super_admin', 'admin', 'editor', 'viewer', 'business_coach'], array_column($roles, 'key'));
        $this->assertTrue(collect($roles)->every(fn ($r) => $r['locked'] === true));
        // The owner counts as a Super Admin
        $this->assertSame(1, collect($roles)->firstWhere('key', 'super_admin')['holders_count']);
    }

    public function test_a_viewer_and_an_editor_cannot_read_or_change_roles(): void
    {
        foreach (['viewer', 'editor'] as $base) {
            $this->as($this->member($base));
            $this->getJson('/api/v1/access/roles')->assertForbidden();
            $this->postJson('/api/v1/access/roles', ['name' => 'X', 'permissions' => ['programs.view' => 'organization']])->assertForbidden();
        }
    }

    public function test_the_owner_creates_a_custom_role_and_it_is_audited(): void
    {
        $role = $this->as($this->orgUser)->postJson('/api/v1/access/roles', [
            'name' => 'Finance Manager',
            'description' => 'Pays approved milestones',
            'permissions' => ['funding.view' => 'organization', 'funding.pay' => 'assignment', 'wallet.view' => 'organization'],
        ])->assertCreated()
            ->assertJsonPath('data.name', 'Finance Manager')
            ->assertJsonPath('data.key', 'finance_manager')
            ->assertJsonPath('data.locked', false)
            ->assertJsonPath('data.permission_count', 3)->json('data');
        $this->assertSame('assignment', $role['permissions']['funding.pay']);

        $log = OrganizationAuditLog::where('organization_id', $this->organization->id)->where('action', 'role_created')->firstOrFail();
        $this->assertSame('Finance Manager', $log->subject_label);
        $this->assertStringContainsString('funding.pay (assignment)', $log->changes['permissions']['new']);
    }

    public function test_role_input_is_checked(): void
    {
        $this->as($this->orgUser);
        $this->postJson('/api/v1/access/roles', [])->assertUnprocessable()->assertJsonValidationErrors(['name', 'permissions']);
        $this->postJson('/api/v1/access/roles', ['name' => 'A', 'permissions' => ['meetings.publish' => 'organization']])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'invalid');
        $this->postJson('/api/v1/access/roles', ['name' => 'A', 'permissions' => ['programs.view' => 'everywhere']])
            ->assertUnprocessable();
        // An action needs its module's view; giving roles needs the list of roles
        $this->postJson('/api/v1/access/roles', ['name' => 'A', 'permissions' => ['funding.pay' => 'organization']])
            ->assertUnprocessable()->assertJsonPath('message', 'Funding.pay needs funding.view.');
        $this->postJson('/api/v1/access/roles', ['name' => 'A', 'permissions' => ['team.view' => 'organization', 'team.assign' => 'organization']])
            ->assertUnprocessable()->assertJsonPath('message', 'Team.assign needs roles.view.');
        // A system role's name is taken
        $this->postJson('/api/v1/access/roles', ['name' => 'editor', 'permissions' => ['programs.view' => 'organization']])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'name_taken');
    }

    public function test_nobody_gives_a_role_more_than_they_hold(): void
    {
        // Admin holds everything except withdrawing from the organization wallet and deleting programs
        $this->as($this->admin())->postJson('/api/v1/access/roles', [
            'name' => 'Treasurer', 'permissions' => ['wallet.view' => 'organization', 'wallet.withdraw' => 'organization'],
        ])->assertForbidden()->assertJsonPath('errors.code', 'self_escalation')->assertJsonPath('errors.missing.0', 'wallet.withdraw');

        $this->postJson('/api/v1/access/roles', [
            'name' => 'Treasurer', 'permissions' => ['wallet.view' => 'organization', 'wallet.deposit' => 'organization'],
        ])->assertCreated();
    }

    public function test_system_roles_are_locked_and_cloned_instead(): void
    {
        $editor = $this->systemRole(SystemRoles::EDITOR);
        $this->as($this->orgUser);
        $this->patchJson("/api/v1/access/roles/{$editor->id}", ['name' => 'Writer'])->assertUnprocessable()->assertJsonPath('errors.code', 'locked');
        $this->deleteJson("/api/v1/access/roles/{$editor->id}")->assertUnprocessable()->assertJsonPath('errors.code', 'locked');

        $copy = $this->postJson("/api/v1/access/roles/{$editor->id}/clone")->assertCreated()
            ->assertJsonPath('data.name', 'Copy of Editor')->assertJsonPath('data.based_on_role_id', $editor->id)->json('data');
        $this->assertSame(count($editor->permissionMap()), $copy['permission_count']);
    }

    public function test_changing_a_role_applies_at_once_to_everyone_holding_it(): void
    {
        $role = $this->customRole(['programs.view' => 'organization']);
        $holder = $this->member('viewer');
        $this->give($holder, $role);
        $before = Versions::current((int) $holder->id);

        $this->as($this->orgUser)->patchJson("/api/v1/access/roles/{$role->id}", [
            'permissions' => ['programs.view' => 'organization', 'programs.edit' => 'organization'],
        ])->assertOk()->assertJsonPath('data.holders_count', 1);

        $this->assertGreaterThan($before, Versions::current((int) $holder->id));
        Event::assertDispatched(AccessChanged::class, fn ($e) => $e->userId === (int) $holder->id && $e->signOut === false);
        $this->assertSame(['organization'], $this->as($holder)->getJson('/api/v1/access/me')->assertOk()->json('data.permissions')['programs.edit']);

        $log = OrganizationAuditLog::where('action', 'role_updated')->firstOrFail();
        $this->assertStringNotContainsString('programs.edit', (string) $log->changes['permissions']['old']);
        $this->assertStringContainsString('programs.edit', (string) $log->changes['permissions']['new']);
    }

    public function test_a_role_people_hold_cannot_be_deleted(): void
    {
        $role = $this->customRole(['programs.view' => 'organization']);
        $assignment = $this->give($this->member('viewer'), $role);
        $this->as($this->orgUser)->deleteJson("/api/v1/access/roles/{$role->id}")
            ->assertUnprocessable()->assertJsonPath('errors.code', 'role_in_use');

        $assignment->targets()->delete();
        $assignment->delete();
        $this->deleteJson("/api/v1/access/roles/{$role->id}")->assertOk();
        $this->assertSoftDeleted('access_roles', ['id' => $role->id]);
        $this->assertDatabaseHas('organization_audit_logs', ['action' => 'role_deleted', 'subject_id' => $role->id]);
    }

    public function test_another_organizations_role_is_not_found(): void
    {
        [$otherOwner, $otherOrganization] = $this->otherOrganization();
        $theirs = app(\App\Modules\Access\Services\RoleService::class)->create($otherOwner, (int) $otherOrganization->id, 'Theirs', null, ['programs.view' => 'organization']);

        $this->as($this->orgUser);
        $this->getJson("/api/v1/access/roles/{$theirs->id}")->assertNotFound();
        $this->patchJson("/api/v1/access/roles/{$theirs->id}", ['name' => 'Mine'])->assertNotFound();
        $this->deleteJson("/api/v1/access/roles/{$theirs->id}")->assertNotFound();
        $this->postJson("/api/v1/access/roles/{$theirs->id}/clone")->assertNotFound();
        $this->assertNotContains('Theirs', array_column($this->getJson('/api/v1/access/roles')->json('data.items'), 'name'));
        $this->assertSame('Theirs', AccessRole::find($theirs->id)->name);
    }

    public function test_role_changes_are_rate_limited(): void
    {
        config(['access.changes_per_minute' => 2]);
        $role = $this->customRole(['programs.view' => 'organization']);
        $this->as($this->orgUser);
        $this->patchJson("/api/v1/access/roles/{$role->id}", ['description' => 'one'])->assertOk();
        $this->patchJson("/api/v1/access/roles/{$role->id}", ['description' => 'two'])->assertOk();
        $this->patchJson("/api/v1/access/roles/{$role->id}", ['description' => 'three'])->assertStatus(429);
    }
}
