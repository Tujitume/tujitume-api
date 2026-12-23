<?php

namespace Tests\Feature\Delegation;

use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\Events\AccessChanged;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\SystemRoles;
use App\Modules\Access\Versions;
use App\Modules\Delegation\Models\Delegation;
use App\Modules\Delegation\Support\DelegatedAccess;
use Illuminate\Support\Facades\Event;

/** Temporary delegation: create, accept or reject, works only for its period and scope, early reclaim, safeguards. */
class DelegationApiTest extends DelegationTestCase
{
    public function test_guests_the_module_off_and_the_engine_off(): void
    {
        $this->getJson('/api/v1/delegation/mine')->assertUnauthorized();

        $this->moduleOff('delegation');
        $this->as($this->manager)->getJson('/api/v1/delegation/mine')->assertNotFound()->assertJsonPath('errors.code', 'module_off');

        $this->moduleOn('delegation');
        $this->engineOff();
        $this->as($this->manager)->getJson('/api/v1/delegation/mine')->assertNotFound();
    }

    public function test_creating_needs_delegation_create(): void
    {
        $this->as($this->colleague)->getJson('/api/v1/delegation/options')->assertForbidden();
        $this->temporary(['to_user_id' => $this->manager->id], $this->colleague)->assertForbidden();
        $this->as($this->colleague)->getJson('/api/v1/delegation')->assertForbidden();
        // Their own list is theirs, whatever they hold
        $this->as($this->colleague)->getJson('/api/v1/delegation/mine')->assertOk()->assertJsonPath('data.incoming', []);
    }

    public function test_the_options_list_my_roles_programs_people_and_approval_tasks(): void
    {
        $data = $this->as($this->manager)->getJson('/api/v1/delegation/options')->assertOk()->json('data');
        $this->assertSame('Program Manager', $data['roles'][0]['name']);
        $this->assertSame('programs', $data['roles'][0]['scope_type']);
        $this->assertEqualsCanonicalizing([(int) $this->program->id, (int) $this->programB->id], array_column($data['roles'][0]['programs'], 'id'));
        $this->assertContains((int) $this->colleague->id, array_column($data['people'], 'id'));
        $this->assertNotContains((int) $this->manager->id, array_column($data['people'], 'id'));
        $this->assertNotContains((int) $this->orgUser->id, array_column($data['people'], 'id'), 'the owner already holds everything');
        $this->assertArrayHasKey('tasks', $data['approvals']);
    }

    public function test_a_program_manager_delegates_program_a_for_two_weeks(): void
    {
        $id = $this->temporary()->assertCreated()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.kind', 'temporary')
            ->assertJsonPath('data.programs.0.id', (int) $this->program->id)->assertJsonPath('data.roles.0.name', 'Program Manager')
            ->json('data.id');

        // Nothing passes on before the answer
        $this->assertFalse($this->canEdit($this->colleague, $this->program));
        $this->assertDatabaseHas('notifications', ['receiver_id' => $this->colleague->id, 'link' => 'dashboard.programOrg.delegations']);
        $this->as($this->colleague)->getJson('/api/v1/delegation/mine')->assertOk()
            ->assertJsonPath('data.incoming.0.id', $id)->assertJsonPath('data.incoming.0.can.accept', true);
        $pending = (new \App\Service\Pending\PendingTasks())->for($this->colleague->fresh());
        $this->assertContains('delegation.request', collect($pending['groups'])->pluck('items')->flatten(1)->pluck('type')->all());

        $before = Versions::current((int) $this->colleague->id);
        $this->accept($id)->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.effective', true);
        $this->assertGreaterThan($before, Versions::current((int) $this->colleague->id));
        Event::assertDispatched(AccessChanged::class, fn ($e) => $e->userId === (int) $this->colleague->id && ! $e->signOut);

        // The colleague now edits program A, not program B; the manager keeps both
        $this->assertTrue($this->canEdit($this->colleague, $this->program));
        $this->assertFalse($this->canEdit($this->colleague, $this->programB));
        $this->assertTrue($this->canEdit($this->manager, $this->program));
        $me = $this->as($this->colleague)->getJson('/api/v1/access/me')->assertOk()->json('data');
        $this->assertSame([(int) $this->program->id], $me['programs']['programs.edit']);
        $this->assertDatabaseHas('notifications', ['receiver_id' => $this->manager->id, 'link' => 'dashboard.programOrg.delegations']);

        $created = OrganizationAuditLog::where('action', 'delegation_created')->firstOrFail();
        $this->assertSame('delegation', $created->subject_type);
        $this->assertSame('temporary', $created->changes['kind']['new']);
        $this->assertStringContainsString($this->program->program_title, $created->changes['scope']['new']);
        $accepted = OrganizationAuditLog::where('action', 'delegation_accepted')->firstOrFail();
        $this->assertSame(['old' => 'pending', 'new' => 'active'], $accepted->changes['status']);

        // History: its audit entries, in order
        $history = $this->as($this->manager)->getJson("/api/v1/delegation/{$id}")->assertOk()->json('data.history');
        $this->assertSame(['delegation_created', 'delegation_accepted'], array_column($history, 'action'));
    }

    public function test_reclaiming_early_returns_the_access_at_once(): void
    {
        $id = $this->temporary()->json('data.id');
        $this->accept($id);
        $this->assertTrue($this->canEdit($this->colleague, $this->program));

        // The recipient cannot take it back; the delegator can
        $this->as($this->colleague)->postJson("/api/v1/delegation/{$id}/reclaim")->assertForbidden();
        $this->as($this->manager)->postJson("/api/v1/delegation/{$id}/reclaim", ['reason' => 'Back early'])
            ->assertOk()->assertJsonPath('data.status', 'reclaimed')->assertJsonPath('data.end_reason', 'reclaimed');
        $this->assertFalse($this->canEdit($this->colleague, $this->program));
        $log = OrganizationAuditLog::where('action', 'delegation_reclaimed')->firstOrFail();
        $this->assertSame(['old' => 'active', 'new' => 'reclaimed'], $log->changes['status']);
        $this->assertSame('Back early', $log->changes['reason']['new']);

        $this->as($this->manager)->postJson("/api/v1/delegation/{$id}/reclaim")->assertUnprocessable()->assertJsonPath('errors.code', 'not_open');
    }

    public function test_it_ends_by_itself_at_its_end_date_and_the_sweep_is_idempotent(): void
    {
        $id = $this->temporary()->json('data.id');
        $this->accept($id);
        $this->assertTrue($this->canEdit($this->colleague, $this->program));

        $this->travel(15)->days();
        // Already gone before the sweep runs: the engine's cache key follows the clock
        $this->assertFalse($this->canEdit($this->colleague, $this->program));

        $this->artisan('delegation:sweep')->assertSuccessful();
        $this->assertSame('expired', Delegation::find($id)->status);
        $this->assertSame(1, OrganizationAuditLog::where('action', 'delegation_expired')->count());
        $this->assertDatabaseHas('notifications', ['receiver_id' => $this->colleague->id, 'text' => 'A delegation to you has ended. The responsibilities are back with '.\App\Modules\Delegation\Support\Notifier::name($this->manager).'.']);

        $this->artisan('delegation:sweep')->assertSuccessful();
        $this->assertSame(1, OrganizationAuditLog::where('action', 'delegation_expired')->count(), 'a second run changes nothing');
    }

    public function test_a_delegation_accepted_before_its_start_works_from_its_start(): void
    {
        $id = $this->temporary(['starts_at' => now()->addDays(3)->toDateTimeString(), 'ends_at' => now()->addDays(10)->toDateTimeString()])->json('data.id');
        $this->accept($id)->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.effective', false);
        $this->assertFalse($this->canEdit($this->colleague, $this->program));

        $this->travel(4)->days();
        $this->assertTrue($this->canEdit($this->colleague, $this->program));
        $this->artisan('delegation:sweep')->assertSuccessful();
        $this->assertNotNull(Delegation::find($id)->started_at);
        $this->assertSame(1, OrganizationAuditLog::where('action', 'delegation_started')->count());
    }

    public function test_rejecting_and_only_the_recipient_answers(): void
    {
        $id = $this->temporary()->json('data.id');
        $this->accept($id, $this->manager)->assertForbidden()->assertJsonPath('errors.code', 'not_recipient');
        $this->as($this->colleague)->postJson("/api/v1/delegation/{$id}/reject", ['note' => 'I am away too'])
            ->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.decision_note', 'I am away too');
        $this->accept($id)->assertUnprocessable()->assertJsonPath('errors.code', 'not_pending');
        $this->assertFalse($this->canEdit($this->colleague, $this->program));
        $log = OrganizationAuditLog::where('action', 'delegation_rejected')->firstOrFail();
        $this->assertSame(['old' => 'pending', 'new' => 'rejected'], $log->changes['status']);
        $this->assertDatabaseHas('notifications', ['receiver_id' => $this->manager->id, 'text' => \App\Modules\Delegation\Support\Notifier::name($this->colleague).' rejected your delegation. Reason: I am away too']);
    }

    public function test_cancelling_a_pending_request(): void
    {
        $id = $this->temporary()->json('data.id');
        $this->as($this->manager)->postJson("/api/v1/delegation/{$id}/reclaim")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->accept($id)->assertUnprocessable()->assertJsonPath('errors.code', 'not_pending');
        $this->assertSame(1, OrganizationAuditLog::where('action', 'delegation_cancelled')->count());
    }

    public function test_no_escalation_only_what_you_hold_inside_its_scope(): void
    {
        $other = $this->customRole(['programs.view' => 'organization', 'programs.delete' => 'organization'], 'Deleter');
        $this->temporary(['role_ids' => [$other->id]])->assertUnprocessable()->assertJsonPath('errors.code', 'not_held');

        $programC = $this->secondProgram();
        $this->temporary(['program_ids' => [(int) $programC->id]])->assertForbidden()->assertJsonPath('errors.code', 'outside_scope');
        $this->temporary(['scope_type' => 'organization', 'program_ids' => []])->assertForbidden()->assertJsonPath('errors.code', 'outside_scope');

        $this->temporary(['to_user_id' => $this->manager->id])->assertUnprocessable()->assertJsonPath('errors.code', 'self_change');
        $this->temporary(['to_user_id' => $this->orgUser->id])->assertUnprocessable()->assertJsonPath('errors.code', 'owner');
        $this->temporary(['role_ids' => [], 'include_approvals' => false])->assertUnprocessable()->assertJsonPath('errors.code', 'nothing_to_delegate');
        $this->temporary(['ends_at' => now()->subDay()->toDateTimeString()])->assertUnprocessable();
        $this->temporary(['ends_at' => now()->addDays(400)->toDateTimeString()])->assertUnprocessable()->assertJsonPath('errors.code', 'invalid');
        $this->temporary(['kind' => 'forever'])->assertUnprocessable()->assertJsonValidationErrors('kind');

        $ended = $this->member('viewer', 'revoked');
        $this->temporary(['to_user_id' => $ended->id])->assertUnprocessable()->assertJsonPath('errors.code', 'member_ended');
    }

    public function test_super_admin_is_never_delegated_and_admins_cannot_delegate_to_a_super_admin(): void
    {
        $superAdmin = $this->member('viewer');
        $this->give($superAdmin, $this->systemRole(SystemRoles::SUPER_ADMIN));
        $this->as($superAdmin)->postJson('/api/v1/delegation', [
            'to_user_id' => $this->colleague->id, 'kind' => 'temporary', 'ends_at' => now()->addDays(5)->toDateTimeString(),
            'scope_type' => 'organization', 'role_ids' => [$this->systemRole(SystemRoles::SUPER_ADMIN)->id],
        ])->assertForbidden()->assertJsonPath('errors.code', 'super_admin_protected');

        $admin = $this->admin();
        $this->as($admin)->postJson('/api/v1/delegation', [
            'to_user_id' => $superAdmin->id, 'kind' => 'temporary', 'ends_at' => now()->addDays(5)->toDateTimeString(),
            'scope_type' => 'organization', 'role_ids' => [$this->systemRole(SystemRoles::ADMIN)->id],
        ])->assertForbidden()->assertJsonPath('errors.code', 'super_admin_protected');

        // Admin (a system role) goes for the whole organization only
        $this->as($admin)->postJson('/api/v1/delegation', [
            'to_user_id' => $this->colleague->id, 'kind' => 'temporary', 'ends_at' => now()->addDays(5)->toDateTimeString(),
            'scope_type' => 'programs', 'program_ids' => [(int) $this->program->id], 'role_ids' => [$this->systemRole(SystemRoles::ADMIN)->id],
        ])->assertUnprocessable()->assertJsonPath('errors.code', 'invalid');
    }

    public function test_the_delegated_access_stops_when_the_delegator_loses_the_role(): void
    {
        $id = $this->temporary()->json('data.id');
        $this->accept($id);
        $this->assertTrue($this->canEdit($this->colleague, $this->program));

        // An admin takes the Program Manager role from the delegator: nothing is left to pass on
        $this->as($this->orgUser)->deleteJson("/api/v1/access/members/{$this->manager->id}/roles/{$this->pmAssignment->id}")->assertOk();
        $this->assertFalse($this->canEdit($this->colleague, $this->program));
        $this->assertSame([], DelegatedAccess::rolesFor($this->colleague->fresh(), (int) $this->organization->id));
    }

    public function test_switching_the_module_off_stops_the_delegated_access(): void
    {
        $id = $this->temporary()->json('data.id');
        $this->accept($id);
        $this->assertTrue($this->canEdit($this->colleague, $this->program));
        \App\Modules\Access\Modules::switch((int) $this->organization->id, 'delegation', false, null);
        $this->assertFalse($this->canEdit($this->colleague, $this->program));
    }

    public function test_another_organizations_delegation_is_not_found(): void
    {
        $id = $this->temporary()->json('data.id');
        [$owner, $organization] = $this->otherOrganization();
        $this->moduleOn('delegation', $organization);
        $this->as($owner)->getJson("/api/v1/delegation/{$id}")->assertNotFound();
        $this->as($owner)->postJson("/api/v1/delegation/{$id}/accept")->assertNotFound();
        $this->as($owner)->postJson("/api/v1/delegation/{$id}/reclaim")->assertNotFound();
        $this->as($owner)->getJson('/api/v1/delegation')->assertOk()->assertJsonPath('data.items', []);

        // A member of the other organization is not a possible recipient
        $stranger = $this->member('viewer', 'active', $organization);
        $this->temporary(['to_user_id' => $stranger->id])->assertNotFound();
        // Someone in my organization who is not one of its two people, without delegation.view
        $this->as($this->member('editor'))->getJson("/api/v1/delegation/{$id}")->assertNotFound();
    }

    public function test_the_organization_list_and_admins_ending_a_delegation(): void
    {
        $id = $this->temporary()->json('data.id');
        $this->accept($id);
        $admin = $this->admin();
        $this->as($admin)->getJson('/api/v1/delegation?status=active')->assertOk()->assertJsonPath('data.items.0.id', $id)
            ->assertJsonPath('data.items.0.can.reclaim', true);
        $this->as($admin)->postJson("/api/v1/delegation/{$id}/reclaim")->assertOk()->assertJsonPath('data.status', 'reclaimed');
        $this->assertDatabaseHas('notifications', ['receiver_id' => $this->manager->id, 'text' => \App\Modules\Delegation\Support\Notifier::name($admin).' ended your delegation.']);
        $this->assertFalse($this->canEdit($this->colleague, $this->program));
    }

    public function test_the_approvals_resolver_answers_the_working_delegate_in_its_scope(): void
    {
        $org = (int) $this->organization->id;
        $this->assertNull(DelegatedAccess::delegateFor((int) $this->manager->id, $org, 'funding.approve', (int) $this->program->id));
        $id = $this->temporary()->json('data.id');
        $this->assertNull(DelegatedAccess::delegateFor((int) $this->manager->id, $org, 'funding.approve', (int) $this->program->id), 'not before acceptance');
        $this->accept($id);

        $this->assertSame((int) $this->colleague->id, DelegatedAccess::delegateFor((int) $this->manager->id, $org, 'funding.approve', (int) $this->program->id));
        $this->assertNull(DelegatedAccess::delegateFor((int) $this->manager->id, $org, 'funding.approve', (int) $this->programB->id), 'outside its programs');
        $this->assertNull(DelegatedAccess::delegateFor((int) $this->manager->id, $org, 'team.edit', null), 'organization-wide work needs an organization delegation');

        $this->as($this->manager)->postJson("/api/v1/delegation/{$id}/reclaim");
        $this->assertNull(DelegatedAccess::delegateFor((int) $this->manager->id, $org, 'funding.approve', (int) $this->program->id));

        // Without approvals, nobody decides for them
        $second = $this->temporary(['include_approvals' => false])->json('data.id');
        $this->accept($second);
        $this->assertNull(DelegatedAccess::delegateFor((int) $this->manager->id, $org, 'funding.approve', (int) $this->program->id));
    }

    public function test_the_approvals_module_asks_this_resolver(): void
    {
        if (! class_exists(\App\Modules\Approvals\ApprovalGate::class)) {
            $this->markTestSkipped('The Approvals module is not there');
        }
        $this->assertTrue(\App\Modules\Approvals\ApprovalGate::hasDelegateResolver());
        $this->accept($this->temporary()->json('data.id'));
        $this->assertSame((int) $this->colleague->id, \App\Modules\Approvals\ApprovalGate::delegateOf((int) $this->manager->id, (int) $this->organization->id, 'funding.approve', (int) $this->program->id));
        $this->assertNull(\App\Modules\Approvals\ApprovalGate::delegateOf((int) $this->manager->id, (int) $this->organization->id, 'funding.approve', (int) $this->programB->id));
    }

    public function test_cohort_scope_passes_on_the_cohorts_only(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('cohorts')) {
            $this->markTestSkipped('Cohort Management tables are not there');
        }
        $this->moduleOn('cohorts'); // a cohort scope reaches nothing while Cohort Management is off
        $cohortA = \Illuminate\Support\Facades\DB::table('cohorts')->insertGetId([
            'organization_id' => $this->organization->id, 'program_id' => $this->program->id, 'name' => 'Cohort A', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = $this->temporary(['scope_type' => 'cohorts', 'program_ids' => [], 'cohort_ids' => [$cohortA]])->assertCreated()
            ->assertJsonPath('data.cohorts.0.name', 'Cohort A')->json('data.id');
        $this->accept($id);
        AccessEngine::forgetMemo();
        $scope = AccessEngine::scopeOf($this->colleague->fresh(), 'programs.edit');
        $this->assertSame([$cohortA], $scope['cohorts']);
        $this->assertSame([], $scope['programs']);
        $this->assertSame((int) $this->colleague->id, DelegatedAccess::delegateFor((int) $this->manager->id, (int) $this->organization->id, 'funding.approve', (int) $this->program->id));

        // Another organization's cohort cannot be chosen
        [, $organization, $theirProgram] = $this->otherOrganization();
        $theirs = \Illuminate\Support\Facades\DB::table('cohorts')->insertGetId([
            'organization_id' => $organization->id, 'program_id' => $theirProgram->id, 'name' => 'Theirs', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->temporary(['scope_type' => 'cohorts', 'program_ids' => [], 'cohort_ids' => [$theirs]])->assertUnprocessable()->assertJsonPath('errors.code', 'not_found');
    }

    public function test_the_sweep_expires_unanswered_requests_and_ends_when_someone_leaves(): void
    {
        $unanswered = $this->temporary(['ends_at' => now()->addDays(2)->toDateTimeString()])->json('data.id');
        $working = $this->temporary()->json('data.id');
        $this->accept($working);

        $this->travel(3)->days();
        \Illuminate\Support\Facades\DB::table('organization_user_roles')->where('user_id', $this->colleague->id)->update(['status' => 'revoked']);
        $this->artisan('delegation:sweep')->assertSuccessful();

        $this->assertSame('expired', Delegation::find($unanswered)->status);
        $this->assertSame('not_answered', Delegation::find($unanswered)->end_reason);
        $this->assertSame('ended', Delegation::find($working)->status);
        $this->assertSame('member_left', Delegation::find($working)->end_reason);
        $this->assertSame(1, OrganizationAuditLog::where('action', 'delegation_ended')->count());
    }

    public function test_the_extra_roles_table_is_untouched_by_a_temporary_delegation(): void
    {
        $count = AccessRoleAssignment::count();
        $id = $this->temporary()->json('data.id');
        $this->accept($id);
        $this->assertSame($count, AccessRoleAssignment::count());
        $this->as($this->orgUser)->getJson("/api/v1/access/members/{$this->colleague->id}/roles")->assertOk();
    }
}
