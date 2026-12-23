<?php

namespace Tests\Feature\Cohorts;

use App\Modules\Cohorts\Models\Cohort;

/**
 * Cohorts of a program (PHASE3_DESIGN.md): the module switch, who may do what (Q-16), tenant isolation, validation and
 * each rule, the audit trail with old and new values.
 */
class CohortApiTest extends CohortTestCase
{
    private function create(array $body = [])
    {
        return $this->postJson('/api/v1/cohorts', $body + ['program_id' => $this->program->id, 'name' => 'Nairobi 2027']);
    }

    public function test_guests_get_401_and_the_routes_answer_404_while_the_module_or_engine_is_off(): void
    {
        $this->getJson('/api/v1/cohorts')->assertUnauthorized();

        $this->moduleOff('cohorts');
        $this->as($this->orgUser)->getJson('/api/v1/cohorts')->assertNotFound()->assertJsonPath('errors.code', 'module_off');
        $this->as($this->applicantUser)->getJson('/api/v1/my/cohorts')->assertNotFound();

        $this->moduleOn('cohorts');
        $this->engineOff();
        $this->as($this->orgUser)->getJson('/api/v1/cohorts')->assertNotFound();
    }

    public function test_the_owner_creates_reads_lists_and_changes_a_cohort_with_an_audit_trail(): void
    {
        $this->as($this->orgUser);
        $created = $this->create(['description' => 'First intake', 'starts_on' => '2027-01-10', 'ends_on' => '2027-06-30', 'capacity' => 25])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Nairobi 2027')
            ->assertJsonPath('data.status.value', 'draft')
            ->assertJsonPath('data.capacity', 25)
            ->assertJsonPath('data.starts_on_value', '2027-01-10')
            ->assertJsonPath('data.program.id', $this->program->id)
            ->assertJsonPath('data.can.edit', true)
            ->assertJsonPath('data.stats.seats_left', 25);
        $id = $created->json('data.id');

        $log = $this->auditRow('cohort_created');
        $this->assertSame('cohort', $log->subject_type);
        $this->assertSame(['old' => null, 'new' => 'Nairobi 2027'], $log->changes['name']);
        $this->assertSame(['old' => null, 'new' => 25], $log->changes['capacity']);

        $this->getJson('/api/v1/cohorts?program_id='.$this->program->id)->assertOk()
            ->assertJsonPath('data.items.0.id', $id)
            ->assertJsonPath('data.stats.cohorts', 1)
            ->assertJsonPath('data.stats.by_status.draft', 1)
            ->assertJsonPath('data.stats.eligible_without_cohort', 1);
        $this->getJson('/api/v1/cohorts?search=nairobi')->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson('/api/v1/cohorts?search=mombasa')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson('/api/v1/cohorts/programs')->assertOk()
            ->assertJsonPath('data.items.0.id', $this->program->id)
            ->assertJsonPath('data.items.0.cohorts_count', 1)
            ->assertJsonPath('data.items.0.can_create', true);

        $this->patchJson("/api/v1/cohorts/{$id}", ['status' => 'active', 'capacity' => 30])->assertOk()
            ->assertJsonPath('data.status.value', 'active')->assertJsonPath('data.capacity', 30);
        $log = $this->auditRow('cohort_updated');
        $this->assertSame(['old' => 'draft', 'new' => 'active'], $log->changes['status']);
        $this->assertSame(['old' => 25, 'new' => 30], $log->changes['capacity']);
        $this->assertArrayNotHasKey('name', $log->changes, 'only what changed');

        $this->getJson("/api/v1/cohorts/{$id}")->assertOk()->assertJsonPath('data.stats.members', 0);
    }

    public function test_validation_and_the_rules(): void
    {
        $this->as($this->orgUser);
        $this->postJson('/api/v1/cohorts', ['program_id' => $this->program->id])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->create(['status' => 'archived'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->create(['capacity' => 0])->assertUnprocessable()->assertJsonValidationErrors('capacity');
        $this->create(['starts_on' => '10/01/2027'])->assertUnprocessable()->assertJsonValidationErrors('starts_on');
        $this->create(['starts_on' => '2027-06-01', 'ends_on' => '2027-01-01'])->assertUnprocessable()->assertJsonPath('errors.code', 'invalid_dates');

        $id = $this->create()->assertCreated()->json('data.id');
        $this->create(['name' => 'nairobi 2027 '])->assertUnprocessable()->assertJsonPath('errors.code', 'duplicate_name');
        // The same name in another program is fine
        $this->create(['program_id' => $this->secondProgram()->id])->assertCreated();

        $this->patchJson("/api/v1/cohorts/{$id}", ['program_id' => $this->secondProgram()->id])->assertUnprocessable()->assertJsonValidationErrors('program_id');
        $this->patchJson("/api/v1/cohorts/{$id}", ['ends_on' => '2020-01-01', 'starts_on' => '2021-01-01'])->assertUnprocessable()->assertJsonPath('errors.code', 'invalid_dates');

        // Capacity never below the current members
        $cohort = Cohort::find($id);
        $cohort->update(['status' => 'active']);
        $this->addVia($cohort, [$this->application->id, $this->applicationWith()->id])->assertCreated();
        $this->patchJson("/api/v1/cohorts/{$id}", ['capacity' => 1])->assertUnprocessable()->assertJsonPath('errors.code', 'capacity_too_low');
        $this->patchJson("/api/v1/cohorts/{$id}", ['capacity' => 2])->assertOk();

        // Unknown program, or another organization's program: not found
        $this->postJson('/api/v1/cohorts', ['program_id' => 999999, 'name' => 'Xy'])->assertNotFound();
        [, , $theirProgram] = $this->otherOrganization();
        $this->postJson('/api/v1/cohorts', ['program_id' => $theirProgram->id, 'name' => 'Xy'])->assertNotFound();
    }

    public function test_archiving_makes_every_member_leave_and_is_final(): void
    {
        $cohort = $this->cohort();
        $this->as($this->orgUser);
        $this->addVia($cohort, [$this->application->id])->assertCreated();

        $this->postJson("/api/v1/cohorts/{$cohort->id}/archive")->assertOk()
            ->assertJsonPath('data.status.value', 'archived')->assertJsonPath('data.members_count', 0)
            ->assertJsonPath('data.can.edit', false);
        $this->assertNotNull($cohort->members()->first()->left_at);
        $this->assertSame('Cohort archived', $cohort->members()->first()->left_reason);
        $log = $this->auditRow('cohort_archived');
        $this->assertSame(['old' => 'active', 'new' => 'archived'], $log->changes['status']);
        $this->assertSame(['old' => 1, 'new' => 0], $log->changes['members']);

        $this->postJson("/api/v1/cohorts/{$cohort->id}/archive")->assertUnprocessable()->assertJsonPath('errors.code', 'cohort_archived');
        $this->patchJson("/api/v1/cohorts/{$cohort->id}", ['name' => 'Again'])->assertUnprocessable()->assertJsonPath('errors.code', 'cohort_archived');
        $this->addVia($cohort, [$this->application->id])->assertUnprocessable()->assertJsonPath('errors.code', 'cohort_closed');
    }

    public function test_deleting_is_for_super_admins_and_admins_and_members_leave(): void
    {
        $cohort = $this->cohort();
        $this->as($this->orgUser)->addVia($cohort, [$this->application->id])->assertCreated();

        $this->as($this->member('editor'))->deleteJson("/api/v1/cohorts/{$cohort->id}")->assertForbidden();
        $this->as($this->admin())->deleteJson("/api/v1/cohorts/{$cohort->id}")->assertOk();

        $this->assertSoftDeleted('cohorts', ['id' => $cohort->id]);
        $this->assertSame('Cohort deleted', $cohort->members()->first()->left_reason);
        $log = $this->auditRow('cohort_deleted');
        $this->assertSame(['old' => 1, 'new' => null], $log->changes['members']);
        $this->as($this->orgUser)->getJson("/api/v1/cohorts/{$cohort->id}")->assertNotFound();
    }

    public function test_the_system_roles_follow_q16(): void
    {
        $cohort = $this->cohort();

        // Editor: create, edit, assign (not delete)
        $editor = $this->member('editor');
        $this->as($editor)->create()->assertCreated();
        $this->as($editor)->patchJson("/api/v1/cohorts/{$cohort->id}", ['description' => 'x'])->assertOk();
        $this->as($editor)->getJson("/api/v1/cohorts/{$cohort->id}")->assertOk()
            ->assertJsonPath('data.can.delete', false)->assertJsonPath('data.can.assign', true);

        // Viewer: view and export only
        $viewer = $this->member('viewer');
        $this->as($viewer)->getJson("/api/v1/cohorts/{$cohort->id}")->assertOk()->assertJsonPath('data.can.edit', false);
        $this->as($viewer)->getJson("/api/v1/cohorts/{$cohort->id}/export")->assertOk();
        $this->as($viewer)->create(['name' => 'V'])->assertForbidden();
        $this->as($viewer)->patchJson("/api/v1/cohorts/{$cohort->id}", ['name' => 'V'])->assertForbidden();
        $this->as($viewer)->postJson("/api/v1/cohorts/{$cohort->id}/archive")->assertForbidden();

        // Business Coach: no staff permissions in the new modules
        $coach = $this->member('internal_reviewer');
        $this->as($coach)->getJson('/api/v1/cohorts')->assertForbidden();
        $this->as($coach)->getJson("/api/v1/cohorts/{$cohort->id}")->assertForbidden();

        // Super Admin: everything
        $this->as($this->member('super_admin'))->deleteJson("/api/v1/cohorts/{$cohort->id}")->assertOk();
    }

    public function test_another_organizations_cohort_is_not_found(): void
    {
        [$theirOwner, $theirOrganization, $theirProgram] = $this->otherOrganization();
        $this->moduleOn('cohorts', $theirOrganization);
        $theirs = $this->cohort(['organization_id' => $theirOrganization->id], $theirProgram);

        $this->as($this->orgUser);
        foreach (['get' => '', 'patch' => '', 'delete' => ''] as $method => $suffix) {
            $this->json(strtoupper($method), "/api/v1/cohorts/{$theirs->id}{$suffix}", ['name' => 'Mine'])->assertNotFound();
        }
        $this->getJson("/api/v1/cohorts/{$theirs->id}/members")->assertNotFound();
        $this->postJson("/api/v1/cohorts/{$theirs->id}/archive")->assertNotFound();
        $this->getJson('/api/v1/cohorts')->assertOk()->assertJsonCount(0, 'data.items');

        // and the other way round
        $this->as($theirOwner)->getJson('/api/v1/cohorts')->assertOk()->assertJsonCount(1, 'data.items');
        $this->as($theirOwner)->getJson("/api/v1/cohorts/{$this->cohort()->id}")->assertNotFound();
    }

    public function test_a_custom_role_for_one_program_sees_only_that_programs_cohorts(): void
    {
        $other = $this->secondProgram();
        $mine = $this->cohort();
        $theirs = $this->cohort([], $other);
        $person = $this->member('internal_reviewer');
        $this->give($person, $this->customRole(['cohorts.view' => 'assignment', 'cohorts.create' => 'assignment', 'cohorts.edit' => 'assignment']), 'programs', [$this->program->id]);

        $this->as($person)->getJson('/api/v1/cohorts')->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $mine->id);
        $this->as($person)->getJson('/api/v1/cohorts/programs')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $this->program->id);
        $this->as($person)->getJson("/api/v1/cohorts/{$theirs->id}")->assertNotFound();
        $this->as($person)->postJson('/api/v1/cohorts', ['program_id' => $other->id, 'name' => 'No'])->assertForbidden();
        $this->as($person)->postJson('/api/v1/cohorts', ['program_id' => $this->program->id, 'name' => 'Yes'])->assertCreated();
        $this->as($person)->deleteJson("/api/v1/cohorts/{$mine->id}")->assertForbidden();
    }

    public function test_an_own_scope_reaches_only_the_cohorts_the_person_created(): void
    {
        $person = $this->member('viewer');
        $this->give($person, $this->customRole(['cohorts.view' => 'own', 'cohorts.edit' => 'own'], 'Own cohorts'));
        $theirs = $this->cohort(['created_by' => $person->id]);
        $notTheirs = $this->cohort();

        $this->as($person)->patchJson("/api/v1/cohorts/{$theirs->id}", ['description' => 'Mine'])->assertOk();
        $this->as($person)->patchJson("/api/v1/cohorts/{$notTheirs->id}", ['description' => 'Not mine'])->assertForbidden();
    }
}
