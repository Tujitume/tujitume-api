<?php

namespace Tests\Feature\Delegation;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleAssignment;
use Tests\Feature\Access\AccessTestCase;

/**
 * The delegation module switched on for the fixture organization, with a "Program Manager" custom role held by a
 * member for two programs (A = the fixture program, B = a second one) and a colleague (a Viewer) to delegate to.
 */
abstract class DelegationTestCase extends AccessTestCase
{
    protected User $manager;

    protected User $colleague;

    protected AccessRole $pmRole;

    protected Program $programB;

    protected AccessRoleAssignment $pmAssignment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->moduleOn('delegation');
        $this->programB = $this->secondProgram();
        $this->pmRole = $this->customRole([
            'programs.view' => 'assignment', 'programs.edit' => 'assignment',
            'delegation.view' => 'organization', 'delegation.create' => 'organization',
        ], 'Program Manager');
        $this->manager = $this->member('viewer');
        $this->pmAssignment = $this->give($this->manager, $this->pmRole, 'programs', [(int) $this->program->id, (int) $this->programB->id]);
        $this->colleague = $this->member('viewer');
    }

    /** A temporary delegation of the Program Manager role for program A, two weeks from now, sent by the manager */
    protected function temporary(array $overrides = [], ?User $from = null)
    {
        return $this->as($from ?? $this->manager)->postJson('/api/v1/delegation', $overrides + [
            'to_user_id' => $this->colleague->id,
            'kind' => 'temporary',
            'starts_at' => now()->toDateTimeString(),
            'ends_at' => now()->addDays(14)->toDateTimeString(),
            'scope_type' => 'programs',
            'program_ids' => [(int) $this->program->id],
            'role_ids' => [(int) $this->pmRole->id],
            'include_approvals' => true,
            'note' => 'On leave for two weeks',
        ]);
    }

    protected function accept(int $id, ?User $as = null)
    {
        return $this->as($as ?? $this->colleague)->postJson("/api/v1/delegation/{$id}/accept");
    }

    protected function canEdit(User $user, Program $program): bool
    {
        \App\Modules\Access\AccessEngine::forgetMemo();

        return \App\Modules\Access\AccessEngine::can($user->fresh(), 'programs.edit', $program->fresh());
    }
}
