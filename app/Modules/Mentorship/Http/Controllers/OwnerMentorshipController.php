<?php

namespace App\Modules\Mentorship\Http\Controllers;

use App\Models\Milestones\MilestoneCompletionSubmission;
use App\Models\Programs\Program;
use App\Models\ReviewerOrder;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Features;
use App\Modules\Access\Http\Controllers\AccessController;
use App\Modules\Mentorship\Services\MentorshipService;
use App\Modules\Mentorship\Support\MentorshipModule;
use App\Modules\Mentorship\Support\ProgramCoaches;
use App\Support\ApiContract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The program organization's side of mentorship milestones (Phase 10C): the coach picker, one milestone with its
 * sessions and answers, the award option, approving or sending back the completion, changing the coach or the sessions
 * after activation, and retrying the coach's payment. Every record is looked up in the person's own organization
 * (another organization's: 404) and each action checks its permission again on the record.
 */
class OwnerMentorshipController extends AccessController
{
    public function __construct(private MentorshipService $service)
    {
    }

    /** GET mentorship/programs/{program}/coaches: the Business Coaches a mentorship milestone can name */
    public function coaches(Request $request, $program): JsonResponse
    {
        $user = $request->user();
        $record = is_numeric($program) ? Program::find((int) $program) : null;
        $organizationId = MentorshipModule::organizationOfProgram($record);
        if (! $record || ! $organizationId || Features::organizationOf($user) !== $organizationId || ! MentorshipModule::onFor($organizationId)) {
            throw new AccessRefused('Program not found.', 'not_found', 404);
        }
        if (! AccessEngine::can($user, 'mentorship.view', $record)) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => 'mentorship.view']);
        }

        return $this->ok('Coaches', [
            'items' => ProgramCoaches::of((int) $record->id)->map(fn ($coach) => ProgramCoaches::summary($coach))->values(),
        ]);
    }

    /** GET mentorship/milestones/{milestone}: the milestone, where it stands, its sessions, answers and payment */
    public function show(Request $request, $milestone): JsonResponse
    {
        $record = MentorshipModule::staffMilestone($request->user(), $milestone);
        MentorshipModule::need($request->user(), 'mentorship.view', $record);

        return $this->ok('Mentorship milestone', $this->detail($record));
    }

    /** PATCH mentorship/applications/{application}/award-option: all milestones in order, or the awardee chooses */
    public function awardOption(Request $request, $application): JsonResponse
    {
        $record = MentorshipModule::staffApplication($request->user(), $application);
        MentorshipModule::need($request->user(), 'mentorship.edit', $record);
        $validated = $request->validate(['award_option' => ['required', Rule::in(MentorshipModule::AWARD_OPTIONS)]]);
        $saved = $this->service->setAwardOption($request->user(), $record, $validated['award_option']);

        return $this->ok('Award option saved.', [
            'award_option' => $saved->award_option ?: 'all',
            'award_choice' => $saved->award_choice,
            'not_chosen' => $this->service->notChosen($saved),
        ]);
    }

    /** POST mentorship/milestones/{milestone}/approve: approve the answers (or send them for approval) */
    public function approve(Request $request, $milestone): JsonResponse
    {
        $record = MentorshipModule::staffMilestone($request->user(), $milestone);
        MentorshipModule::need($request->user(), 'mentorship.approve', $record);
        $validated = $request->validate(['note' => 'nullable|string|max:2000']);
        $result = $this->service->approve($request->user(), $record, $validated['note'] ?? null);
        $pending = $result['status'] === 'pending_approval';

        return $this->ok($pending ? 'Sent for approval. The milestone is approved after the last approval.' : 'Mentorship milestone approved.', [
            'status' => $result['status'],
            'approval_request_id' => $result['approval_request_id'],
            'milestone' => $this->detail($record->fresh()),
        ], $pending ? 202 : 200);
    }

    /** POST mentorship/milestones/{milestone}/send-back: the answers go back to the applicant with what to change */
    public function sendBack(Request $request, $milestone): JsonResponse
    {
        $record = MentorshipModule::staffMilestone($request->user(), $milestone);
        MentorshipModule::need($request->user(), 'mentorship.reject', $record);
        $validated = $request->validate(['reason' => 'required|string|max:2000']);
        $this->service->sendBack($request->user(), $record, $validated['reason']);

        return $this->ok('Sent back to the applicant.', ['milestone' => $this->detail($record->fresh())]);
    }

    /** POST mentorship/milestones/{milestone}/change: a new coach or number of sessions after the plan is active */
    public function change(Request $request, $milestone): JsonResponse
    {
        $record = MentorshipModule::staffMilestone($request->user(), $milestone);
        MentorshipModule::need($request->user(), 'mentorship.edit', $record);
        $result = $this->service->change($request->user(), $record, $request->only(['coach_user_id', 'sessions_required', 'reason']));
        $pending = $result['status'] === 'pending_approval';

        return $this->ok($pending ? 'Sent for approval. The change is made after the last approval.' : 'Mentorship milestone changed.', [
            'status' => $result['status'],
            'approval_request_id' => $result['approval_request_id'],
            'milestone' => $this->detail($record->fresh()),
        ], $pending ? 202 : 200);
    }

    /** POST mentorship/milestones/{milestone}/coach-payment: retry the coach's unpaid or failed payment */
    public function coachPayment(Request $request, $milestone): JsonResponse
    {
        $record = MentorshipModule::staffMilestone($request->user(), $milestone);
        MentorshipModule::need($request->user(), 'mentorship.approve', $record);
        $orders = $this->service->ordersOf($record)->filter(fn (ReviewerOrder $o) => $o->work_status === 'approved' && in_array($o->payment_status, ['unpaid', 'failed'], true));
        if ($orders->isEmpty()) {
            throw new AccessRefused('There is no coach payment to retry.', 'nothing_to_pay', 422);
        }
        $results = $orders->map(fn (ReviewerOrder $o) => ['order_id' => (int) $o->id] + $this->service->payOrder($o))->values();
        $ok = $results->every(fn ($r) => $r['ok']);

        return response()->json([
            'success' => $ok,
            'message' => $ok ? 'Payment started.' : (string) ($results->firstWhere('ok', false)['message'] ?? 'The payment could not be started.'),
            'data' => ['payments' => $results, 'milestone' => $this->detail($record->fresh())],
        ], $ok ? 200 : 422);
    }

    private function detail($milestone): array
    {
        $rows = $this->service->applicantSessions($milestone);

        return [
            'milestone' => $milestone->toArray(),
            'progress' => $this->service->progress($milestone, true),
            'sessions' => $this->service->sessionList($milestone, $rows),
            'submissions' => MilestoneCompletionSubmission::where('milestone_id', $milestone->id)->orderByDesc('attempt_number')->get()
                ->map(fn ($s) => $this->service->submissionSummary($s, true))->values(),
            'coach_orders' => $this->service->ordersOf($milestone)->map(fn (ReviewerOrder $o) => [
                'order_id' => (int) $o->id,
                'coach_id' => (int) $o->reviewer_id,
                'fee_amount' => (float) $o->fee_amount,
                'currency' => $o->currency,
                'payment_status' => ApiContract::statusMeta('reviewer_payment', $o->payment_status),
            ])->values(),
            'can_change' => MentorshipModule::isProgramOwner(request()->user(), $milestone->application->program),
        ];
    }
}
