<?php

namespace App\Modules\Mentorship\Http\Controllers;

use App\Models\Milestones\MilestoneCompletionSubmission;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\ProgramMilestone;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Http\Controllers\AccessController;
use App\Modules\Mentorship\Services\MentorshipService;
use App\Modules\Mentorship\Support\MentorshipModule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The applicant's side of mentorship (Phase 10C): choose funding or mentorship when the plan offers a choice, see a
 * mentorship milestone, the coach's free times, book a session, and answer the completion questions. Only the
 * applicant's own records of organizations with the module on; anything else answers 404.
 */
class ApplicantMentorshipController extends AccessController
{
    /** What the applicant does not see of a mentorship milestone: the coach's fee and payment order */
    private const HIDDEN = ['coach_fee_per_session', 'coach_order_id', 'late_notified_at'];

    public function __construct(private MentorshipService $service)
    {
    }

    /** POST my/mentorship/applications/{application}/award-choice {choice: funding|mentorship} */
    public function choose(Request $request, $application): JsonResponse
    {
        $record = $this->application($request, $application);
        $validated = $request->validate(['choice' => ['required', Rule::in(MentorshipModule::KINDS)]]);
        $saved = $this->service->choose($request->user(), $record, $validated['choice']);

        return $this->ok('Your choice is saved.', [
            'award_option' => $saved->award_option ?: 'all',
            'award_choice' => $saved->award_choice,
            'funding_setup_status' => $saved->funding_setup_status,
            'not_chosen' => $this->service->notChosen($saved),
        ]);
    }

    /** GET my/mentorship/milestones/{milestone} */
    public function show(Request $request, $milestone): JsonResponse
    {
        return $this->ok('Mentorship milestone', $this->detail($this->milestone($request, $milestone)));
    }

    /** GET my/mentorship/milestones/{milestone}/slots?from=&to=&timezone= : the coach's free times */
    public function slots(Request $request, $milestone): JsonResponse
    {
        $record = $this->milestone($request, $milestone);

        return $this->ok('Free times', $this->service->slots($request->user(), $record, $request->only(['from', 'to', 'timezone'])));
    }

    /** POST my/mentorship/milestones/{milestone}/sessions {starts_at | date+time, timezone?, note?} */
    public function book(Request $request, $milestone): JsonResponse
    {
        $record = $this->milestone($request, $milestone);
        $this->service->book($request->user(), $record, $request->only(['starts_at', 'date', 'time', 'timezone', 'note']));

        return $this->ok('Session booked.', $this->detail($record->fresh()), 201);
    }

    /** POST my/mentorship/milestones/{milestone}/completion {answers: [{id, answer}]} */
    public function complete(Request $request, $milestone): JsonResponse
    {
        $record = $this->milestone($request, $milestone);
        $validated = $request->validate([
            'answers' => 'present|array|max:'.MentorshipModule::MAX_QUESTIONS,
            'answers.*.id' => 'required|string|max:20',
            'answers.*.answer' => 'nullable|string|max:5000',
        ]);
        $this->service->submitCompletion($request->user(), $record, $validated['answers']);

        return $this->ok('Your answers are sent for review.', $this->detail($record->fresh()), 201);
    }

    private function detail(ProgramMilestone $milestone): array
    {
        $rows = $this->service->applicantSessions($milestone);

        return [
            'milestone' => $milestone->makeHidden(self::HIDDEN)->toArray(),
            'progress' => $this->withoutPayment($this->service->progress($milestone, true)),
            'sessions' => $this->service->sessionList($milestone, $rows),
            'submissions' => MilestoneCompletionSubmission::where('milestone_id', $milestone->id)->orderByDesc('attempt_number')->get()
                ->map(fn ($s) => $this->service->submissionSummary($s, true))->values(),
        ];
    }

    private function withoutPayment(array $progress): array
    {
        unset($progress['coach_payment'], $progress['approval']);

        return $progress;
    }

    /** The applicant's own mentorship milestone of a plan they can see, or 404 */
    private function milestone(Request $request, $id): ProgramMilestone
    {
        $milestone = is_numeric($id) ? ProgramMilestone::with('application.program')->find((int) $id) : null;
        $application = $milestone?->application;
        if (! $milestone || ! $milestone->isMentorship() || ! $application || (int) $application->user_id !== (int) $request->user()->id
            || in_array($application->funding_setup_status, [null, '', 'not_started', 'in_progress'], true)
            || ! MentorshipModule::on($milestone)) {
            throw new AccessRefused('Mentorship milestone not found.', 'not_found', 404);
        }

        return $milestone;
    }

    private function application(Request $request, $id): ProgramApplication
    {
        $application = is_numeric($id) ? ProgramApplication::with('program')->find((int) $id) : null;
        if (! $application || (int) $application->user_id !== (int) $request->user()->id || ! MentorshipModule::on($application)) {
            throw new AccessRefused('Application not found.', 'not_found', 404);
        }

        return $application;
    }
}
