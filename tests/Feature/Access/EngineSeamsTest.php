<?php

namespace Tests\Feature\Access;

use App\Models\Programs\Rounds\ReviewerApplicationAssignment;
use App\Models\Programs\Rounds\RoundReviewer;
use App\Models\Programs\SupplierDirectory;
use Illuminate\Support\Facades\DB;

/**
 * Where the engine meets the existing code, while it is on (and that nothing changes while it is off): Super Admins
 * act for the program's creator (Q-08 b), Business Coaches reach only accepted work (Q-14 b), /users/me carries the
 * person's access (A4), one supplier directory per organization (Q-24), and the Team page's safeguards.
 */
class EngineSeamsTest extends AccessTestCase
{
    public function test_super_admins_act_for_the_programs_creator_only_with_the_engine_on(): void
    {
        $sa = $this->member('super_admin');
        $editor = $this->member('editor');
        $template = ['body_html' => '<p>Well done, you were accepted.</p>'];
        $url = "/api/v1/programs/{$this->program->id}/email-templates/application.accepted";

        $this->as($sa)->patchJson($url, $template)->assertOk();
        $this->as($editor)->patchJson($url, $template)->assertForbidden(); // editors still do not change the creator's emails
        $this->as($this->orgUser)->patchJson($url, $template)->assertOk();

        $this->engineOff();
        $this->as($sa)->patchJson($url, $template)->assertForbidden(); // today: the creator only
        $this->as($this->orgUser)->patchJson($url, $template)->assertOk();
    }

    public function test_a_business_coach_scores_only_work_they_accepted(): void
    {
        $coach = $this->member('internal_reviewer');
        $this->round->update(['review_period_end' => now()->addMonth()]);
        $reviewer = RoundReviewer::create(['round_id' => $this->round->id, 'user_id' => $coach->id]); // invited, not accepted
        ReviewerApplicationAssignment::create(['round_id' => $this->round->id, 'reviewer_id' => $coach->id, 'application_id' => $this->application->id, 'status' => 'assigned', 'assigned_at' => now()]);
        $url = "/api/v1/programs/applications/{$this->application->id}/scores";

        $this->as($coach)->postJson($url, [])->assertForbidden(); // engine on: not accepted yet
        $this->engineOff();
        $this->as($coach)->postJson($url, [])->assertStatus(422); // today: being on the round is enough to reach the form check

        config(['access.enabled' => true]);
        \App\Modules\Access\Features::forget();
        $reviewer->update(['acceptance_status' => 'accepted', 'accepted_at' => now()]);
        $this->as($coach)->postJson($url, [])->assertStatus(422); // accepted: past the access check, to the form check

        // An application of the round that was not given to them
        $other = \App\Models\Programs\ProgramApplication::factory()->create(['program_id' => $this->program->id, 'user_id' => $this->applicantUser->id, 'program_owner_id' => $this->orgUser->id, 'current_round_id' => $this->round->id, 'status' => 'pending', 'round_status' => 'submitted']);
        $this->as($coach)->postJson("/api/v1/programs/applications/{$other->id}/scores", [])->assertForbidden();
    }

    public function test_users_me_carries_the_persons_access_only_while_on(): void
    {
        $member = $this->member('editor');
        $access = $this->as($member)->getJson('/api/v1/users/me')->assertOk()->json('access');
        $this->assertTrue($access['enabled']);
        $this->assertSame('editor', $access['base_role']);
        $this->assertTrue($access['permissions']['programs.edit'] !== null);
        $this->assertArrayNotHasKey('team.view', $access['permissions']);
        $this->assertSame([], $access['programs']);

        // A role for one program: the browser is told which program
        $officer = $this->member('viewer');
        $this->give($officer, $this->customRole(['monitoring.view' => 'assignment', 'monitoring.approve' => 'assignment'], 'M&E Officer'), 'programs', [$this->program->id]);
        $access = $this->as($officer)->getJson('/api/v1/users/me')->assertOk()->json('access');
        $this->assertSame([$this->program->id], $access['programs']['monitoring.approve']);
        $this->assertSame(['programs'], $access['permissions']['monitoring.approve']);
        $this->assertArrayNotHasKey('monitoring.view', $access['programs']); // a Viewer already sees monitoring everywhere

        $this->engineOff();
        $this->assertArrayNotHasKey('access', $this->as($member)->getJson('/api/v1/users/me')->assertOk()->json());
    }

    public function test_one_supplier_directory_per_organization_while_on(): void
    {
        $older = SupplierDirectory::factory()->create(['user_id' => null, 'added_by' => $this->orgUser->id, 'legal_name' => 'Older Supplies Ltd']);
        [$otherOwner] = $this->otherOrganization();
        SupplierDirectory::factory()->create(['user_id' => null, 'added_by' => $otherOwner->id, 'legal_name' => 'Elsewhere Ltd']);
        (require base_path('database/migrations/2026_12_22_000003_seed_access_system_roles.php'))->up(); // fills organization_id
        $this->assertSame((int) $this->organization->id, (int) $older->fresh()->organization_id);

        $editor = $this->member('editor');
        $body = $this->as($editor)->getJson('/api/v1/programs/supplier-directory')->assertOk()->getContent();
        $this->assertStringContainsString('Older Supplies Ltd', $body);
        $this->assertStringNotContainsString('Elsewhere Ltd', $body);

        $this->engineOff();
        $body = $this->as($editor)->getJson('/api/v1/programs/supplier-directory')->assertOk()->getContent();
        $this->assertStringNotContainsString('Older Supplies Ltd', $body); // today: each person's own list
    }

    public function test_the_team_page_keeps_the_safeguards(): void
    {
        $admin = $this->admin();
        $sa = $this->member('super_admin');
        $editor = $this->member('editor');

        // An Admin manages the team, but never a Super Admin, and never makes one
        $this->as($admin)->deleteJson("/api/v1/organizations/team-members/{$sa->id}")->assertForbidden()->assertJsonPath('errors.code', 'super_admin_protected');
        $this->as($admin)->patchJson("/api/v1/organizations/team-members/{$sa->id}/status", ['status' => 'revoked'])->assertForbidden();
        $this->as($admin)->postJson('/api/v1/programs/update-user', ['id' => $editor->id, 'role_id' => 10001])->assertForbidden();
        $this->as($admin)->postJson('/api/v1/register/org-team-member', [
            'user_type_id' => 4, 'organization_id' => $this->organization->id, 'role_id' => 10001,
            'email' => 'new.sa@example.com', 'first_name' => 'New', 'last_name' => 'Admin',
        ])->assertForbidden();
        $this->assertSame('active', DB::table('organization_user_roles')->where('user_id', $sa->id)->value('status'));

        $this->as($admin)->postJson('/api/v1/programs/update-user', ['id' => $editor->id, 'role_id' => 10003])->assertOk(); // Editor to Viewer
        $this->as($admin)->patchJson("/api/v1/organizations/team-members/{$editor->id}/status", ['status' => 'revoked'])->assertOk();
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $editor->id)->count());

        // Nobody changes their own access; a Viewer manages nothing
        $this->as($sa)->postJson('/api/v1/programs/update-user', ['id' => $sa->id, 'role_id' => 10002])->assertStatus(422);
        $viewer = $this->member('viewer');
        $this->as($viewer)->deleteJson("/api/v1/organizations/team-members/{$admin->id}")->assertForbidden();
        $this->as($viewer)->getJson('/api/v1/organizations/team-members')->assertForbidden();
    }

    public function test_money_follows_the_wallet_permissions(): void
    {
        $editor = $this->member('editor');
        $sa = $this->member('super_admin');
        $this->as($editor)->postJson('/api/v1/programs/organization-wallet/deposit', [])->assertForbidden();
        $this->as($sa)->postJson('/api/v1/programs/organization-wallet/deposit', [])->assertStatus(422); // allowed: on to the form check

        $role = $this->customRole(['wallet.view' => 'organization', 'wallet.deposit' => 'organization'], 'Finance Manager');
        $finance = $this->member('viewer');
        $this->give($finance, $role);
        $this->as($finance)->postJson('/api/v1/programs/organization-wallet/deposit', [])->assertStatus(422);
        $this->as($finance)->postJson('/api/v1/programs/organization-wallet/withdraw', [])->assertForbidden(); // not given
        $this->assertDatabaseHas('organization_audit_logs', ['actor_user_id' => $finance->id, 'action' => 'access_refused']);
    }
}
