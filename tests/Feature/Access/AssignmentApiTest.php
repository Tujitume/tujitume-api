<?php

namespace Tests\Feature\Access;

use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Access\Events\AccessChanged;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\SystemRoles;
use App\Modules\Access\Versions;
use Illuminate\Support\Facades\Event;

/** Extra roles of a member (Q-11), their scope, and the safeguards (no self-escalation, Super Admins, the owner). */
class AssignmentApiTest extends AccessTestCase
{
    private function giveVia(int $memberId, array $body)
    {
        return $this->postJson("/api/v1/access/members/{$memberId}/roles", $body);
    }

    public function test_the_owner_gives_admin_and_it_applies_at_once(): void
    {
        $viewer = $this->member('viewer');
        $before = Versions::current((int) $viewer->id);
        $this->assertArrayNotHasKey('team.invite', $this->as($viewer)->getJson('/api/v1/access/me')->json('data.permissions'));

        $admin = $this->systemRole(SystemRoles::ADMIN);
        $this->as($this->orgUser);
        $this->giveVia($viewer->id, ['role_id' => $admin->id, 'scope_type' => 'organization'])
            ->assertCreated()->assertJsonPath('data.role.key', 'admin')->assertJsonPath('data.scope_type', 'organization');

        $this->assertGreaterThan($before, Versions::current((int) $viewer->id));
        Event::assertDispatched(AccessChanged::class, fn ($e) => $e->userId === (int) $viewer->id && ! $e->signOut);
        $mine = $this->as($viewer)->getJson('/api/v1/access/me')->assertOk()->json('data');
        $this->assertSame(['organization'], $mine['permissions']['team.invite']);
        $this->assertArrayNotHasKey('wallet.withdraw', $mine['permissions']);
        $this->assertContains('admin', $mine['roles']);

        $log = OrganizationAuditLog::where('action', 'role_given')->firstOrFail();
        $this->assertSame((int) $viewer->id, (int) $log->subject_id);
        $this->assertSame('Admin', $log->changes['role']['new']);
    }

    public function test_nobody_changes_their_own_roles(): void
    {
        $admin = $this->admin();
        $role = $this->customRole(['programs.view' => 'organization']);
        $this->as($admin);
        $this->giveVia($admin->id, ['role_id' => $role->id, 'scope_type' => 'organization'])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'self_change');
        $own = AccessRoleAssignment::where('user_id', $admin->id)->firstOrFail();
        $this->deleteJson("/api/v1/access/members/{$admin->id}/roles/{$own->id}")->assertUnprocessable()->assertJsonPath('errors.code', 'self_change');
    }

    public function test_only_the_owner_and_super_admins_give_super_admin_or_change_a_super_admin(): void
    {
        $admin = $this->admin();
        $viewer = $this->member('viewer');
        $superAdmin = $this->member('super_admin');
        $role = $this->customRole(['programs.view' => 'organization']);

        $this->as($admin);
        $this->giveVia($viewer->id, ['role_id' => $this->systemRole(SystemRoles::SUPER_ADMIN)->id, 'scope_type' => 'organization'])
            ->assertForbidden()->assertJsonPath('errors.code', 'super_admin_protected');
        $this->giveVia($superAdmin->id, ['role_id' => $role->id, 'scope_type' => 'organization'])
            ->assertForbidden()->assertJsonPath('errors.code', 'super_admin_protected');
        $this->giveVia($viewer->id, ['role_id' => $role->id, 'scope_type' => 'organization'])->assertCreated();

        $this->as($superAdmin);
        $this->giveVia($viewer->id, ['role_id' => $this->systemRole(SystemRoles::SUPER_ADMIN)->id, 'scope_type' => 'organization'])->assertCreated();
    }

    public function test_the_owner_is_never_changed(): void
    {
        $role = $this->customRole(['programs.view' => 'organization']);
        $this->as($this->member('super_admin'));
        $this->giveVia($this->orgUser->id, ['role_id' => $role->id, 'scope_type' => 'organization'])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'owner');
    }

    public function test_base_roles_are_set_on_the_team_page_not_given_as_extra_roles(): void
    {
        $this->as($this->orgUser);
        foreach ([SystemRoles::EDITOR, SystemRoles::VIEWER, SystemRoles::BUSINESS_COACH] as $key) {
            $this->giveVia($this->member('viewer')->id, ['role_id' => $this->systemRole($key)->id, 'scope_type' => 'organization'])
                ->assertUnprocessable()->assertJsonPath('errors.code', 'base_role');
        }
    }

    public function test_a_programs_scope_needs_programs_of_this_organization(): void
    {
        $role = $this->customRole(['programs.view' => 'assignment']);
        $member = $this->member('viewer');
        [, , $theirProgram] = $this->otherOrganization();
        $this->as($this->orgUser);

        $this->giveVia($member->id, ['role_id' => $role->id, 'scope_type' => 'programs'])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'invalid');
        $this->giveVia($member->id, ['role_id' => $role->id, 'scope_type' => 'programs', 'program_ids' => [$theirProgram->id]])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'not_found');
        $this->giveVia($member->id, ['role_id' => $this->systemRole(SystemRoles::ADMIN)->id, 'scope_type' => 'programs', 'program_ids' => [$this->program->id]])
            ->assertUnprocessable();
        $this->giveVia($member->id, ['role_id' => $role->id, 'scope_type' => 'cohorts', 'program_ids' => [$this->program->id]])
            ->assertUnprocessable();
        $this->giveVia($member->id, ['role_id' => $role->id, 'scope_type' => 'programs', 'program_ids' => [$this->program->id]])
            ->assertCreated()->assertJsonPath('data.programs.0.id', $this->program->id);
    }

    public function test_a_role_for_some_programs_reaches_only_those_programs(): void
    {
        $other = $this->secondProgram();
        // A Business Coach as base role reaches only work given by name; the extra role adds program A
        $person = $this->member('internal_reviewer');
        $manager = $this->customRole(['programs.view' => 'assignment', 'applications.view' => 'assignment', 'rounds.view' => 'assignment']);
        $this->give($person, $manager, 'programs', [$this->program->id]);

        $this->as($person);
        $this->getJson("/api/v1/programs/{$this->program->id}/applications")->assertOk();
        $this->getJson("/api/v1/programs/{$other->id}/applications")->assertForbidden();

        $listed = collect($this->getJson('/api/v1/programs/programs')->assertOk()->json('data.items'))->pluck('id')->all();
        $this->assertContains($this->program->id, $listed);
        $this->assertNotContains($other->id, $listed);

        // The owner's list still has both
        $all = collect($this->as($this->orgUser)->getJson('/api/v1/programs/programs')->json('data.items'))->pluck('id')->all();
        $this->assertContains($other->id, $all);
    }

    public function test_a_role_for_some_programs_acts_only_there_even_over_a_viewer_base_role(): void
    {
        $other = $this->secondProgram();
        $otherRound = \App\Models\Programs\Rounds\ProgramRound::factory()->create(['program_id' => $other->id, 'round_number' => 1, 'status' => 'published', 'advancement_mode' => 'manual']);
        $otherApplication = \App\Models\Programs\ProgramApplication::factory()->create(['program_id' => $other->id, 'user_id' => $this->applicantUser->id,
            'program_owner_id' => $this->orgUser->id, 'current_round_id' => $otherRound->id, 'status' => 'pending', 'round_status' => 'submitted']);
        // A Viewer reads every program; the extra role adds rejecting, for the first program only (D-120)
        $person = $this->member('viewer');
        $this->give($person, $this->customRole(['programs.view' => 'assignment', 'applications.view' => 'assignment', 'applications.reject' => 'assignment']), 'programs', [$this->program->id]);

        $this->as($person)->postJson("/api/v1/programs/applications/{$otherApplication->id}/reject")->assertForbidden();
        $this->assertSame('submitted', $otherApplication->fresh()->round_status);
        $this->as($person)->postJson("/api/v1/programs/applications/{$this->application->id}/reject")->assertOk();
        $this->assertSame('not_selected', $this->application->fresh()->round_status);

        // Reading stays as wide as the base role: the Viewer still reads the other program's applications
        $this->as($person)->getJson("/api/v1/programs/{$other->id}/applications")->assertOk();
    }

    public function test_changing_the_scope_and_taking_the_role(): void
    {
        $other = $this->secondProgram();
        $person = $this->member('internal_reviewer');
        $manager = $this->customRole(['programs.view' => 'assignment', 'applications.view' => 'assignment']);
        $assignment = $this->give($person, $manager, 'programs', [$this->program->id]);

        $this->as($this->orgUser)->patchJson("/api/v1/access/members/{$person->id}/roles/{$assignment->id}", ['scope_type' => 'organization'])
            ->assertOk()->assertJsonPath('data.scope_type', 'organization');
        $this->as($person)->getJson("/api/v1/programs/{$other->id}/applications")->assertOk();

        $this->as($this->orgUser)->deleteJson("/api/v1/access/members/{$person->id}/roles/{$assignment->id}")->assertOk();
        $this->as($person)->getJson("/api/v1/programs/{$other->id}/applications")->assertForbidden();

        $this->assertDatabaseHas('organization_audit_logs', ['action' => 'role_changed', 'subject_id' => $person->id]);
        $this->assertDatabaseHas('organization_audit_logs', ['action' => 'role_taken', 'subject_id' => $person->id]);
        $this->assertDatabaseMissing('access_role_assignments', ['id' => $assignment->id]);
    }

    public function test_another_organizations_member_and_assignments_are_not_found(): void
    {
        [$otherOwner, $otherOrganization] = $this->otherOrganization();
        $stranger = $this->member('viewer', 'active', $otherOrganization);
        $role = $this->customRole(['programs.view' => 'organization']);
        $mine = $this->give($this->member('viewer'), $role);

        $this->as($this->orgUser);
        $this->giveVia($stranger->id, ['role_id' => $role->id, 'scope_type' => 'organization'])->assertNotFound();
        $this->getJson("/api/v1/access/members/{$stranger->id}/roles")->assertNotFound();
        $this->patchJson("/api/v1/access/members/{$stranger->id}/roles/{$mine->id}", ['scope_type' => 'organization'])->assertNotFound();

        $this->as($otherOwner)->deleteJson("/api/v1/access/members/{$mine->user_id}/roles/{$mine->id}")->assertNotFound();
        $this->assertDatabaseHas('access_role_assignments', ['id' => $mine->id]);
    }

    public function test_someone_whose_access_ended_gets_no_roles_and_reaches_nothing(): void
    {
        $ended = $this->member('editor', 'revoked');
        $role = $this->customRole(['programs.view' => 'organization']);
        $this->as($this->orgUser)->giveVia($ended->id, ['role_id' => $role->id, 'scope_type' => 'organization'])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'member_ended');

        $this->as($ended)->getJson('/api/v1/programs/programs')->assertForbidden()
            ->assertJsonPath('message', 'Your access to this organization has been deactivated.');
    }

    public function test_a_viewer_cannot_give_roles_and_the_refusal_is_audited(): void
    {
        $viewer = $this->member('viewer');
        $role = $this->customRole(['programs.view' => 'organization']);
        $this->as($viewer)->giveVia($this->member('viewer')->id, ['role_id' => $role->id, 'scope_type' => 'organization'])->assertForbidden();
        $this->assertDatabaseHas('organization_audit_logs', ['action' => 'access_refused', 'actor_user_id' => $viewer->id, 'subject_label' => 'team.assign']);
    }

    public function test_a_members_roles_and_permissions_are_listed(): void
    {
        $person = $this->member('editor');
        $this->give($person, $this->customRole(['monitoring.view' => 'organization']));
        $this->as($this->orgUser)->getJson("/api/v1/access/members/{$person->id}/roles")
            ->assertOk()
            ->assertJsonPath('data.base_role.key', 'editor')
            ->assertJsonPath('data.roles.0.role.name', 'Program Manager');
    }
}
