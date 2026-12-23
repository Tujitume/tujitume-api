<?php

namespace Tests\Feature\Delegation;

use App\Models\Organizations\OrganizationAuditLog;
use App\Models\Programs\Program;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Delegation\Models\Delegation;

/** Permanent responsibility transfer: the roles (and optionally the programs created) move when the recipient accepts. */
class HandoverTest extends DelegationTestCase
{
    private function handover(array $overrides = [])
    {
        return $this->as($this->manager)->postJson('/api/v1/delegation', $overrides + [
            'to_user_id' => $this->colleague->id,
            'kind' => 'permanent',
            'scope_type' => 'programs',
            'program_ids' => [(int) $this->program->id],
            'role_ids' => [(int) $this->pmRole->id],
        ]);
    }

    public function test_a_handover_moves_the_chosen_programs_of_the_role_for_good(): void
    {
        $id = $this->handover()->assertCreated()->assertJsonPath('data.kind', 'permanent')->assertJsonPath('data.starts_at', null)->json('data.id');
        $this->assertFalse($this->canEdit($this->colleague, $this->program), 'nothing moves before the answer');

        $this->accept($id)->assertOk()->assertJsonPath('data.status', 'completed');

        $theirs = AccessRoleAssignment::where('user_id', $this->colleague->id)->where('access_role_id', $this->pmRole->id)->with('targets')->firstOrFail();
        $this->assertSame('programs', $theirs->scope_type);
        $this->assertSame([(int) $this->program->id], $theirs->targetIds());
        $mine = AccessRoleAssignment::where('user_id', $this->manager->id)->where('access_role_id', $this->pmRole->id)->with('targets')->firstOrFail();
        $this->assertSame([(int) $this->programB->id], $mine->targetIds(), 'the delegator keeps what did not move');

        $this->assertTrue($this->canEdit($this->colleague, $this->program));
        $this->assertFalse($this->canEdit($this->manager, $this->program));
        $this->assertTrue($this->canEdit($this->manager, $this->programB));

        $given = OrganizationAuditLog::where('action', 'role_given')->where('subject_id', $this->colleague->id)->latest('id')->firstOrFail();
        $this->assertSame('Program Manager', $given->changes['role']['new']);
        $this->assertSame('handover #'.$id, $given->changes['via']['new']);
        $taken = OrganizationAuditLog::where('action', 'role_taken')->where('subject_id', $this->manager->id)->latest('id')->firstOrFail();
        $this->assertSame('Program Manager', $taken->changes['role']['old']);
        $done = OrganizationAuditLog::where('action', 'delegation_completed')->firstOrFail();
        $this->assertSame(['old' => 'pending', 'new' => 'completed'], $done->changes['status']);
        $this->assertSame('Program Manager', $done->changes['roles_moved']['new']);

        // A completed handover cannot be taken back
        $this->as($this->manager)->postJson("/api/v1/delegation/{$id}/reclaim")->assertUnprocessable()->assertJsonPath('errors.code', 'not_open');
    }

    public function test_handing_over_the_last_programs_removes_the_role(): void
    {
        $id = $this->handover(['program_ids' => [(int) $this->program->id, (int) $this->programB->id]])->json('data.id');
        $this->accept($id)->assertOk();
        $this->assertFalse(AccessRoleAssignment::where('user_id', $this->manager->id)->where('access_role_id', $this->pmRole->id)->exists());
        $this->assertEqualsCanonicalizing([(int) $this->program->id, (int) $this->programB->id],
            AccessRoleAssignment::where('user_id', $this->colleague->id)->where('access_role_id', $this->pmRole->id)->with('targets')->firstOrFail()->targetIds());
    }

    public function test_programs_the_delegator_created_move_with_move_programs(): void
    {
        $mine = Program::factory()->create(['user_id' => $this->manager->id, 'organization_id' => $this->organization->id, 'status' => 'published', 'visible' => 1]);
        $this->as($this->orgUser)->patchJson("/api/v1/access/members/{$this->manager->id}/roles/{$this->pmAssignment->id}", [
            'scope_type' => 'programs', 'program_ids' => [(int) $this->program->id, (int) $this->programB->id, (int) $mine->id],
        ])->assertOk();

        $id = $this->handover(['program_ids' => [(int) $mine->id], 'move_programs' => true])->assertCreated()->json('data.id');
        $this->accept($id)->assertOk();
        $this->assertSame((int) $this->colleague->id, (int) $mine->fresh()->user_id);
        $this->assertStringContainsString($mine->program_title, OrganizationAuditLog::where('action', 'delegation_completed')->firstOrFail()->changes['programs_moved']['new']);
    }

    public function test_a_handover_keeps_the_kind_of_scope_the_role_is_held_for(): void
    {
        $orgRole = $this->customRole(['reports.view' => 'organization', 'reports.export' => 'organization'], 'Reporter');
        $this->give($this->manager, $orgRole);
        $this->handover(['role_ids' => [$orgRole->id]])->assertUnprocessable()->assertJsonPath('errors.code', 'invalid');

        // An organization-wide role moves whole
        $id = $this->handover(['role_ids' => [$orgRole->id], 'scope_type' => 'organization', 'program_ids' => []])->assertCreated()->json('data.id');
        $this->accept($id)->assertOk();
        $this->assertFalse(AccessRoleAssignment::where('user_id', $this->manager->id)->where('access_role_id', $orgRole->id)->exists());
        $this->assertSame('organization', AccessRoleAssignment::where('user_id', $this->colleague->id)->where('access_role_id', $orgRole->id)->value('scope_type'));
    }

    public function test_accepting_rechecks_that_the_delegator_still_holds_it(): void
    {
        $id = $this->handover()->json('data.id');
        $this->as($this->orgUser)->deleteJson("/api/v1/access/members/{$this->manager->id}/roles/{$this->pmAssignment->id}")->assertOk();
        $this->accept($id)->assertUnprocessable()->assertJsonPath('errors.code', 'no_longer_held');
        $this->assertSame('pending', Delegation::find($id)->status);
        $this->assertFalse(AccessRoleAssignment::where('user_id', $this->colleague->id)->exists());
    }

    public function test_an_unanswered_handover_expires_after_14_days(): void
    {
        $id = $this->handover()->json('data.id');
        $this->travel(15)->days();
        $this->artisan('delegation:sweep')->assertSuccessful();
        $this->assertSame('expired', Delegation::find($id)->status);
        $this->accept($id)->assertUnprocessable()->assertJsonPath('errors.code', 'not_pending');
    }
}
