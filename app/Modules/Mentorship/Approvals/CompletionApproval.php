<?php

namespace App\Modules\Mentorship\Approvals;

use App\Models\Auth\User;
use App\Models\Milestones\MilestoneCompletionSubmission;
use App\Models\Programs\ProgramMilestone;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\Features;
use App\Modules\Approvals\ActionFailed;
use App\Modules\Approvals\Contracts\ApprovalHandler;
use App\Modules\Approvals\Contracts\ProvidesContext;
use App\Modules\Approvals\Models\ApprovalDecision;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Mentorship\Services\MentorshipService;
use Illuminate\Database\Eloquent\Model;

/**
 * Approving a mentorship milestone's completion (mentorship.approve) through an approval template (Phase 10C, guide
 * section 13 decision 1). The subject is the applicant's completion submission. A team member clicks Approve: with a
 * template that applies it is sent for approval; after the last approval the milestone is approved as that member
 * (the next milestone opens, the coach's payment order is made). Rejected: the answers go back to the applicant with
 * the approver's comment. Returned: nothing changes; the member can approve again (resubmits) or send it back.
 */
final class CompletionApproval implements ApprovalHandler, ProvidesContext
{
    public const PERMISSION = 'mentorship.approve';

    /** The values a template's conditions can test: the coach's payment (fee × attended sessions) and the sessions */
    public static function contextFields(): array
    {
        return [
            ['field' => 'amount', 'type' => 'number', 'unit' => 'KES'],
            ['field' => 'sessions', 'type' => 'number'],
        ];
    }

    public function approved(ApprovalRequest $request): void
    {
        [$submission, $milestone] = $this->subjectOf($request);
        $submitter = User::find($request->submitted_by);
        if (! $submitter) {
            throw new ActionFailed('The person who asked for this approval no longer has an account.');
        }
        if (Features::onFor($submitter) && ! AccessEngine::can($submitter, self::PERMISSION, $milestone)) {
            throw new ActionFailed('The person who asked for this approval may no longer approve mentorship.');
        }
        if ($submission->decision !== 'pending') {
            throw new ActionFailed('These answers were already decided.');
        }
        $note = isset($request->payload['note']) ? (string) $request->payload['note'] : null;
        app(MentorshipService::class)->finishApproval($milestone, $submission, $submitter, $note);
    }

    public function rejected(ApprovalRequest $request): void
    {
        [$submission, $milestone] = $this->subjectOf($request);
        if ($submission->decision !== 'pending') {
            return;
        }
        $decision = ApprovalDecision::where('approval_request_id', $request->id)->where('decision', ApprovalDecision::REJECT)->orderByDesc('id')->first();
        $reason = trim((string) ($decision?->comment ?? '')) ?: 'The approvers did not approve the answers.';
        app(MentorshipService::class)->finishSendBack($milestone, $submission, $decision ? User::find($decision->user_id) : null, $reason);
    }

    public function returned(ApprovalRequest $request): void
    {
        // Nothing changes: the answers keep waiting; the member who sent it approves again or sends them back
    }

    public function label(Model $subject): string
    {
        $milestone = $subject instanceof MilestoneCompletionSubmission ? ProgramMilestone::find($subject->milestone_id) : null;

        return $milestone ? app(MentorshipService::class)->label($milestone).': completion' : 'Mentorship completion #'.$subject->getKey();
    }

    /** The answers, the sessions and the coach's pay: a change voids the approval */
    public function snapshot(Model $subject): array
    {
        /** @var MilestoneCompletionSubmission $subject */
        $milestone = ProgramMilestone::find($subject->milestone_id);

        return [
            'submission_id' => (int) $subject->getKey(),
            'milestone_id' => (int) $subject->milestone_id,
            'attempt' => (int) $subject->attempt_number,
            'coach_user_id' => $milestone?->coach_user_id ? (int) $milestone->coach_user_id : null,
            'sessions_required' => (int) ($milestone?->sessions_required ?? 0),
            'coach_fee_per_session' => round((float) ($milestone?->coach_fee_per_session ?? 0), 2),
            'sessions_attended' => $milestone ? app(MentorshipService::class)->counts($milestone)['attended'] : 0,
        ];
    }

    public function context(Model $subject): array
    {
        $milestone = $subject instanceof MilestoneCompletionSubmission ? ProgramMilestone::find($subject->milestone_id) : null;

        return $milestone ? app(MentorshipService::class)->completionContext($milestone) : [];
    }

    /** @return array{0: MilestoneCompletionSubmission, 1: ProgramMilestone} */
    private function subjectOf(ApprovalRequest $request): array
    {
        $submission = MilestoneCompletionSubmission::find($request->subject_id);
        $milestone = $submission ? ProgramMilestone::find($submission->milestone_id) : null;
        if (! $submission || ! $milestone || ! $milestone->isMentorship()) {
            throw new ActionFailed('The mentorship milestone no longer exists.');
        }

        return [$submission, $milestone];
    }
}
