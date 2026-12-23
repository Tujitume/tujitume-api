<?php

namespace Tests\Feature\Approvals;

use App\Models\Auth\User;
use App\Models\Programs\Disbursement;
use App\Models\Programs\ProgramMilestone;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Approvals\ApprovalGate;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Approvals\Models\ApprovalTemplate;
use App\Modules\Approvals\Services\Engine;
use App\Modules\Approvals\Services\TemplateService;
use App\Service\LiprMpesa\LiprW2W;

/**
 * The first adapter (Q-04): a funding release over KES 500,000 waits for Program Manager → Finance Manager; up to it,
 * the owner approves. While waiting no money moves; after the last approval the same release runs once, as the person
 * who asked for it, with every check of the release run again.
 */
class FundingReleaseTest extends ApprovalsTestCase
{
    private object $lipr;

    private User $releaser;

    private User $manager;

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lipr = new class extends LiprW2W
        {
            public int $sent = 0;

            public function __construct()
            {
            }

            public function send($amount, string $receiver_wallet, string $payer_wallet, $milestone = null, array $options = [])
            {
                $this->sent++;
                $disbursement = Disbursement::create([
                    'amount' => $milestone->amount, 'milestone_id' => $milestone->id, 'wallet_id' => $milestone->application?->program?->wallet?->id,
                    'recipient_type' => 'business_owner', 'payment_method' => 'mpesa_mobile', 'currency' => 'KES', 'status' => 'pending',
                    'authorized_by' => $milestone->application->program_owner_id,
                ]);

                return ['success' => true, 'disbursement' => $disbursement, 'reference' => 'REF-'.$this->sent, 'message' => 'ok'];
            }
        };
        $this->app->instance(LiprW2W::class, $this->lipr);
        $this->organization->forceFill(['lipr_wallet' => 'ORG-MAIN'])->save();
        $this->wallet->forceFill(['balance' => 5000000])->save();
        $this->applicantUser->forceFill(['lipr_wallet' => '254700000001'])->save();

        $this->releaser = $this->member('super_admin'); // releases (the owner, Super Admins and Admins may: Q-08 b)
        $pm = $this->customRole(['funding.view' => 'organization'], 'Program Manager');
        $fm = $this->customRole(['funding.view' => 'organization'], 'Finance Manager');
        $this->manager = $this->holder($pm);
        $this->finance = $this->holder($fm);
        app(TemplateService::class)->create($this->orgUser, (int) $this->organization->id, [
            'name' => 'Funding release', 'permission' => 'funding.pay', 'status' => 'active',
            'definition' => ['steps' => [
                ['name' => 'Owner check', 'approver_user_ids' => [$this->orgUser->id], 'conditions' => [['field' => 'amount', 'operator' => 'lte', 'value' => 500000]]],
                ['name' => 'Program Manager', 'approver_role_ids' => [$pm->id], 'conditions' => [['field' => 'amount', 'operator' => 'gt', 'value' => 500000]]],
                ['name' => 'Finance Manager', 'approver_role_ids' => [$fm->id], 'conditions' => [['field' => 'amount', 'operator' => 'gt', 'value' => 500000]]],
            ]],
        ]);
    }

    private function milestone(int $amount, int $order = 1): ProgramMilestone
    {
        return ProgramMilestone::factory()->create([
            'app_id' => $this->application->id, 'sequence_order' => $order, 'status' => 'approved', 'is_template' => false,
            'fund_release_status' => 'approved', 'amount' => $amount,
        ]);
    }

    private function release(User $user, ProgramMilestone $milestone)
    {
        return $this->as($user)->postJson("/api/v1/programs/milestones/{$milestone->id}/release-funds", ['type' => 'pay_from_wallet']);
    }

    public function test_with_the_module_off_a_release_moves_money_at_once_as_today(): void
    {
        $this->moduleOff('approvals');
        $milestone = $this->milestone(750000);
        $this->release($this->releaser, $milestone)->assertOk()->assertJsonPath('data.reference', 'REF-1');
        $this->assertSame(1, $this->lipr->sent);
        $this->assertSame('processing', $milestone->fresh()->fund_release_status);
        $this->assertSame(0, ApprovalRequest::count());
    }

    public function test_a_big_release_waits_for_both_approvers_then_runs_once(): void
    {
        $milestone = $this->milestone(750000);
        $balance = (float) $this->wallet->fresh()->balance;

        $res = $this->release($this->releaser, $milestone)->assertStatus(202)->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'pending_approval');
        $id = $res->json('data.approval_request_id');
        $this->assertSame(0, $this->lipr->sent);
        $this->assertSame('approved', $milestone->fresh()->fund_release_status, 'nothing moved');
        $this->assertSame($balance, (float) $this->wallet->fresh()->balance);

        // A second click: the same request, still no money
        $this->release($this->releaser, $milestone)->assertStatus(202)->assertJsonPath('data.approval_request_id', $id);
        $this->assertSame(1, ApprovalRequest::count());

        $request = ApprovalRequest::find($id);
        $this->assertSame(['skipped', 'active', 'waiting'], $request->currentSteps()->pluck('status')->all());
        $this->assertSame('Release of KES 750,000 for milestone 1 of '.($this->application->startup_name ?: $this->application->contact_person_name ?: 'application #'.$this->application->id), $request->label);
        $this->decide($this->manager, $request, 'approve')->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertSame(0, $this->lipr->sent);
        $this->decide($this->finance, $request, 'approve', ['comment' => 'Paid from the Q1 budget'])->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.action_status', 'done');

        $this->assertSame(1, $this->lipr->sent);
        $this->assertSame('processing', $milestone->fresh()->fund_release_status);
        $this->assertLessThan($balance - 750000 + 1, (float) $this->wallet->fresh()->balance);
        $released = $this->audit('approval_funds_released');
        $this->assertCount(1, $released);
        $this->assertSame((int) $this->releaser->id, (int) $released[0]['actor_user_id'], 'acted as the person who asked');
        $this->assertSame('REF-1', $released[0]['changes_array']['reference']['new']);
        $this->assertSame(750000, $released[0]['changes_array']['amount']['new']);

        // Never twice: running the action again, or releasing again, does nothing more
        app(Engine::class)->runAction($request->fresh());
        $this->release($this->releaser, $milestone)->assertStatus(422);
        $this->assertSame(1, $this->lipr->sent);
    }

    public function test_up_to_the_threshold_one_owner_approval_and_without_a_matching_step_no_approval(): void
    {
        $milestone = $this->milestone(300000);
        $id = $this->release($this->releaser, $milestone)->assertStatus(202)->json('data.approval_request_id');
        $this->decide($this->orgUser, ApprovalRequest::find($id), 'approve')->assertOk()->assertJsonPath('data.action_status', 'done');
        $this->assertSame(1, $this->lipr->sent);

        // Only the big steps left: a small release needs nobody
        $template = ApprovalTemplate::first();
        $definition = $template->currentVersion()->definition;
        array_shift($definition['steps']);
        app(TemplateService::class)->update($this->orgUser, $template, ['definition' => $definition]);
        ProgramMilestone::whereKey($milestone->id)->update(['fund_release_status' => 'released']);
        $small = $this->milestone(200000, 2);
        $this->release($this->releaser, $small)->assertOk();
        $this->assertSame(2, $this->lipr->sent);
    }

    public function test_a_changed_amount_voids_the_approval_and_nothing_is_paid(): void
    {
        $milestone = $this->milestone(750000);
        $id = $this->release($this->releaser, $milestone)->json('data.approval_request_id');
        $request = ApprovalRequest::find($id);
        $this->decide($this->manager, $request, 'approve')->assertOk();

        $milestone->update(['amount' => 900000]);
        $this->decide($this->finance, $request, 'approve')->assertStatus(409)->assertJsonPath('errors.code', 'subject_changed');
        $this->assertSame('voided', $request->fresh()->status);
        $this->assertSame(0, $this->lipr->sent);

        // Released again: a new request for the new amount
        $this->release($this->releaser, $milestone)->assertStatus(202);
        $this->assertSame(900000, (int) ApprovalRequest::latest('id')->first()->context['amount']);
    }

    public function test_a_failed_release_is_kept_and_retried_after_a_top_up(): void
    {
        $milestone = $this->milestone(750000);
        $id = $this->release($this->releaser, $milestone)->json('data.approval_request_id');
        $request = ApprovalRequest::find($id);
        $this->decide($this->manager, $request, 'approve');
        $this->wallet->forceFill(['balance' => 1000])->save();
        $this->decide($this->finance, $request, 'approve')->assertOk()->assertJsonPath('data.action_status', 'failed');
        $this->assertStringContainsString('does not cover', (string) $request->fresh()->action_error);
        $this->assertSame(0, $this->lipr->sent);

        $this->wallet->forceFill(['balance' => 5000000])->save();
        $this->as($this->releaser)->postJson("/api/v1/approvals/requests/{$id}/retry")->assertOk()->assertJsonPath('data.action_status', 'done');
        $this->assertSame(1, $this->lipr->sent);
    }

    public function test_returned_then_released_again_resubmits(): void
    {
        $milestone = $this->milestone(750000);
        $id = $this->release($this->releaser, $milestone)->json('data.approval_request_id');
        $this->decide($this->manager, ApprovalRequest::find($id), 'return', ['comment' => 'Attach the invoice'])->assertOk();
        $this->release($this->member('super_admin'), $milestone)->assertStatus(409)->assertJsonPath('errors.code', 'approval_returned');
        $this->release($this->releaser, $milestone)->assertStatus(202)->assertJsonPath('data.approval_request_id', $id);
        $this->assertSame(2, ApprovalRequest::find($id)->round);
        $this->assertSame('pending', ApprovalRequest::find($id)->status);
    }

    public function test_a_bypass_role_releases_at_once_and_is_recorded(): void
    {
        $template = ApprovalTemplate::first();
        $definition = $template->currentVersion()->definition;
        $definition['bypass_role_ids'] = [AccessRole::whereNull('organization_id')->where('key', 'super_admin')->value('id')];
        app(TemplateService::class)->update($this->orgUser, $template, ['definition' => $definition]);

        $milestone = $this->milestone(750000);
        $this->release($this->releaser, $milestone)->assertOk()->assertJsonPath('data.reference', 'REF-1');
        $this->assertSame(1, $this->lipr->sent);
        $request = ApprovalRequest::first();
        $this->assertTrue($request->bypassed);
        $this->assertSame('done', $request->action_status);
        $this->assertCount(1, $this->audit('approval_bypassed'));
    }

    public function test_the_card_paths_cannot_wait_so_they_are_refused_while_a_template_covers_them(): void
    {
        $milestone = $this->milestone(750000);
        $this->as($this->orgUser)->postJson('/api/v1/programs/program-milestone', ['listing' => $milestone->id, 'stripeToken' => 'tok_test'])
            ->assertStatus(409)->assertJsonPath('errors.code', 'approval_required');
        $this->as($this->orgUser)->postJson('/api/v1/programs/program-milestone-release-bulk', ['pitch_ids' => [$this->application->id], 'stripeToken' => 'tok_test'])
            ->assertStatus(409)->assertJsonPath('errors.code', 'approval_required');
        $this->assertSame(0, ApprovalRequest::count());
    }

    public function test_an_approver_without_funding_view_is_not_asked(): void
    {
        $blind = $this->customRole(['applications.view' => 'organization'], 'No funding');
        $template = ApprovalTemplate::first();
        $definition = $template->currentVersion()->definition;
        $definition['steps'][1]['approver_role_ids'] = [$blind->id];
        app(TemplateService::class)->update($this->orgUser, $template, ['definition' => $definition]);
        $person = $this->member('internal_reviewer'); // a Business Coach: no funding.view (Q-14)
        $this->give($person, $blind);

        $id = $this->release($this->releaser, $this->milestone(750000))->assertStatus(202)->json('data.approval_request_id');
        $this->assertSame([], ApprovalGate::pendingTasksOf($person->id, (int) $this->organization->id)->all());
        // The owner fills in for a step nobody can decide
        $this->assertCount(1, ApprovalGate::pendingTasksOf($this->orgUser->id, (int) $this->organization->id));
        $this->assertSame('fallback', ApprovalRequest::find($id)->assignees()->value('source'));
    }
}
