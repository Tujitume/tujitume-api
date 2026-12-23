<?php

namespace Tests\Feature\Access;

use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\Rounds\ReviewerApplicationAssignment;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Events\AccessChanged;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\Models\OrganizationMemberProfile;
use App\Modules\Access\Models\OrganizationUnit;
use App\Modules\Access\Safeguards;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Organization structure (units and member profiles), the Team list's new fields, and offboarding with work transfer.
 */
class LifecycleTest extends AccessTestCase
{
    private function audit(string $action): ?object
    {
        return DB::table('organization_audit_logs')->where('organization_id', $this->organization->id)->where('action', $action)->latest('id')->first();
    }

    // ── Units ──────────────────────────────────────────────────────────────────────────────────────────

    public function test_units_are_created_listed_renamed_and_deleted_with_audit(): void
    {
        $sa = $this->member('super_admin');
        $this->as($sa)->postJson('/api/v1/access/units', ['kind' => 'department', 'name' => 'Finance'])
            ->assertCreated()->assertJsonPath('data.kind', 'department')->assertJsonPath('data.name', 'Finance');
        $this->as($sa)->postJson('/api/v1/access/units', ['kind' => 'department', 'name' => ' finance '])
            ->assertStatus(422)->assertJsonValidationErrors('name');
        $this->as($sa)->postJson('/api/v1/access/units', ['kind' => 'office', 'name' => 'Finance'])->assertCreated(); // another kind: allowed
        $this->as($sa)->postJson('/api/v1/access/units', ['kind' => 'floor', 'name' => 'X'])->assertStatus(422);

        $finance = OrganizationUnit::where('kind', 'department')->where('name', 'Finance')->firstOrFail();
        $member = $this->member('editor');
        OrganizationMemberProfile::create(['organization_id' => $this->organization->id, 'user_id' => $member->id, 'department_id' => $finance->id]);

        $list = $this->as($sa)->getJson('/api/v1/access/units?kind=department')->assertOk()->json('data.items');
        $this->assertCount(1, $list);
        $this->assertSame(1, $list[0]['members_count']);

        $this->as($sa)->patchJson("/api/v1/access/units/{$finance->id}", ['name' => 'Finance and Admin'])->assertOk();
        $this->assertSame(['old' => 'Finance', 'new' => 'Finance and Admin'], json_decode($this->audit('unit_updated')->changes, true)['name']);

        $this->as($sa)->deleteJson("/api/v1/access/units/{$finance->id}")->assertOk()->assertJsonPath('data.members_updated', 1);
        $this->assertNull(OrganizationMemberProfile::where('user_id', $member->id)->value('department_id'));
        $this->assertNotNull($this->audit('unit_deleted'));
        $this->assertSoftDeleted('organization_units', ['id' => $finance->id]);
    }

    public function test_viewers_read_units_but_cannot_change_them_and_other_organizations_see_nothing(): void
    {
        $unit = OrganizationUnit::create(['organization_id' => $this->organization->id, 'kind' => 'division', 'name' => 'East']);
        $viewer = $this->member('viewer');
        $this->as($viewer)->getJson('/api/v1/access/units')->assertStatus(403); // team.view is the owner, Super Admins and Admins
        $this->as($viewer)->postJson('/api/v1/access/units', ['kind' => 'division', 'name' => 'West'])->assertStatus(403);

        $admin = $this->admin();
        $this->as($admin)->getJson('/api/v1/access/units')->assertOk()->assertJsonPath('data.items.0.name', 'East');

        [$otherOwner] = $this->otherOrganization();
        $this->as($otherOwner)->getJson('/api/v1/access/units')->assertOk()->assertJsonCount(0, 'data.items');
        $this->as($otherOwner)->patchJson("/api/v1/access/units/{$unit->id}", ['name' => 'Mine'])->assertNotFound();
        $this->as($otherOwner)->deleteJson("/api/v1/access/units/{$unit->id}")->assertNotFound();
        $this->assertSame('East', $unit->fresh()->name);
    }

    public function test_access_routes_answer_404_while_the_engine_is_off(): void
    {
        $this->engineOff();
        $this->getJson('/api/v1/access/units')->assertUnauthorized();
        $this->as($this->orgUser)->getJson('/api/v1/access/units')->assertNotFound();
        $this->as($this->orgUser)->getJson('/api/v1/access/me')->assertNotFound();
    }

    // ── Member profile ─────────────────────────────────────────────────────────────────────────────────

    public function test_a_profile_checks_units_staff_numbers_and_reporting_loops(): void
    {
        $sa = $this->member('super_admin');
        $a = $this->member('editor');
        $b = $this->member('viewer');
        $department = OrganizationUnit::create(['organization_id' => $this->organization->id, 'kind' => 'department', 'name' => 'Programs']);
        $office = OrganizationUnit::create(['organization_id' => $this->organization->id, 'kind' => 'office', 'name' => 'Nairobi']);

        $this->as($sa)->patchJson("/api/v1/access/members/{$a->id}/profile", ['department_id' => $office->id])
            ->assertStatus(422)->assertJsonValidationErrors('department_id'); // an office is not a department
        $this->as($sa)->patchJson("/api/v1/access/members/{$a->id}/profile", [
            'department_id' => $department->id, 'office_id' => $office->id, 'job_title' => ' Program Manager ', 'staff_number' => 'TJ-001', 'manager_user_id' => $b->id,
        ])->assertOk()
            ->assertJsonPath('data.department.name', 'Programs')->assertJsonPath('data.office.name', 'Nairobi')
            ->assertJsonPath('data.job_title', 'Program Manager')->assertJsonPath('data.manager.id', $b->id);

        $changes = json_decode($this->audit('profile_updated')->changes, true);
        $this->assertSame('Programs', $changes['department_id']['new']); // names, not ids
        $this->assertSame('TJ-001', $changes['staff_number']['new']);

        $this->as($sa)->patchJson("/api/v1/access/members/{$b->id}/profile", ['staff_number' => 'TJ-001'])
            ->assertStatus(422)->assertJsonValidationErrors('staff_number');
        $this->as($sa)->patchJson("/api/v1/access/members/{$b->id}/profile", ['manager_user_id' => $a->id])
            ->assertStatus(422)->assertJsonValidationErrors('manager_user_id'); // a reports to b: b cannot report to a
        $this->as($sa)->patchJson("/api/v1/access/members/{$b->id}/profile", ['manager_user_id' => $b->id])->assertStatus(422);
        $this->as($sa)->patchJson("/api/v1/access/members/{$b->id}/profile", ['manager_user_id' => $this->orgUser->id])->assertOk(); // the owner can be a manager
    }

    public function test_a_profile_shows_the_last_sign_in_from_the_audit_log(): void
    {
        $member = $this->member('editor');
        DB::table('organization_audit_logs')->insert([
            'organization_id' => $this->organization->id, 'actor_user_id' => $member->id, 'actor_name' => 'X', 'actor_role' => 'editor',
            'action' => 'signed_in', 'subject_type' => 'session', 'created_at' => '2026-12-20 08:30:00',
        ]);

        $at = $this->as($this->orgUser)->getJson("/api/v1/access/members/{$member->id}/profile")->assertOk()->json('data.last_sign_in_at');
        $this->assertStringContainsString('20/12/2026', (string) $at); // shown in the organization's date format (format.dates)

        [, $otherOrganization] = $this->otherOrganization();
        $stranger = $this->member('editor', 'active', $otherOrganization);
        $this->as($this->orgUser)->getJson("/api/v1/access/members/{$stranger->id}/profile")->assertNotFound();
    }

    public function test_the_team_list_gains_access_fields_only_while_the_engine_is_on(): void
    {
        $member = $this->member('editor');
        $department = OrganizationUnit::create(['organization_id' => $this->organization->id, 'kind' => 'department', 'name' => 'M&E']);
        OrganizationMemberProfile::create(['organization_id' => $this->organization->id, 'user_id' => $member->id, 'department_id' => $department->id, 'job_title' => 'M&E Officer']);
        $this->give($member, $this->customRole(['monitoring.view' => 'assignment', 'monitoring.edit' => 'assignment'], 'M&E Officer'), 'programs', [$this->program->id]);

        $row = collect($this->as($this->orgUser)->getJson('/api/v1/organizations/team-members')->assertOk()->json('users'))->firstWhere('id', $member->id);
        $this->assertSame('M&E', $row['access']['department']['name']);
        $this->assertSame('M&E Officer', $row['access']['job_title']);
        $this->assertSame('M&E Officer', $row['access']['extra_roles'][0]['name']);
        $this->assertSame('programs', $row['access']['extra_roles'][0]['scope_type']);

        $this->engineOff();
        $row = collect($this->as($this->orgUser)->getJson('/api/v1/organizations/team-members')->assertOk()->json('users'))->firstWhere('id', $member->id);
        $this->assertArrayNotHasKey('access', $row); // unchanged response while off
        $this->assertSame('editor', $row['role']['name']);
    }

    // ── Offboarding ────────────────────────────────────────────────────────────────────────────────────

    /** An Editor who created a program, reviews an application and holds an extra role */
    private function leaver(): array
    {
        $leaver = $this->member('editor');
        $program = Program::factory()->create(['user_id' => $leaver->id, 'organization_id' => $this->organization->id, 'status' => 'published', 'visible' => 1, 'program_title' => 'Youth Agri Fund']);
        $application = ProgramApplication::factory()->create(['program_id' => $program->id, 'user_id' => $this->applicantUser->id, 'program_owner_id' => $leaver->id, 'status' => 'pending']);
        ReviewerApplicationAssignment::create(['round_id' => $this->round->id, 'reviewer_id' => $leaver->id, 'application_id' => $this->application->id, 'status' => 'assigned', 'assigned_at' => now()]);
        $this->application->update(['round_status' => 'assigned', 'assigned_reviewer_id' => $leaver->id]);
        $this->give($leaver, $this->customRole(['monitoring.view' => 'assignment']), 'organization');
        $leaver->createToken('web');

        return [$leaver, $program, $application];
    }

    public function test_offboarding_moves_open_work_ends_sign_ins_and_keeps_the_account(): void
    {
        [$leaver, $program, $application] = $this->leaver();
        $receiver = $this->member('editor');
        $sa = $this->member('super_admin');

        $preview = $this->as($sa)->getJson("/api/v1/access/members/{$leaver->id}/offboarding")->assertOk()->json('data');
        $this->assertTrue($preview['needs_receiver']);
        $this->assertSame('Youth Agri Fund', $preview['programs'][0]['title']);
        $this->assertSame(1, $preview['open_reviews']);
        $this->assertSame(['Program Manager'], $preview['extra_roles']);

        $this->as($sa)->postJson("/api/v1/access/members/{$leaver->id}/offboard", ['receiver_id' => $receiver->id])
            ->assertStatus(422)->assertJsonValidationErrors('confirm');
        $this->as($sa)->postJson("/api/v1/access/members/{$leaver->id}/offboard", ['confirm' => true])
            ->assertStatus(422)->assertJsonValidationErrors('receiver_id');
        $viewer = $this->member('viewer');
        $this->as($sa)->postJson("/api/v1/access/members/{$leaver->id}/offboard", ['confirm' => true, 'receiver_id' => $viewer->id])
            ->assertStatus(422)->assertJsonValidationErrors('receiver_id'); // a Viewer cannot edit programs
        $this->as($sa)->postJson("/api/v1/access/members/{$leaver->id}/offboard", ['confirm' => true, 'receiver_id' => $leaver->id])->assertStatus(422);

        $this->as($sa)->postJson("/api/v1/access/members/{$leaver->id}/offboard", ['confirm' => true, 'receiver_id' => $receiver->id, 'reason' => 'Contract ended'])
            ->assertOk()->assertJsonPath('data.moved.programs.0', 'Youth Agri Fund')->assertJsonPath('data.moved.reviews_released', 1);

        $this->assertSame($receiver->id, (int) $program->fresh()->user_id);
        $this->assertSame($receiver->id, (int) $application->fresh()->program_owner_id);
        $this->assertSame('submitted', $this->application->fresh()->round_status);
        $this->assertNull($this->application->fresh()->assigned_reviewer_id);
        $this->assertSame(0, ReviewerApplicationAssignment::where('reviewer_id', $leaver->id)->count());
        $this->assertSame(0, AccessRoleAssignment::where('user_id', $leaver->id)->count());
        $this->assertSame('revoked', DB::table('organization_user_roles')->where('user_id', $leaver->id)->value('status'));
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $leaver->id)->count());
        $this->assertDatabaseHas('users', ['id' => $leaver->id]); // the account and its history stay
        $profile = OrganizationMemberProfile::where('user_id', $leaver->id)->first();
        $this->assertNotNull($profile->offboarded_at);
        $this->assertSame('Contract ended', $profile->offboard_reason);
        $this->assertSame($receiver->id, (int) $profile->work_transferred_to);

        $changes = json_decode($this->audit('offboarded')->changes, true);
        $this->assertSame('Youth Agri Fund', $changes['programs']['new']);
        $this->assertSame('Contract ended', $changes['reason']['new']);
        $this->assertSame(['old' => 'active', 'new' => 'offboarded'], $changes['status']);
        Event::assertDispatched(AccessChanged::class, fn (AccessChanged $e) => $e->userId === $leaver->id && $e->signOut);
        Event::assertDispatched(AccessChanged::class, fn (AccessChanged $e) => $e->userId === $receiver->id && ! $e->signOut);

        $this->as($sa)->postJson("/api/v1/access/members/{$leaver->id}/offboard", ['confirm' => true, 'receiver_id' => $receiver->id])
            ->assertStatus(422)->assertJsonPath('errors.code', 'already_offboarded');
    }

    public function test_a_member_with_no_open_work_is_offboarded_without_a_receiver(): void
    {
        $member = $this->member('viewer');
        $this->as($this->orgUser)->postJson("/api/v1/access/members/{$member->id}/offboard", ['confirm' => true])->assertOk();
        $this->assertSame('revoked', DB::table('organization_user_roles')->where('user_id', $member->id)->value('status'));
    }

    public function test_offboarding_keeps_the_safeguards(): void
    {
        $sa = $this->member('super_admin');
        $admin = $this->admin();
        $editor = $this->member('editor');

        $this->as($admin)->postJson("/api/v1/access/members/{$sa->id}/offboard", ['confirm' => true])
            ->assertStatus(403)->assertJsonPath('errors.code', 'super_admin_protected');
        $this->as($sa)->postJson("/api/v1/access/members/{$sa->id}/offboard", ['confirm' => true])
            ->assertStatus(422)->assertJsonPath('errors.code', 'self_change');
        $this->as($editor)->getJson("/api/v1/access/members/{$sa->id}/offboarding")->assertStatus(403);
        $this->as($editor)->postJson("/api/v1/access/members/{$sa->id}/offboard", ['confirm' => true])->assertStatus(403);
        $this->as($sa)->postJson("/api/v1/access/members/{$this->orgUser->id}/offboard", ['confirm' => true])
            ->assertStatus(422)->assertJsonPath('errors.code', 'owner'); // the owner is never offboarded

        // An Admin offboards an Editor
        $this->as($admin)->postJson("/api/v1/access/members/{$editor->id}/offboard", ['confirm' => true])->assertOk();
        $this->assertSame('active', DB::table('organization_user_roles')->where('user_id', $sa->id)->value('status'));
    }

    public function test_giving_access_back_follows_the_rules_for_giving_roles(): void
    {
        $admin = $this->admin();
        $sa = $this->member('super_admin');
        $editor = $this->member('editor');
        $this->as($this->orgUser)->patchJson("/api/v1/organizations/team-members/{$sa->id}/status", ['status' => 'revoked'])->assertOk();
        $this->as($this->orgUser)->postJson("/api/v1/access/members/{$editor->id}/offboard", ['confirm' => true])->assertOk();

        // An Admin cannot bring back a Super Admin (that would give Super Admin), by activating or re-inviting
        $this->as($admin)->patchJson("/api/v1/organizations/team-members/{$sa->id}/status", ['status' => 'active'])
            ->assertForbidden()->assertJsonPath('errors.code', 'super_admin_protected');
        $this->as($admin)->patchJson("/api/v1/organizations/team-members/{$sa->id}/status", ['status' => 'pending'])->assertForbidden();
        $this->assertSame('revoked', DB::table('organization_user_roles')->where('user_id', $sa->id)->value('status'));
        $this->as($this->orgUser)->patchJson("/api/v1/organizations/team-members/{$sa->id}/status", ['status' => 'active'])->assertOk();

        // Bringing back an offboarded Editor clears the offboarded mark; the audit log keeps the story
        $this->as($admin)->patchJson("/api/v1/organizations/team-members/{$editor->id}/status", ['status' => 'active'])->assertOk();
        $this->assertNull(OrganizationMemberProfile::where('user_id', $editor->id)->value('offboarded_at'));
        $this->assertNotNull($this->audit('offboarded'));
    }

    public function test_the_last_super_admin_is_never_removed(): void
    {
        $organizationId = (int) $this->organization->id;
        try {
            DB::transaction(fn () => Safeguards::assertNotLastSuperAdmin($organizationId, (int) $this->orgUser->id)); // the owner alone
            $this->fail('The last Super Admin was removable');
        } catch (AccessRefused $e) {
            $this->assertSame('last_super_admin', $e->reason);
        }

        $sa = $this->member('super_admin');
        DB::transaction(fn () => Safeguards::assertNotLastSuperAdmin($organizationId, (int) $sa->id)); // the owner remains
        $this->assertTrue(Safeguards::holdsSuperAdmin($organizationId, (int) $sa->id));
        DB::table('organization_user_roles')->where('user_id', $sa->id)->update(['status' => 'revoked']);
        $this->assertFalse(Safeguards::holdsSuperAdmin($organizationId, (int) $sa->id)); // a deactivated Super Admin holds nothing
    }

    public function test_changes_are_rate_limited(): void
    {
        config(['access.changes_per_minute' => 2]);
        $sa = $this->member('super_admin');
        $this->as($sa)->postJson('/api/v1/access/units', ['kind' => 'office', 'name' => 'A'])->assertCreated();
        $this->as($sa)->postJson('/api/v1/access/units', ['kind' => 'office', 'name' => 'B'])->assertCreated();
        $this->as($sa)->postJson('/api/v1/access/units', ['kind' => 'office', 'name' => 'C'])->assertStatus(429);
    }
}
