<?php

namespace Tests\Feature\Cohorts;

use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\BrowserAccess;
use App\Modules\Access\Events\AccessChanged;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\Modules;
use App\Modules\Access\SystemRoles;
use App\Modules\Access\Versions;
use App\Modules\Cohorts\Models\CohortMember;
use Illuminate\Support\Facades\Event;

/**
 * The access engine's cohort scope (Q-02): a role given for some cohorts reaches those cohorts, their members' records
 * and the members' deal room workspaces, and the cohort's program for views only; nothing else of the program. No
 * self-escalation, the owner and Super Admins protected, cohort staff through the cohort page, the browser's copy, and
 * everything ignored while Cohort Management is off.
 */
class CohortScopeTest extends CohortTestCase
{
    /** A Business Coach (no staff permissions in Cohort Management by their base role) holding a cohort lead role for $cohortIds */
    private function lead(array $cohortIds, ?array $permissions = null)
    {
        $person = $this->member('internal_reviewer');
        $role = $this->customRole($permissions ?? [
            'cohorts.view' => 'assignment', 'cohorts.edit' => 'assignment', 'cohorts.assign' => 'assignment',
            'applications.view' => 'assignment', 'funding.view' => 'assignment', 'programs.view' => 'assignment',
        ], 'Cohort lead '.uniqid());
        $this->give($person, $role, 'cohorts', $cohortIds);

        return [$person->fresh(), $role];
    }

    public function test_a_role_given_for_a_cohort_through_the_access_api_is_audited_and_applies_at_once(): void
    {
        $cohort = $this->cohort(['name' => 'Alpha']);
        $person = $this->member('viewer');
        $role = $this->customRole(['cohorts.view' => 'assignment', 'cohorts.edit' => 'assignment'], 'Cohort manager');
        $before = Versions::current((int) $person->id);

        $this->as($this->orgUser)->postJson("/api/v1/access/members/{$person->id}/roles", ['role_id' => $role->id, 'scope_type' => 'cohorts'])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'invalid');
        [, $theirOrganization, $theirProgram] = $this->otherOrganization();
        $theirs = $this->cohort(['organization_id' => $theirOrganization->id], $theirProgram);
        $this->postJson("/api/v1/access/members/{$person->id}/roles", ['role_id' => $role->id, 'scope_type' => 'cohorts', 'cohort_ids' => [$theirs->id]])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'not_found');
        $this->postJson("/api/v1/access/members/{$person->id}/roles", ['role_id' => $this->systemRole(SystemRoles::ADMIN)->id, 'scope_type' => 'cohorts', 'cohort_ids' => [$cohort->id]])
            ->assertUnprocessable();

        $this->postJson("/api/v1/access/members/{$person->id}/roles", ['role_id' => $role->id, 'scope_type' => 'cohorts', 'cohort_ids' => [$cohort->id]])
            ->assertCreated()->assertJsonPath('data.scope_type', 'cohorts')
            ->assertJsonPath('data.cohorts.0.id', $cohort->id)->assertJsonPath('data.cohorts.0.name', 'Alpha');

        $log = OrganizationAuditLog::where('action', 'role_given')->latest('id')->firstOrFail();
        $this->assertSame(['old' => null, 'new' => 'cohorts: Alpha'], $log->changes['scope']);
        $this->assertGreaterThan($before, Versions::current((int) $person->id));
        Event::assertDispatched(AccessChanged::class, fn ($e) => $e->userId === (int) $person->id);

        // The browser learns which cohorts (like programs)
        $me = $this->as($person)->getJson('/api/v1/access/me')->assertOk();
        $this->assertSame(['cohorts.edit' => [(int) $cohort->id]], $me->json('data.cohorts'));
        $this->assertSame(['cohorts'], $me->json('data.permissions')['cohorts.edit']);
        $this->assertSame(['organization', 'cohorts'], $me->json('data.permissions')['cohorts.view'], 'a Viewer already sees every cohort');
    }

    public function test_a_cohort_role_reaches_its_cohort_its_members_and_the_program_for_views_only(): void
    {
        $alpha = $this->cohort();
        $beta = $this->cohort();
        $this->as($this->orgUser)->addVia($alpha, [$this->application->id])->assertCreated();
        $outsider = $this->applicationWith();
        $this->addVia($beta, [$outsider->id])->assertCreated();
        $loose = $this->applicationWith(); // in no cohort
        [$lead] = $this->lead([$alpha->id]);

        $this->assertTrue(AccessEngine::can($lead, 'cohorts.edit', $alpha));
        $this->assertFalse(AccessEngine::can($lead, 'cohorts.edit', $beta));
        $this->assertTrue(AccessEngine::can($lead, 'cohorts.view', CohortMember::where('cohort_id', $alpha->id)->first()));
        $this->assertTrue(AccessEngine::can($lead, 'applications.view', $this->application));
        $this->assertFalse(AccessEngine::can($lead, 'applications.view', $outsider));
        $this->assertFalse(AccessEngine::can($lead, 'applications.view', $loose));
        $this->assertTrue(AccessEngine::can($lead, 'programs.view', $this->program), 'the cohort\'s program, to view');
        $this->assertFalse(AccessEngine::can($lead, 'cohorts.edit', $this->program), 'never the program itself to change');
        $this->assertFalse(AccessEngine::can($lead, 'programs.view', $this->secondProgram()));

        // Program-wide lists and the program team stay closed
        $this->assertSame([], AccessEngine::programIds($lead, 'applications.view'));
        $this->assertSame([], AccessEngine::teamProgramIds($lead));
        $this->assertFalse(AccessEngine::onTeamOf($lead, $this->program));
        $this->assertSame([(int) $this->program->id], AccessEngine::cohortProgramIds($lead, 'cohorts.view'));

        // The cohort pages
        $this->as($lead)->getJson('/api/v1/cohorts')->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $alpha->id)
            ->assertJsonPath('data.items.0.can.delete', false)->assertJsonPath('data.items.0.can.edit', true);
        $this->as($lead)->getJson('/api/v1/cohorts/programs')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.can_create', false);
        $this->as($lead)->getJson("/api/v1/cohorts/{$beta->id}")->assertNotFound();
        $this->as($lead)->postJson('/api/v1/cohorts', ['program_id' => $this->program->id, 'name' => 'Mine'])->assertForbidden();
        $this->as($lead)->getJson("/api/v1/cohorts/{$alpha->id}/members")->assertOk()->assertJsonCount(1, 'data.items');

        // Moving into a cohort they do not reach: not found
        $member = CohortMember::where('cohort_id', $alpha->id)->first();
        $this->as($lead)->postJson("/api/v1/cohorts/{$alpha->id}/members/{$member->id}/move", ['to_cohort_id' => $beta->id])->assertNotFound();

        // The member's deal room workspace opens; another application's does not
        $this->as($lead)->getJson("/api/v1/programs/dealroom/applications/{$this->application->id}")->assertOk()
            ->assertJsonPath('application.id', $this->application->id);
        $this->as($lead)->getJson("/api/v1/programs/dealroom/applications/{$outsider->id}")->assertForbidden();
        $this->as($lead)->getJson("/api/v1/programs/dealroom/applications/{$loose->id}")->assertForbidden();
        // A program-wide page is not theirs
        $this->as($lead)->getJson("/api/v1/programs/{$this->program->id}/applications/awarded")->assertForbidden();

        // A member who leaves takes the reach with them
        $this->as($this->orgUser)->postJson("/api/v1/cohorts/{$alpha->id}/members/{$member->id}/remove", ['reason' => 'Moved away'])->assertOk();
        $this->assertFalse(AccessEngine::can($lead->fresh(), 'applications.view', $this->application->fresh()));
    }

    public function test_cohort_reach_is_ignored_while_cohort_management_is_off(): void
    {
        $alpha = $this->cohort();
        $this->as($this->orgUser)->addVia($alpha, [$this->application->id])->assertCreated();
        [$lead] = $this->lead([$alpha->id]);
        $this->assertTrue(AccessEngine::holds($lead, 'cohorts.view'));

        Modules::switch((int) $this->organization->id, 'cohorts', false, null);
        AccessEngine::forgetMemo();
        $this->assertFalse(AccessEngine::holds($lead, 'cohorts.view'));
        $this->assertFalse(AccessEngine::can($lead, 'applications.view', $this->application));
        $this->assertTrue(AccessEngine::scopeOf($lead, 'cohorts.view')['none']);
        $access = BrowserAccess::for($lead);
        $this->assertSame([], (array) $access['cohorts']);
        $this->assertArrayNotHasKey('cohorts.view', (array) $access['permissions']);
        $this->as($lead)->getJson("/api/v1/programs/dealroom/applications/{$this->application->id}")->assertForbidden();

        // And a cohorts scope cannot be given
        $person = $this->member('viewer');
        $this->as($this->orgUser)->postJson("/api/v1/access/members/{$person->id}/roles", [
            'role_id' => $this->customRole(['cohorts.view' => 'assignment'], 'Later')->id, 'scope_type' => 'cohorts', 'cohort_ids' => [$alpha->id],
        ])->assertUnprocessable()->assertJsonPath('errors.code', 'invalid');
    }

    public function test_cohort_staff_from_the_cohort_page_with_notices_and_audit(): void
    {
        $alpha = $this->cohort(['name' => 'Alpha']);
        $beta = $this->cohort(['name' => 'Beta']);
        $person = $this->member('viewer');
        $role = $this->customRole(['cohorts.view' => 'assignment', 'applications.view' => 'assignment'], 'Facilitator');
        $editor = $this->member('editor');

        $this->as($editor)->getJson("/api/v1/cohorts/{$alpha->id}/staff/options")->assertOk()
            ->assertJsonFragment(['id' => $person->id])
            ->assertJsonMissing(['id' => $this->orgUser->id, 'email' => $this->orgUser->email])
            ->assertJsonPath('data.roles.0.name', 'Facilitator')->assertJsonPath('data.roles.0.can_give', true);

        $this->as($editor)->postJson("/api/v1/cohorts/{$alpha->id}/staff", ['user_id' => $person->id, 'role_id' => $role->id])->assertCreated()
            ->assertJsonPath('data.cohort_ids', [$alpha->id])->assertJsonPath('data.role.name', 'Facilitator');
        $this->assertDatabaseHas('notifications', ['receiver_id' => $person->id, 'link' => 'dashboard.programOrg.cohorts']);
        // The same role for a second cohort joins the same assignment
        $this->as($editor)->postJson("/api/v1/cohorts/{$beta->id}/staff", ['user_id' => $person->id, 'role_id' => $role->id])->assertCreated()
            ->assertJsonPath('data.cohort_ids', [$alpha->id, $beta->id]);
        $this->as($editor)->postJson("/api/v1/cohorts/{$beta->id}/staff", ['user_id' => $person->id, 'role_id' => $role->id])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'duplicate');
        $this->assertSame(['old' => 'cohorts: Alpha', 'new' => 'cohorts: Alpha, Beta'], OrganizationAuditLog::where('action', 'role_changed')->latest('id')->first()->changes['scope']);

        $this->as($this->member('viewer'))->getJson("/api/v1/cohorts/{$alpha->id}/staff")->assertOk()->assertJsonPath('data.items.0.user.id', $person->id);
        $this->as($this->member('viewer'))->postJson("/api/v1/cohorts/{$alpha->id}/staff", ['user_id' => $person->id, 'role_id' => $role->id])->assertForbidden();

        // System roles and roles held for the organization are refused
        $this->as($editor)->postJson("/api/v1/cohorts/{$alpha->id}/staff", ['user_id' => $person->id, 'role_id' => $this->systemRole(SystemRoles::ADMIN)->id])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'system_role');
        $wide = $this->customRole(['cohorts.view' => 'assignment'], 'Wide');
        $this->give($person, $wide);
        $this->as($editor)->postJson("/api/v1/cohorts/{$alpha->id}/staff", ['user_id' => $person->id, 'role_id' => $wide->id])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'duplicate');

        // Taking one cohort keeps the other; the last one takes the role
        $assignment = AccessRoleAssignment::where('user_id', $person->id)->where('access_role_id', $role->id)->firstOrFail();
        $this->as($editor)->deleteJson("/api/v1/cohorts/{$alpha->id}/staff/{$assignment->id}")->assertOk();
        $this->assertSame([(int) $beta->id], $assignment->fresh()->load('targets')->targetIds());
        $this->as($editor)->deleteJson("/api/v1/cohorts/{$alpha->id}/staff/{$assignment->id}")->assertNotFound();
        $this->as($editor)->deleteJson("/api/v1/cohorts/{$beta->id}/staff/{$assignment->id}")->assertOk();
        $this->assertNull($assignment->fresh());
        $this->assertDatabaseHas('organization_audit_logs', ['action' => 'role_taken', 'subject_id' => $person->id]);
    }

    public function test_no_self_escalation_and_the_protected_people_for_cohort_staff(): void
    {
        $alpha = $this->cohort();
        $beta = $this->cohort();
        [$lead] = $this->lead([$alpha->id]);
        $person = $this->member('viewer');

        // The lead gives only what they hold for that cohort
        $small = $this->customRole(['cohorts.view' => 'assignment', 'applications.view' => 'assignment'], 'Helper');
        $big = $this->customRole(['cohorts.view' => 'assignment', 'funding.view' => 'assignment', 'funding.pay' => 'assignment'], 'Payer');
        $this->as($lead)->getJson("/api/v1/cohorts/{$alpha->id}/staff/options")->assertOk()
            ->assertJsonFragment(['name' => 'Payer', 'can_give' => false])->assertJsonFragment(['name' => 'Helper', 'can_give' => true]);
        $this->as($lead)->postJson("/api/v1/cohorts/{$alpha->id}/staff", ['user_id' => $person->id, 'role_id' => $big->id])
            ->assertForbidden()->assertJsonPath('errors.code', 'self_escalation');
        $this->as($lead)->postJson("/api/v1/cohorts/{$alpha->id}/staff", ['user_id' => $person->id, 'role_id' => $small->id])->assertCreated();
        // ...and only for their own cohort
        $this->as($lead)->postJson("/api/v1/cohorts/{$beta->id}/staff", ['user_id' => $person->id, 'role_id' => $small->id])->assertNotFound();

        // Not themselves, never the owner, not a Super Admin
        $this->as($lead)->postJson("/api/v1/cohorts/{$alpha->id}/staff", ['user_id' => $lead->id, 'role_id' => $small->id])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'self_change');
        $this->as($lead)->postJson("/api/v1/cohorts/{$alpha->id}/staff", ['user_id' => $this->orgUser->id, 'role_id' => $small->id])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'owner');
        $this->as($lead)->postJson("/api/v1/cohorts/{$alpha->id}/staff", ['user_id' => $this->member('super_admin')->id, 'role_id' => $small->id])
            ->assertForbidden()->assertJsonPath('errors.code', 'super_admin_protected');

        // A program-scoped manager may give a role for any cohort of their program, as wide as they hold it
        $manager = $this->member('viewer');
        $this->give($manager, $this->customRole(['cohorts.view' => 'assignment', 'cohorts.assign' => 'assignment', 'applications.view' => 'assignment'], 'Program manager'), 'programs', [$this->program->id]);
        $this->as($manager)->postJson("/api/v1/cohorts/{$beta->id}/staff", ['user_id' => $person->id, 'role_id' => $small->id])->assertCreated();
        // Another organization's member is not found
        [$theirOwner] = $this->otherOrganization();
        $this->as($manager)->postJson("/api/v1/cohorts/{$beta->id}/staff", ['user_id' => $theirOwner->id, 'role_id' => $small->id])->assertNotFound();
    }

    public function test_deleting_a_cohort_takes_the_roles_given_for_it(): void
    {
        $alpha = $this->cohort(['name' => 'Gone']);
        [$lead, $role] = $this->lead([$alpha->id]);
        Event::fake([AccessChanged::class]);

        $this->as($this->orgUser)->deleteJson("/api/v1/cohorts/{$alpha->id}")->assertOk();
        $this->assertNull(AccessRoleAssignment::where('user_id', $lead->id)->where('access_role_id', $role->id)->first());
        Event::assertDispatched(AccessChanged::class, fn ($e) => $e->userId === (int) $lead->id);
        $log = OrganizationAuditLog::where('action', 'role_taken')->where('subject_id', $lead->id)->latest('id')->firstOrFail();
        $this->assertSame(['old' => 'cohorts: Gone', 'new' => null], $log->changes['scope']);
        $this->assertFalse(AccessEngine::holds($lead->fresh(), 'cohorts.view'));
    }
}
