<?php

namespace Tests\Feature\Approvals;

use App\Modules\Access\AccessRefused;
use App\Modules\Approvals\ApprovalGate;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Approvals\Models\ApprovalRequestStep;
use App\Modules\Approvals\Models\ApprovalTemplate;
use App\Modules\Approvals\Services\TemplateService;

/**
 * Submit, approve, reject, return and resubmit through the engine and the API: sequential and parallel steps, one,
 * quorum and all, conditions, checkpoints, signatures, comments, editable fields, bypass, no self-approval, versions.
 */
class RequestFlowTest extends ApprovalsTestCase
{
    public function test_two_sequential_steps_approve_and_the_action_runs_once(): void
    {
        $pm = $this->approverRole('Program Manager');
        $fm = $this->approverRole('Finance Manager');
        $manager = $this->holder($pm);
        $finance = $this->holder($fm);
        $editor = $this->member('editor');
        $this->template([$this->step(['name' => 'Program Manager', 'approver_role_ids' => [$pm->id]]), $this->step(['name' => 'Finance', 'approver_role_ids' => [$fm->id]])]);

        $this->assertTrue(ApprovalGate::requires((int) $this->organization->id, self::PERMISSION, (int) $this->program->id, ['amount' => 1000]));
        $request = $this->submit($editor);
        $this->assertSame('pending', $request->status);
        $this->assertSame($request->id, ApprovalGate::openFor($this->application)->id);

        // Only the first step is asked; the finance manager is not yet an approver
        $this->assertCount(1, ApprovalGate::pendingTasksOf($manager->id, (int) $this->organization->id));
        $this->assertCount(0, ApprovalGate::pendingTasksOf($finance->id, (int) $this->organization->id));
        $this->decide($finance, $request, 'approve')->assertForbidden()->assertJsonPath('errors.code', 'not_an_approver');

        $this->as($manager)->getJson('/api/v1/approvals/inbox')->assertOk()->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.items.0.request_id', $request->id)->assertJsonPath('data.items.0.step.name', 'Program Manager');
        $this->decide($manager, $request, 'approve')->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertCount(0, ApprovalGate::pendingTasksOf($manager->id, (int) $this->organization->id));
        $this->assertCount(1, ApprovalGate::pendingTasksOf($finance->id, (int) $this->organization->id));
        $this->assertSame([], TestApprovalHandler::$calls);

        $this->decide($finance, $request, 'approve', ['comment' => 'Budget is fine'])->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.action_status', 'done');
        $this->assertSame([['approved', $request->id, ['note' => 'first']]], TestApprovalHandler::$calls);

        // Deciding again or running the action again does nothing twice
        $this->decide($finance, $request, 'approve')->assertStatus(422)->assertJsonPath('errors.code', 'not_pending');
        app(\App\Modules\Approvals\Services\Engine::class)->runAction($request->fresh());
        $this->assertCount(1, TestApprovalHandler::$calls);

        // Audit: submitted, decided twice (with the status change), completed; notifications to approvers and submitter
        $this->assertCount(1, $this->audit('approval_submitted'));
        $decided = $this->audit('approval_decided');
        $this->assertCount(2, $decided);
        $this->assertSame(['old' => 'pending', 'new' => 'approved'], $decided[1]['changes_array']['status']);
        $this->assertSame('Budget is fine', $decided[1]['changes_array']['comment']['new']);
        $this->assertNull($decided[1]['on_behalf_of_user_id'] ?? null, 'decided for nobody else');
        $this->assertCount(1, $this->audit('approval_completed'));
        $this->assertNotEmpty(array_filter($this->notificationsOf($manager), fn ($t) => str_contains($t, 'for your approval')));
        $this->assertNotEmpty(array_filter($this->notificationsOf($editor), fn ($t) => str_contains($t, 'approved and done')));
    }

    public function test_reject_needs_a_comment_and_ends_the_request(): void
    {
        $pm = $this->approverRole('Program Manager');
        $manager = $this->holder($pm);
        $this->template([$this->step(['approver_role_ids' => [$pm->id]])]);
        $request = $this->submit($this->member('editor'));

        $this->decide($manager, $request, 'reject')->assertStatus(422)->assertJsonPath('errors.code', 'comment_required')->assertJsonValidationErrors('comment');
        $this->decide($manager, $request, 'reject', ['comment' => 'Not eligible'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame([['rejected', $request->id]], TestApprovalHandler::$calls);
        $this->assertNull(ApprovalGate::openFor($this->application));
    }

    public function test_return_for_changes_then_resubmit_starts_a_new_round_on_the_same_version(): void
    {
        $pm = $this->approverRole('Program Manager');
        $manager = $this->holder($pm);
        $editor = $this->member('editor');
        $template = $this->template([$this->step(['name' => 'Check', 'approver_role_ids' => [$pm->id]])]);
        $request = $this->submit($editor);

        $this->decide($manager, $request, 'return', ['comment' => 'Add the budget'])->assertOk()->assertJsonPath('data.status', 'returned');
        $this->assertSame([['returned', $request->id]], TestApprovalHandler::$calls);
        $this->assertCount(1, $this->audit('approval_returned'));

        // The template changes meanwhile: the request stays on version 1
        app(TemplateService::class)->update($this->orgUser, $template, ['definition' => ['steps' => [
            $this->step(['name' => 'Check', 'approver_role_ids' => [$pm->id]]), $this->step(['name' => 'Second', 'approver_user_ids' => [$this->orgUser->id]]),
        ]]]);
        $this->assertSame(2, $template->fresh()->current_version);

        $this->as($manager)->postJson("/api/v1/approvals/requests/{$request->id}/resubmit")->assertForbidden()->assertJsonPath('errors.code', 'not_submitter');
        $this->application->update(['total_amount_requested' => 5000]);
        $this->as($editor)->postJson("/api/v1/approvals/requests/{$request->id}/resubmit", ['payload' => ['note' => 'budget added', 'other' => 'ignored'], 'comment' => 'Done'])
            ->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.round', 2)->assertJsonPath('data.payload.note', 'budget added');
        $this->assertSame(1, ApprovalRequestStep::where('approval_request_id', $request->id)->where('round', 2)->count(), 'one step, as in version 1');
        $this->assertCount(1, $this->audit('approval_resubmitted'));

        $this->decide($manager, $request, 'approve')->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame(['approved', $request->id, ['note' => 'budget added']], TestApprovalHandler::$calls[1]);
    }

    public function test_the_submitter_never_decides_their_own_request(): void
    {
        $pm = $this->approverRole('Program Manager', ['applications.approve' => 'organization']);
        $manager = $this->holder($pm);
        $other = $this->holder($pm);
        $this->template([$this->step(['approver_role_ids' => [$pm->id]])]);
        $request = $this->submit($manager);

        $this->decide($manager, $request, 'approve')->assertForbidden()->assertJsonPath('errors.code', 'self_approval');
        $this->assertCount(0, ApprovalGate::pendingTasksOf($manager->id, (int) $this->organization->id));
        $this->decide($other, $request, 'approve')->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_with_self_approval_allowed_the_submitter_may_decide(): void
    {
        $pm = $this->approverRole('Program Manager', ['applications.approve' => 'organization']);
        $manager = $this->holder($pm);
        $this->template([$this->step(['approver_role_ids' => [$pm->id]])], ['prevent_self_approval' => false]);
        $request = $this->submit($manager);
        $this->decide($manager, $request, 'approve')->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_submit_is_refused_when_nobody_can_approve_a_step(): void
    {
        $pm = $this->approverRole('Program Manager');
        $manager = $this->holder($pm);
        $this->template([$this->step(['approver_role_ids' => [$pm->id]])]);
        try {
            $this->submit($manager); // the only approver is the submitter; the owner fills in
            $this->assertSame((int) $this->orgUser->id, (int) ApprovalGate::openFor($this->application)->assignees()->value('user_id'));
        } catch (AccessRefused $e) {
            $this->fail('the owner should fill in: '.$e->getMessage());
        }

        // A quorum of 3 with only two people who can decide: refused, nothing is queued
        ApprovalGate::openFor($this->application)->update(['status' => 'cancelled']);
        ApprovalTemplate::query()->update(['status' => 'inactive']);
        $a = $this->member('viewer');
        $b = $this->member('viewer');
        $this->template([$this->step(['rule' => 'quorum', 'quorum' => 2, 'approver_user_ids' => [$a->id, $b->id]])], [], ['name' => 'Second']);
        $b->update(['organization_id' => null]); // b leaves: only a can decide (the owner fills in to two)
        $request = $this->submit($this->member('editor'));
        $this->assertSame(2, $request->assignees()->count());

        ApprovalTemplate::query()->update(['status' => 'inactive']);
        $request->update(['status' => 'cancelled']);
        $c = $this->member('viewer');
        $this->template([$this->step(['rule' => 'quorum', 'quorum' => 3, 'approver_user_ids' => [$a->id, $c->id, $this->orgUser->id]])], [], ['name' => 'Third']);
        $c->update(['organization_id' => null]);
        $before = ApprovalRequest::count();
        try {
            $this->submit($this->member('editor'));
            $this->fail('expected no_approvers');
        } catch (AccessRefused $e) {
            $this->assertSame('no_approvers', $e->reason);
            $this->assertSame(422, $e->status);
        }
        $this->assertSame($before, ApprovalRequest::count());
    }

    public function test_quorum_two_of_three(): void
    {
        [$a, $b, $c] = [$this->member('viewer'), $this->member('viewer'), $this->member('viewer')];
        $this->template([$this->step(['rule' => 'quorum', 'quorum' => 2, 'approver_user_ids' => [$a->id, $b->id, $c->id]])]);
        $request = $this->submit($this->member('editor'));

        $this->decide($a, $request, 'approve')->assertOk()->assertJsonPath('data.status', 'pending');
        $this->decide($a, $request, 'approve')->assertForbidden(); // already decided
        $this->decide($b, $request, 'reject', ['comment' => 'no'])->assertOk()->assertJsonPath('data.status', 'pending'); // 2 still possible
        $this->decide($c, $request, 'approve')->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_quorum_is_rejected_once_it_cannot_be_reached(): void
    {
        [$a, $b, $c] = [$this->member('viewer'), $this->member('viewer'), $this->member('viewer')];
        $this->template([$this->step(['rule' => 'quorum', 'quorum' => 2, 'approver_user_ids' => [$a->id, $b->id, $c->id]])]);
        $request = $this->submit($this->member('editor'));
        $this->decide($a, $request, 'reject', ['comment' => 'no'])->assertJsonPath('data.status', 'pending');
        $this->decide($b, $request, 'reject', ['comment' => 'no'])->assertJsonPath('data.status', 'rejected');
    }

    public function test_unanimous_needs_everyone_and_one_reject_rejects(): void
    {
        [$a, $b] = [$this->member('viewer'), $this->member('viewer')];
        $this->template([$this->step(['rule' => 'all', 'approver_user_ids' => [$a->id, $b->id]])]);
        $request = $this->submit($this->member('editor'));
        $this->decide($a, $request, 'approve')->assertJsonPath('data.status', 'pending');
        $this->decide($b, $request, 'approve')->assertJsonPath('data.status', 'approved');

        $request->update(['status' => 'cancelled']);
        $second = $this->submit($this->member('editor'));
        $this->decide($a, $second, 'approve')->assertJsonPath('data.status', 'pending');
        $this->decide($b, $second, 'reject', ['comment' => 'no'])->assertJsonPath('data.status', 'rejected');
    }

    public function test_parallel_steps_run_together_and_conditions_skip_steps(): void
    {
        [$a, $b, $c] = [$this->member('viewer'), $this->member('viewer'), $this->member('viewer')];
        $this->template([
            $this->step(['name' => 'Small', 'approver_user_ids' => [$a->id], 'conditions' => [['field' => 'amount', 'operator' => 'lte', 'value' => 500000]]]),
            $this->step(['name' => 'Manager', 'approver_user_ids' => [$b->id], 'conditions' => [['field' => 'amount', 'operator' => 'gt', 'value' => '500000']]]),
            $this->step(['name' => 'Finance', 'approver_user_ids' => [$c->id], 'parallel_with_previous' => true, 'conditions' => [['field' => 'amount', 'operator' => 'gt', 'value' => 500000]]]),
        ]);
        $org = (int) $this->organization->id;
        $this->assertTrue(ApprovalGate::requires($org, self::PERMISSION, null, ['amount' => 100]));

        $big = $this->submit($this->member('editor'), ['amount' => 750000]);
        $steps = ApprovalRequestStep::where('approval_request_id', $big->id)->orderBy('position')->get();
        $this->assertSame(['skipped', 'active', 'active'], $steps->pluck('status')->all());
        $this->assertCount(0, ApprovalGate::pendingTasksOf($a->id, $org));
        $this->decide($c, $big, 'approve')->assertJsonPath('data.status', 'pending');
        $this->decide($b, $big, 'approve')->assertJsonPath('data.status', 'approved');
    }

    public function test_no_step_applying_means_no_approval_is_needed(): void
    {
        $a = $this->member('viewer');
        $this->template([$this->step(['approver_user_ids' => [$a->id], 'conditions' => [['field' => 'amount', 'operator' => 'gt', 'value' => 500000]]])]);
        $org = (int) $this->organization->id;
        $this->assertFalse(ApprovalGate::requires($org, self::PERMISSION, null, ['amount' => 1000]));
        $this->assertTrue(ApprovalGate::requires($org, self::PERMISSION, null, ['amount' => 500001]));
        $this->assertTrue(ApprovalGate::requires($org, self::PERMISSION, null, []), 'a missing value: the step applies (fail closed)');
        try {
            $this->submit($this->member('editor'), ['amount' => 10]);
            $this->fail('expected not_required');
        } catch (AccessRefused $e) {
            $this->assertSame('not_required', $e->reason);
        }
    }

    public function test_checkpoint_signature_comment_and_editable_fields(): void
    {
        [$a, $b] = [$this->member('viewer'), $this->member('viewer')];
        $b->update(['first_name' => 'Amina', 'last_name' => 'Otieno']);
        $this->template([
            $this->step(['name' => 'Check', 'checkpoint' => true, 'approver_user_ids' => [$a->id]]),
            $this->step(['name' => 'Sign', 'requires_signature' => true, 'comment_required' => true, 'can_edit' => true, 'editable_fields' => ['note'], 'approver_user_ids' => [$b->id]]),
        ]);
        $request = $this->submit($this->member('editor'));

        $this->decide($a, $request, 'reject', ['comment' => 'no'])->assertStatus(422)->assertJsonPath('errors.code', 'checkpoint_no_reject');
        $this->decide($a, $request, 'approve')->assertOk();

        $this->decide($b, $request, 'approve', ['signature_name' => 'Amina Otieno'])->assertStatus(422)->assertJsonValidationErrors('comment');
        $this->decide($b, $request, 'approve', ['comment' => 'ok', 'signature_name' => 'Someone Else'])->assertStatus(422)
            ->assertJsonPath('errors.code', 'signature_mismatch')->assertJsonValidationErrors('signature_name');
        $this->decide($b, $request, 'approve', ['comment' => 'ok', 'signature_name' => 'amina  otieno', 'edits' => ['score' => 9]])->assertStatus(422)
            ->assertJsonPath('errors.code', 'edit_not_allowed');
        $this->decide($b, $request, 'approve', ['comment' => 'ok', 'signature_name' => 'amina  otieno', 'edits' => ['note' => 'trimmed']])->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.payload.note', 'trimmed')
            ->assertJsonPath('data.steps.1.decisions.0.signature.name', 'amina  otieno')
            ->assertJsonPath('data.steps.1.decisions.0.edits.note.old', 'first');
        $this->assertSame(['edits', $request->id, ['note' => ['old' => 'first', 'new' => 'trimmed']]], TestApprovalHandler::$calls[0]);
        $this->assertNotNull(\App\Modules\Approvals\Models\ApprovalDecision::whereNotNull('signed_at')->value('signature_ip'));
        $this->assertSame(['old' => 'first', 'new' => 'trimmed'], $this->audit('approval_decided')[1]['changes_array']['edit.note']);
    }

    public function test_a_bypass_role_is_approved_at_once_and_audited(): void
    {
        $director = $this->approverRole('Executive Director', ['applications.approve' => 'organization']);
        $boss = $this->holder($director);
        $this->template([$this->step(['approver_user_ids' => [$this->member('viewer')->id]])], ['bypass_role_ids' => [$director->id]]);

        $request = $this->submit($boss);
        $this->assertSame('approved', $request->status);
        $this->assertTrue($request->bypassed);
        $this->assertSame('done', $request->action_status);
        $this->assertCount(1, $this->audit('approval_bypassed'));
        $this->assertSame('approved', TestApprovalHandler::$calls[0][0]);
    }

    public function test_an_approver_who_loses_the_role_loses_the_step(): void
    {
        $pm = $this->approverRole('Program Manager');
        $manager = $this->holder($pm);
        $this->template([$this->step(['approver_role_ids' => [$pm->id]])]);
        $request = $this->submit($this->member('editor'));

        $assignment = \App\Modules\Access\Models\AccessRoleAssignment::where('user_id', $manager->id)->first();
        app(\App\Modules\Access\Services\AssignmentService::class)->take($this->orgUser, $assignment);
        \App\Modules\Access\AccessEngine::forgetMemo();

        $this->decide($manager, $request, 'approve')->assertForbidden()->assertJsonPath('errors.code', 'not_an_approver');
        $this->assertFalse((bool) $request->assignees()->where('user_id', $manager->id)->value('active'));
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_a_material_change_voids_the_request(): void
    {
        $a = $this->member('viewer');
        $editor = $this->member('editor');
        $this->template([$this->step(['approver_user_ids' => [$a->id]])]);
        $request = $this->submit($editor);

        $this->application->update(['total_amount_requested' => 999999]);
        $this->decide($a, $request, 'approve')->assertStatus(409)->assertJsonPath('errors.code', 'subject_changed');
        $this->assertSame('voided', $request->fresh()->status);
        $this->assertSame('subject_changed', $request->fresh()->voided_reason);
        $this->assertCount(1, $this->audit('approval_voided'));
        $this->assertNotEmpty(array_filter($this->notificationsOf($editor), fn ($t) => str_contains($t, 'is void')));
        $this->assertSame([], TestApprovalHandler::$calls);

        // subjectChanged() voids at once (the module that edited calls it)
        $second = $this->submit($editor);
        $this->assertSame(0, ApprovalGate::subjectChanged($this->application->fresh()));
        $this->application->update(['status' => 'approved']);
        $this->assertSame(1, ApprovalGate::subjectChanged($this->application->fresh()));
        $this->assertSame('voided', $second->fresh()->status);
    }

    public function test_a_failed_action_is_kept_and_the_submitter_can_retry(): void
    {
        $a = $this->member('viewer');
        $editor = $this->member('editor');
        $this->template([$this->step(['approver_user_ids' => [$a->id]])]);
        $request = $this->submit($editor);
        TestApprovalHandler::$fail = true;
        $this->decide($a, $request, 'approve')->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.action_status', 'failed')->assertJsonPath('data.action_error', 'The test action failed.');
        $this->assertCount(1, $this->audit('approval_action_failed'));

        $this->as($a)->postJson("/api/v1/approvals/requests/{$request->id}/retry")->assertForbidden()->assertJsonPath('errors.code', 'not_submitter');
        TestApprovalHandler::$fail = false;
        $this->as($editor)->postJson("/api/v1/approvals/requests/{$request->id}/retry")->assertOk()->assertJsonPath('data.action_status', 'done');
        $this->as($editor)->postJson("/api/v1/approvals/requests/{$request->id}/retry")->assertStatus(422)->assertJsonPath('errors.code', 'not_failed');
        $this->assertCount(1, TestApprovalHandler::$calls);
    }

    public function test_the_submitter_withdraws_an_open_request(): void
    {
        $a = $this->member('viewer');
        $editor = $this->member('editor');
        $this->template([$this->step(['approver_user_ids' => [$a->id]])]);
        $request = $this->submit($editor);

        $this->as($a)->postJson("/api/v1/approvals/requests/{$request->id}/cancel")->assertForbidden();
        $this->as($editor)->postJson("/api/v1/approvals/requests/{$request->id}/cancel", ['reason' => 'Wrong milestone'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->as($editor)->postJson("/api/v1/approvals/requests/{$request->id}/cancel")->assertStatus(422)->assertJsonPath('errors.code', 'not_open');
        $this->assertCount(0, ApprovalGate::pendingTasksOf($a->id, (int) $this->organization->id));
        $this->assertSame('Wrong milestone', $this->audit('approval_cancelled')[0]['changes_array']['reason']['new']);
        $this->assertNotEmpty(array_filter($this->notificationsOf($a), fn ($t) => str_contains($t, 'withdrawn')));
    }

    public function test_a_second_submit_for_the_same_record_is_refused_while_one_is_open(): void
    {
        $this->template([$this->step(['approver_user_ids' => [$this->member('viewer')->id]])]);
        $first = $this->submit($this->member('editor'));
        try {
            $this->submit($this->member('editor'));
            $this->fail('expected already_open');
        } catch (AccessRefused $e) {
            $this->assertSame('already_open', $e->reason);
            $this->assertSame($first->id, $e->details['approval_request_id']);
        }
    }
}
