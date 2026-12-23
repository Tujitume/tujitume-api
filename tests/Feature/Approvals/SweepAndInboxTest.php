<?php

namespace Tests\Feature\Approvals;

use App\Modules\Approvals\ApprovalGate;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Approvals\Models\ApprovalRequestStep;
use App\Modules\Approvals\Models\ApprovalStepAssignee;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

/**
 * Deadlines, reminders and escalation (approvals:sweep), delegates (Phase 9's resolver), reassignment, the Pending
 * drawer, and who may read a request (tenant isolation: another organization's request is 404).
 */
class SweepAndInboxTest extends ApprovalsTestCase
{
    public function test_reminders_overdue_and_escalation_happen_once_each(): void
    {
        [$a, $boss] = [$this->member('viewer'), $this->member('viewer')];
        $this->template([$this->step(['name' => 'Check', 'approver_user_ids' => [$a->id], 'due_hours' => 24, 'reminder_hours' => 6,
            'escalate_after_hours' => 48, 'escalate_to_user_id' => $boss->id])]);
        $request = $this->submit($this->member('editor'));
        $step = ApprovalRequestStep::where('approval_request_id', $request->id)->first();
        $this->assertNotNull($step->due_at);

        Artisan::call('approvals:sweep');
        $this->assertSame(0, $step->fresh()->reminders_sent, 'nothing is due yet');

        $this->travel(7)->hours();
        Artisan::call('approvals:sweep');
        Artisan::call('approvals:sweep');
        $this->assertSame(1, $step->fresh()->reminders_sent);
        $this->assertNotEmpty(array_filter($this->notificationsOf($a), fn ($t) => str_starts_with($t, 'Reminder:')));

        $this->travel(20)->hours(); // 27 h: overdue, a second reminder
        Artisan::call('approvals:sweep');
        $this->assertNotNull($step->fresh()->overdue_notified_at);
        $this->assertSame(2, $step->fresh()->reminders_sent);
        $this->assertCount(1, array_filter($this->notificationsOf($a), fn ($t) => str_starts_with($t, 'Overdue:')));

        $this->travel(22)->hours(); // 49 h: escalated to the boss, once
        Artisan::call('approvals:sweep');
        Artisan::call('approvals:sweep');
        $this->assertNotNull($step->fresh()->escalated_at);
        $this->assertSame(1, ApprovalStepAssignee::where('approval_request_step_id', $step->id)->where('user_id', $boss->id)->where('source', 'escalation')->count());
        $this->assertCount(1, $this->audit('approval_escalated'));
        $this->assertCount(1, array_filter($this->notificationsOf($boss), fn ($t) => str_starts_with($t, 'Escalated to you')));

        // The escalation target decides
        $this->decide($boss, $request, 'approve')->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame(3, $step->fresh()->reminders_sent, 'at most three reminders');
    }

    public function test_the_sweep_removes_approvers_who_lost_access_and_the_owner_fills_in(): void
    {
        $role = $this->approverRole('Program Manager');
        $manager = $this->holder($role);
        $this->template([$this->step(['approver_role_ids' => [$role->id]])]);
        $request = $this->submit($this->member('editor'));

        \Illuminate\Support\Facades\DB::table('organization_user_roles')->where('user_id', $manager->id)->update(['status' => 'revoked']);
        \App\Modules\Access\AccessEngine::forgetMemo();
        Artisan::call('approvals:sweep');
        $this->assertFalse((bool) ApprovalStepAssignee::where('user_id', $manager->id)->value('active'));
        $this->assertSame('fallback', ApprovalStepAssignee::where('approval_request_id', $request->id)->where('active', true)->value('source'));
        $this->decide($this->orgUser, $request, 'approve')->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_the_sweep_voids_a_request_whose_record_changed(): void
    {
        $this->template([$this->step(['approver_user_ids' => [$this->member('viewer')->id]])]);
        $request = $this->submit($this->member('editor'));
        $this->application->update(['status' => 'rejected']);
        Artisan::call('approvals:sweep');
        $this->assertSame('voided', $request->fresh()->status);
    }

    public function test_an_interrupted_action_is_marked_failed(): void
    {
        $this->template([$this->step(['approver_user_ids' => [$this->member('viewer')->id]])]);
        $request = $this->submit($this->member('editor'));
        $request->update(['status' => 'approved', 'action_status' => 'running', 'action_started_at' => now()->subHour()]);
        Artisan::call('approvals:sweep');
        $this->assertSame('failed', $request->fresh()->action_status);
    }

    public function test_a_delegate_decides_on_behalf_of_the_approver(): void
    {
        [$away, $delegate] = [$this->member('viewer'), $this->member('viewer')];
        $this->template([$this->step(['approver_user_ids' => [$away->id]])]);

        ApprovalGate::resolveDelegatesWith(fn (int $approverId, int $organizationId, string $permission, ?int $programId) => $approverId === (int) $away->id ? (int) $delegate->id : null);
        $request = $this->submit($this->member('editor'));
        $this->assertSame('delegate', ApprovalStepAssignee::where('user_id', $delegate->id)->value('source'));
        $tasks = ApprovalGate::pendingTasksOf($delegate->id, (int) $this->organization->id);
        $this->assertCount(1, $tasks);
        $this->assertNotNull($tasks[0]['on_behalf_of']);

        $this->decide($delegate, $request, 'approve')->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.steps.0.decisions.0.on_behalf_of.id', $away->id);
        $decided = $this->audit('approval_decided')[0];
        $this->assertArrayHasKey('on_behalf_of', $decided['changes_array']);
        // Phase 9: the audit row says who the delegate acted for (AccessAudit::onBehalfOf), and the actor is the delegate
        $this->assertSame((int) $away->id, (int) $decided['on_behalf_of_user_id']);
        $this->assertSame((int) $delegate->id, (int) $decided['actor_user_id']);
        $this->assertNull(\App\Modules\Access\AccessAudit::actingFor(), 'the context ends with the decision');
        $this->assertCount(0, ApprovalGate::pendingTasksOf($away->id, (int) $this->organization->id), 'decided for them');
    }

    public function test_a_delegate_named_after_the_step_started_may_decide(): void
    {
        [$away, $delegate] = [$this->member('viewer'), $this->member('viewer')];
        $this->template([$this->step(['approver_user_ids' => [$away->id]])]);
        $request = $this->submit($this->member('editor'));
        $this->decide($delegate, $request, 'approve')->assertForbidden();

        ApprovalGate::resolveDelegatesWith(fn (int $approverId) => $approverId === (int) $away->id ? (int) $delegate->id : null);
        $this->decide($delegate, $request, 'approve')->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame((int) $away->id, (int) $this->audit('approval_decided')[0]['on_behalf_of_user_id']);
    }

    public function test_reassign_moves_open_decisions_and_skips_where_the_new_person_cannot_decide(): void
    {
        [$leaving, $successor] = [$this->member('viewer'), $this->member('viewer')];
        $editor = $this->member('editor');
        $this->template([$this->step(['approver_user_ids' => [$leaving->id]])]);
        $request = $this->submit($editor);

        $this->as($this->member('editor'))->postJson('/api/v1/approvals/reassign', ['from_user_id' => $leaving->id, 'to_user_id' => $successor->id])->assertForbidden();
        // To the submitter: refused by no self-approval, nothing moves
        $this->assertSame(0, ApprovalGate::reassign((int) $this->organization->id, $leaving->id, $editor->id));
        $this->as($this->orgUser)->postJson('/api/v1/approvals/reassign', ['from_user_id' => $leaving->id, 'to_user_id' => $successor->id])
            ->assertOk()->assertJsonPath('data.moved', 1);
        $this->assertCount(0, ApprovalGate::pendingTasksOf($leaving->id, (int) $this->organization->id));
        $this->assertCount(1, ApprovalGate::pendingTasksOf($successor->id, (int) $this->organization->id));
        $this->assertCount(1, $this->audit('approval_reassigned'));
        $this->decide($leaving, $request, 'approve')->assertForbidden();
        $this->decide($successor, $request, 'approve')->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.steps.0.approvers.1.reassigned_from.id', $leaving->id);

        [$owner, $organization] = $this->otherOrganization();
        $this->as($this->orgUser)->postJson('/api/v1/approvals/reassign', ['from_user_id' => $owner->id, 'to_user_id' => $successor->id])->assertNotFound();
    }

    public function test_the_pending_drawer_lists_my_decisions_while_the_module_is_on(): void
    {
        $a = $this->member('viewer');
        $this->template([$this->step(['name' => 'Check', 'approver_user_ids' => [$a->id], 'due_hours' => 24])]);
        $request = $this->submit($this->member('editor'));

        Cache::flush();
        $items = collect($this->as($a)->getJson('/api/v1/pending-tasks?fresh=1')->assertOk()->json('data.groups'))->flatMap(fn ($g) => $g['items']);
        $item = $items->firstWhere('type', 'approvals.decision');
        $this->assertNotNull($item);
        $this->assertSame('dashboard.programOrg.approvalRequest::id='.$request->id, $item['link']);
        $this->assertStringContainsString('Check', $item['subtitle']);

        $this->moduleOff('approvals');
        Cache::flush();
        $items = collect($this->as($a)->getJson('/api/v1/pending-tasks?fresh=1')->assertOk()->json('data.groups'))->flatMap(fn ($g) => $g['items']);
        $this->assertNull($items->firstWhere('type', 'approvals.decision'));
        $this->assertCount(0, ApprovalGate::pendingTasksOf($a->id, (int) $this->organization->id));
    }

    public function test_who_may_read_a_request_and_another_organization_gets_404(): void
    {
        [$a, $stranger] = [$this->member('viewer'), $this->member('viewer')];
        $editor = $this->member('editor');
        $this->template([$this->step(['approver_user_ids' => [$a->id]])]);
        $request = $this->submit($editor);

        $this->as($editor)->getJson("/api/v1/approvals/requests/{$request->id}")->assertOk()
            ->assertJsonPath('data.can.cancel', true)->assertJsonPath('data.can.decide', false)->assertJsonPath('data.my_decision', null);
        $this->as($a)->getJson("/api/v1/approvals/requests/{$request->id}")->assertOk()->assertJsonPath('data.can.decide', true)
            ->assertJsonPath('data.my_decision.step', 'Step');
        $this->as($stranger)->getJson("/api/v1/approvals/requests/{$request->id}")->assertNotFound();
        $this->as($this->orgUser)->getJson("/api/v1/approvals/requests/{$request->id}")->assertOk();
        $this->as($this->orgUser)->getJson("/api/v1/approvals/requests/{$request->id}/history")->assertOk()
            ->assertJsonPath('data.items.0.action', 'approval_submitted');

        // Lists: everyone sees their own and their assigned; approvals.view sees all
        $this->as($stranger)->getJson('/api/v1/approvals/requests')->assertOk()->assertJsonCount(0, 'data.items');
        $this->as($editor)->getJson('/api/v1/approvals/requests?scope=mine')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.current_steps.0.name', 'Step');
        $this->as($a)->getJson('/api/v1/approvals/requests?scope=assigned&status=open')->assertOk()->assertJsonCount(1, 'data.items');
        $this->as($this->orgUser)->getJson('/api/v1/approvals/requests?status=pending')->assertOk()->assertJsonPath('data.meta.total', 1)->assertJsonPath('data.meta.scope', 'all');
        $this->as($this->orgUser)->getJson('/api/v1/approvals/requests?subject_type=program_application&subject_id='.$this->application->id)->assertOk()->assertJsonCount(1, 'data.items');

        [$owner, $organization] = $this->otherOrganization();
        $this->moduleOn('approvals', $organization);
        foreach (['getJson' => '', 'postJson' => '/decide'] as $method => $suffix) {
            $this->as($owner)->{$method}("/api/v1/approvals/requests/{$request->id}{$suffix}", ['decision' => 'approve'])->assertNotFound();
        }
        foreach (['resubmit', 'cancel', 'retry'] as $action) {
            $this->as($owner)->postJson("/api/v1/approvals/requests/{$request->id}/{$action}")->assertNotFound();
        }
        $this->as($owner)->getJson('/api/v1/approvals/requests')->assertOk()->assertJsonCount(0, 'data.items');
        $this->as($owner)->getJson('/api/v1/approvals/inbox')->assertOk()->assertJsonPath('data.count', 0);
    }

    public function test_decide_validation(): void
    {
        $a = $this->member('viewer');
        $this->template([$this->step(['approver_user_ids' => [$a->id]])]);
        $request = $this->submit($this->member('editor'));
        $this->decide($a, $request, 'maybe')->assertStatus(422)->assertJsonValidationErrors('decision');
        $this->decide($a, $request, 'approve', ['comment' => str_repeat('x', 5001)])->assertStatus(422)->assertJsonValidationErrors('comment');
        $this->decide($a, $request, 'return', ['comment' => 'fix', 'edits' => ['note' => 'x']])->assertStatus(422)->assertJsonValidationErrors('edits');
        $this->as($a)->postJson('/api/v1/approvals/requests/999999/decide', ['decision' => 'approve'])->assertNotFound();
        $this->assertSame('pending', ApprovalRequest::find($request->id)->status);
    }
}
