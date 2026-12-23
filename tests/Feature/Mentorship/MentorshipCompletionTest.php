<?php

namespace Tests\Feature\Mentorship;

use App\Models\Auth\User;
use App\Models\Communication\Meeting;
use App\Models\Milestones\MilestoneCompletionSubmission;
use App\Models\Programs\ProgramMilestone;
use App\Models\ReviewerOrder;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Approvals\Services\TemplateService;

/** Finishing a mentorship milestone: the answers, approval (or an approval template), the coach's payment, and changes after activation. */
class MentorshipCompletionTest extends MentorshipTestCase
{
    private function active(array $overrides = [], bool $withFunding = false): ProgramMilestone
    {
        $milestone = $this->mentorship($overrides);
        if ($withFunding) {
            $this->funding(['amount' => 5000]);
        }
        $this->activate()->assertOk();

        return $milestone->fresh();
    }

    private function answer(ProgramMilestone $milestone, array $answers = [['id' => 'q1', 'answer' => 'How to keep a cash book']])
    {
        return $this->as($this->applicantUser)->postJson("/api/v1/my/mentorship/milestones/{$milestone->id}/completion", ['answers' => $answers]);
    }

    private function approver(): User
    {
        $person = $this->member('super_admin');
        app(TemplateService::class)->create($this->orgUser, (int) $this->organization->id, [
            'name' => 'Mentorship sign-off', 'permission' => 'mentorship.approve', 'status' => 'active',
            'definition' => ['steps' => [['name' => 'Check', 'approver_user_ids' => [$person->id], 'approver_role_ids' => [], 'rule' => 'one']]],
        ]);

        return $person;
    }

    public function test_the_answers_are_sent_once_every_session_is_attended(): void
    {
        $milestone = $this->active();
        $this->pastSession($milestone, 'attended');
        $this->answer($milestone)->assertStatus(422)->assertJsonPath('errors.code', 'sessions_not_done');
        $this->pastSession($milestone, 'attended', null, '2026-12-30');

        $this->answer($milestone, [['id' => 'q2', 'answer' => 'x']])->assertStatus(422); // q1 is required
        $this->answer($milestone, [['id' => 'q1', 'answer' => str_repeat('a', 5001)]])->assertStatus(422);
        $this->answer($milestone)->assertCreated()->assertJsonPath('data.progress.status.value', 'submitted')
            ->assertJsonPath('data.submissions.0.answers.0.answer', 'How to keep a cash book');
        $this->assertSame('completed', $milestone->fresh()->status);
        $this->answer($milestone)->assertStatus(409)->assertJsonPath('errors.code', 'already_submitted');

        // The team is told; the audit names the step, never the answers
        $this->assertStringContainsString('Mentorship ready for review', (string) $this->noticesTo($this->orgUser)->implode(' | '));
        $audit = $this->audit('mentorship_completion_submitted');
        $this->assertCount(1, $audit);
        $this->assertStringNotContainsString('cash book', (string) $audit[0]['changes']);
        // The answers are in the owner's view, not hidden from the team
        $this->as($this->orgUser)->getJson("/api/v1/mentorship/milestones/{$milestone->id}")->assertOk()
            ->assertJsonPath('data.submissions.0.answers.0.answer', 'How to keep a cash book');
        // The old completion routes do not decide mentorship answers
        $submission = MilestoneCompletionSubmission::where('milestone_id', $milestone->id)->firstOrFail();
        $this->as($this->orgUser)->patchJson("/api/v1/programs/completions/{$submission->id}/approve")->assertStatus(422)
            ->assertJsonPath('errors.code', 'use_mentorship_routes');
    }

    public function test_pending_tasks_open_the_setup_tab_not_mprv(): void
    {
        $milestone = $this->active();
        $this->pastSession($milestone, 'attended');
        $this->pastSession($milestone, 'attended', null, '2026-12-30');
        $this->answer($milestone)->assertCreated();

        $items = fn (User $user) => collect($this->as($user)->getJson('/api/v1/pending-tasks?fresh=1')->assertOk()->json('data.groups'))
            ->flatMap(fn ($group) => $group['items']);
        $owner = $items($this->orgUser)->firstWhere('type', 'owner.completion');
        $this->assertNotNull($owner);
        $this->assertSame('Mentorship answers to approve', $owner['title']);
        $this->assertStringContainsString('::funding-setup#milestone-'.$milestone->id, $owner['link']);

        $this->as($this->orgUser)->postJson("/api/v1/mentorship/milestones/{$milestone->id}/send-back", ['reason' => 'More detail'])->assertOk();
        $applicant = $items($this->applicantUser)->firstWhere('type', 'applicant.milestone');
        $this->assertNotNull($applicant);
        $this->assertSame('Mentorship answers sent back: answer again', $applicant['title']);
        $this->assertStringContainsString('::funding-setup#milestone-'.$milestone->id, $applicant['link']);
    }

    public function test_approving_finishes_it_and_opens_the_funding_after_it(): void
    {
        $milestone = $this->active([], true);
        $funding = ProgramMilestone::where('app_id', $this->application->id)->where('sequence_order', 2)->firstOrFail();
        $this->pastSession($milestone, 'attended');
        $this->pastSession($milestone, 'attended', null, '2026-12-30');
        $this->answer($milestone)->assertCreated();

        // A Viewer cannot decide; the applicant never reaches the team's routes
        $this->as($this->member('viewer'))->postJson("/api/v1/mentorship/milestones/{$milestone->id}/approve")->assertForbidden();
        $this->as($this->applicantUser)->postJson("/api/v1/mentorship/milestones/{$milestone->id}/approve")->assertNotFound();

        $this->as($this->member('editor'))->postJson("/api/v1/mentorship/milestones/{$milestone->id}/approve", ['note' => 'Well done'])->assertOk()
            ->assertJsonPath('data.status', 'approved');
        $this->assertSame('completion_approved', $milestone->fresh()->status);
        $this->assertSame('approved', $funding->fresh()->fund_release_status, 'the funding milestone after it opens');
        $this->assertSame(0, ReviewerOrder::where('order_type', 'mentorship')->count(), 'no fee, no payment order');
        $this->assertStringContainsString('Mentorship milestone approved', (string) $this->noticesTo($this->applicantUser)->implode(' | '));
        $this->assertCount(1, $this->audit('mentorship_completion_approved'));
        $this->as($this->orgUser)->postJson("/api/v1/mentorship/milestones/{$milestone->id}/approve")->assertStatus(422)->assertJsonPath('errors.code', 'nothing_to_decide');
    }

    public function test_sent_back_answers_are_sent_again(): void
    {
        $milestone = $this->active();
        $this->pastSession($milestone, 'attended');
        $this->pastSession($milestone, 'attended', null, '2026-12-30');
        $this->answer($milestone)->assertCreated();

        $this->as($this->orgUser)->postJson("/api/v1/mentorship/milestones/{$milestone->id}/send-back", [])->assertStatus(422);
        $this->as($this->orgUser)->postJson("/api/v1/mentorship/milestones/{$milestone->id}/send-back", ['reason' => 'Say what you changed'])->assertOk()
            ->assertJsonPath('data.milestone.progress.status.value', 'sent_back');
        $this->assertSame('completion_rejected', $milestone->fresh()->status);
        $this->assertStringContainsString('Say what you changed', (string) $this->noticesTo($this->applicantUser)->implode(' | '));

        $this->answer($milestone, [['id' => 'q1', 'answer' => 'Cash book'], ['id' => 'q2', 'answer' => 'I file receipts']])->assertCreated()
            ->assertJsonPath('data.submissions.0.attempt', 2);
        $this->assertCount(1, $this->audit('mentorship_completion_sent_back'));
    }

    public function test_an_approval_template_decides_and_the_coach_is_paid_for_sessions_attended(): void
    {
        $this->moduleOn('approvals');
        $approver = $this->approver();
        $milestone = $this->active(['coach_fee_per_session' => 1500, 'sessions_required' => 3]);
        foreach (['2026-12-28', '2026-12-30', '2027-01-01'] as $day) {
            $this->pastSession($milestone, 'attended', null, $day);
        }
        $this->pastSession($milestone, 'missed', null, '2026-12-29'); // a missed session is not paid
        $this->answer($milestone, [['id' => 'q1', 'answer' => 'Pricing']])->assertCreated();

        $editor = $this->member('editor');
        $id = $this->as($editor)->postJson("/api/v1/mentorship/milestones/{$milestone->id}/approve")->assertStatus(202)
            ->assertJsonPath('data.status', 'pending_approval')->json('data.approval_request_id');
        $this->assertSame('completed', $milestone->fresh()->status, 'nothing happens before the last approval');
        $this->as($this->orgUser)->getJson("/api/v1/mentorship/milestones/{$milestone->id}")->assertJsonPath('data.progress.status.value', 'pending_approval');
        $this->as($this->orgUser)->postJson("/api/v1/mentorship/milestones/{$milestone->id}/send-back", ['reason' => 'x'])->assertStatus(409)->assertJsonPath('errors.code', 'approval_pending');

        $this->as($approver)->postJson("/api/v1/approvals/requests/{$id}/decide", ['decision' => 'approve'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame('completion_approved', $milestone->fresh()->status);
        $order = ReviewerOrder::where('order_type', 'mentorship')->firstOrFail();
        $this->assertSame($this->coach->id, (int) $order->reviewer_id);
        $this->assertEquals(4500.0, (float) $order->fee_amount, 'fee × sessions attended');
        $this->assertSame('approved', $order->work_status);
        $this->assertSame($this->program->id, (int) $order->program_id);
        $this->assertSame($order->id, (int) $milestone->fresh()->coach_order_id);
        // The coach has no payout wallet yet: the order waits unpaid and can be paid again from the milestone
        $this->assertContains($order->fresh()->payment_status, ['unpaid', 'failed']);
        $this->as($this->orgUser)->postJson("/api/v1/mentorship/milestones/{$milestone->id}/coach-payment")->assertStatus(422);
        $this->assertCount(1, $this->audit('mentorship_coach_order_created'));
        // The order shows in the coach's and the owner's order lists
        $this->as($this->coach)->getJson('/api/v1/programs/reviewer/orders')->assertOk()->assertJsonPath('data.0.order_type', 'mentorship');
    }

    public function test_a_rejected_approval_sends_the_answers_back(): void
    {
        $this->moduleOn('approvals');
        $approver = $this->approver();
        $milestone = $this->active();
        $this->pastSession($milestone, 'attended');
        $this->pastSession($milestone, 'attended', null, '2026-12-30');
        $this->answer($milestone)->assertCreated();
        $id = $this->as($this->member('editor'))->postJson("/api/v1/mentorship/milestones/{$milestone->id}/approve")->assertStatus(202)->json('data.approval_request_id');
        $this->as($approver)->postJson("/api/v1/approvals/requests/{$id}/decide", ['decision' => 'reject', 'comment' => 'Too short'])->assertOk();
        $this->assertSame('completion_rejected', $milestone->fresh()->status);
        $this->assertSame(ApprovalRequest::REJECTED, ApprovalRequest::find($id)->status);
    }

    public function test_only_the_program_owner_changes_the_coach_after_activation_and_the_new_coach_takes_over(): void
    {
        $this->officeHours($this->coach, ['Tuesday'], '09:00', '12:00');
        $milestone = $this->active(['sessions_required' => 3, 'coach_fee_per_session' => 1000]);
        $attended = $this->pastSession($milestone, 'attended');
        $this->bookSession($milestone)->assertCreated();
        $future = Meeting::where('linkable_id', $milestone->id)->where('linkable_type', 'mentorship_milestone')->whereNull('attendance')->firstOrFail();
        $newCoach = $this->coachOf($this->program, 7);

        // An Editor holds mentorship.edit but is not the program owner
        $this->as($this->member('editor'))->postJson("/api/v1/mentorship/milestones/{$milestone->id}/change", ['coach_user_id' => $newCoach->id])
            ->assertForbidden()->assertJsonPath('errors.code', 'owner_approval_required');
        $this->as($this->orgUser)->postJson("/api/v1/mentorship/milestones/{$milestone->id}/change", ['coach_user_id' => $this->person()->id])->assertStatus(422);
        $this->as($this->orgUser)->postJson("/api/v1/mentorship/milestones/{$milestone->id}/change", ['sessions_required' => 0])->assertStatus(422);
        $this->as($this->orgUser)->postJson("/api/v1/mentorship/milestones/{$milestone->id}/change", [])->assertStatus(422)->assertJsonPath('errors.code', 'no_change');

        $this->as($this->orgUser)->postJson("/api/v1/mentorship/milestones/{$milestone->id}/change", ['coach_user_id' => $newCoach->id, 'reason' => 'Peter moved'])
            ->assertOk()->assertJsonPath('data.status', 'changed')->assertJsonPath('data.milestone.progress.sessions_attended', 1);
        $this->assertSame($newCoach->id, (int) $milestone->fresh()->coach_user_id);
        $future->refresh();
        $this->assertSame('cancelled', $future->status, "the old coach's future session is cancelled");
        $this->assertSame($this->coach->id, (int) $future->cancelled_by, 'cancelled by the host side, so it never counts against the applicant');
        $this->assertSame('attended', $attended->fresh()->attendance);
        $this->assertStringContainsString('New mentorship to lead', (string) $this->noticesTo($newCoach)->implode(' | '));
        $this->assertStringContainsString('Mentorship handed over', (string) $this->noticesTo($this->coach)->implode(' | '));
        $change = $this->audit('mentorship_changed');
        $this->assertCount(1, $change);
        $this->assertSame($this->coach->id, $change[0]['changes_array']['coach_user_id']['old']);
        $this->assertSame($newCoach->id, $change[0]['changes_array']['coach_user_id']['new']);
        // The old coach still sees the session they led
        $this->as($this->coach)->getJson("/api/v1/my/mentorship/coaching/{$milestone->id}")->assertOk()->assertJsonPath('data.is_my_milestone', false);
        // Sessions cannot go below the sessions attended
        $this->as($this->orgUser)->postJson("/api/v1/mentorship/milestones/{$milestone->id}/change", ['sessions_required' => 1])->assertStatus(200);
        $this->as($this->orgUser)->postJson("/api/v1/mentorship/milestones/{$milestone->id}/change", ['sessions_required' => 2])->assertOk();

        // Each coach is paid for the sessions they led
        $this->pastSession($milestone, 'attended', $newCoach, '2027-01-02');
        $this->answer($milestone)->assertCreated();
        $this->as($this->orgUser)->postJson("/api/v1/mentorship/milestones/{$milestone->id}/approve")->assertOk();
        $orders = ReviewerOrder::where('order_type', 'mentorship')->orderBy('reviewer_id')->get()->keyBy('reviewer_id');
        $this->assertCount(2, $orders);
        $this->assertEquals(1000.0, (float) $orders[$this->coach->id]->fee_amount);
        $this->assertEquals(1000.0, (float) $orders[$newCoach->id]->fee_amount);
    }

    public function test_with_an_approval_template_for_edits_the_change_waits_for_approval(): void
    {
        $this->moduleOn('approvals');
        $approver = $this->member('super_admin');
        app(TemplateService::class)->create($this->orgUser, (int) $this->organization->id, [
            'name' => 'Mentorship changes', 'permission' => 'mentorship.edit', 'status' => 'active',
            'definition' => ['steps' => [['name' => 'Owner', 'approver_user_ids' => [$approver->id], 'approver_role_ids' => [], 'rule' => 'one']]],
        ]);
        $milestone = $this->active();
        $id = $this->as($this->member('editor'))->postJson("/api/v1/mentorship/milestones/{$milestone->id}/change", ['sessions_required' => 5])
            ->assertStatus(202)->assertJsonPath('data.status', 'pending_approval')->json('data.approval_request_id');
        $this->assertSame(2, (int) $milestone->fresh()->sessions_required);
        $this->as($approver)->postJson("/api/v1/approvals/requests/{$id}/decide", ['decision' => 'approve'])->assertOk();
        $this->assertSame(5, (int) $milestone->fresh()->sessions_required);
        $this->assertCount(1, $this->audit('mentorship_changed'));
    }
}
