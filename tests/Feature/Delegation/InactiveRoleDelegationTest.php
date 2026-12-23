<?php

namespace Tests\Feature\Delegation;

use App\Modules\Access\Events\AccessChanged;
use App\Modules\Access\Versions;
use App\Modules\Delegation\Support\DelegatedAccess;
use Illuminate\Support\Facades\Event;

/**
 * Phase 10A: a role switched off gives nothing through a delegation either (the engine skips roles from its role
 * sources), it cannot be delegated or handed over, and the people holding it through a delegation are refreshed.
 */
class InactiveRoleDelegationTest extends DelegationTestCase
{
    public function test_a_delegated_role_switched_off_gives_nothing_and_comes_back(): void
    {
        $id = $this->temporary()->assertCreated()->json('data.id');
        $this->accept($id)->assertOk();
        $this->assertTrue($this->canEdit($this->colleague, $this->program));
        $this->assertSame([(int) $this->colleague->id], DelegatedAccess::holdersOf($this->pmRole->fresh()));
        $before = Versions::current((int) $this->colleague->id);

        $this->as($this->orgUser)->patchJson("/api/v1/access/roles/{$this->pmRole->id}/status", ['status' => 'inactive'])->assertOk();

        // The recipient of the delegation is refreshed and told, like the people holding the role directly
        $this->assertGreaterThan($before, Versions::current((int) $this->colleague->id));
        Event::assertDispatched(AccessChanged::class, fn ($e) => $e->userId === (int) $this->colleague->id);
        $this->assertDatabaseHas('notifications', ['receiver_id' => $this->colleague->id, 'link' => 'dashboard.programOrg.settings']);
        $this->assertFalse($this->canEdit($this->colleague, $this->program));
        $this->assertFalse($this->canEdit($this->manager, $this->program));

        $this->as($this->orgUser)->patchJson("/api/v1/access/roles/{$this->pmRole->id}/status", ['status' => 'active'])->assertOk();
        $this->assertTrue($this->canEdit($this->colleague, $this->program));
    }

    public function test_an_inactive_role_cannot_be_delegated_or_handed_over(): void
    {
        $this->as($this->orgUser)->patchJson("/api/v1/access/roles/{$this->pmRole->id}/status", ['status' => 'inactive'])->assertOk();

        // The role was the manager's only way to delegate: switched off, it gives nothing, so the gate refuses
        $this->temporary()->assertForbidden();

        // With delegation.create from another role, the inactive role itself is refused with a clear code
        $this->give($this->manager, $this->customRole(['delegation.view' => 'organization', 'delegation.create' => 'organization'], 'Delegator'), 'organization');
        $this->temporary()->assertUnprocessable()->assertJsonPath('errors.code', 'role_inactive');
        $this->as($this->manager)->postJson('/api/v1/delegation', [
            'to_user_id' => $this->colleague->id, 'kind' => 'permanent', 'scope_type' => 'programs',
            'program_ids' => [(int) $this->program->id, (int) $this->programB->id], 'role_ids' => [(int) $this->pmRole->id],
        ])->assertUnprocessable()->assertJsonPath('errors.code', 'role_inactive');
    }

    public function test_a_request_sent_before_the_role_was_switched_off_cannot_be_accepted(): void
    {
        $id = $this->temporary()->assertCreated()->json('data.id');
        $this->as($this->orgUser)->patchJson("/api/v1/access/roles/{$this->pmRole->id}/status", ['status' => 'inactive'])->assertOk();

        $this->accept($id)->assertUnprocessable()->assertJsonPath('errors.code', 'role_inactive');
        $this->assertFalse($this->canEdit($this->colleague, $this->program));
    }
}
