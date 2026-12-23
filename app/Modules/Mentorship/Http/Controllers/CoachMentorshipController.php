<?php

namespace App\Modules\Mentorship\Http\Controllers;

use App\Models\Communication\Meeting;
use App\Models\Programs\ProgramMilestone;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Http\Controllers\AccessController;
use App\Modules\Mentorship\Services\MentorshipService;
use App\Modules\Mentorship\Support\MentorshipModule;
use App\Modules\Mentorship\Support\ProgramCoaches;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The coach's Mentorship page (Phase 10C): the mentorship milestones they lead (active plans, organizations with the
 * module on), each with its sessions, and Attended / Missed on the sessions they hosted. A coach who handed a milestone
 * over still sees it to mark the sessions they led. The completion answers are never shown here. Service providers
 * cannot coach a mentorship milestone: 403.
 */
class CoachMentorshipController extends AccessController
{
    public function __construct(private MentorshipService $service)
    {
    }

    /** GET my/mentorship/coaching?status=current|completed|all */
    public function index(Request $request): JsonResponse
    {
        $user = $this->coach($request);
        $status = in_array($request->query('status'), ['current', 'completed', 'all'], true) ? $request->query('status') : 'all';
        $items = ProgramMilestone::with('application.program')
            ->where('milestone_type', ProgramMilestone::TYPE_MENTORSHIP)
            ->where('coach_user_id', $user->id)
            ->whereHas('application', fn ($q) => $q->where('funding_setup_status', 'completed'))
            ->orderByDesc('id')->limit(300)->get()
            ->filter(fn (ProgramMilestone $m) => MentorshipModule::on($m))
            ->filter(fn (ProgramMilestone $m) => $status === 'all'
                || ($status === 'completed' ? $m->status === 'completion_approved' : $m->status !== 'completion_approved'))
            ->map(fn (ProgramMilestone $m) => $this->card($m))
            ->values();

        return $this->ok('Mentorship', ['items' => $items]);
    }

    /** GET my/mentorship/coaching/{milestone} */
    public function show(Request $request, $milestone): JsonResponse
    {
        $user = $this->coach($request);
        $record = $this->milestone($user, $milestone);

        return $this->ok('Mentorship milestone', $this->card($record, true));
    }

    /** POST my/mentorship/coaching/{milestone}/sessions/{meeting}/attendance {attendance: attended|missed, note?} */
    public function attendance(Request $request, $milestone, $meeting): JsonResponse
    {
        $user = $this->coach($request);
        $record = $this->milestone($user, $milestone);
        $this->service->markAttendance($user, $record, $meeting, $request->only(['attendance', 'note']));

        return $this->ok('Attendance saved.', $this->card($record->fresh(), true));
    }

    private function card(ProgramMilestone $milestone, bool $withSessions = false): array
    {
        $application = $milestone->application;
        $rows = $this->service->applicantSessions($milestone);
        $progress = $this->service->progress($milestone, false);
        unset($progress['approval']);

        $card = [
            'id' => (int) $milestone->id,
            'title' => $milestone->title,
            'description' => $milestone->description,
            'expected_outcomes' => $milestone->expected_outcomes,
            'topics' => $milestone->topics,
            'sequence_order' => (int) $milestone->sequence_order,
            'session_minutes' => (int) $milestone->session_minutes,
            'session_format' => $milestone->session_format,
            'session_place' => $milestone->session_place,
            'session_address' => $milestone->session_address,
            'estimated_completion_date' => $milestone->estimated_completion_date,
            'coach_fee_per_session' => $milestone->coach_fee_per_session !== null ? (float) $milestone->coach_fee_per_session : null,
            'is_my_milestone' => (int) $milestone->coach_user_id === (int) request()->user()->id,
            'program' => ['id' => (int) $application->program_id, 'title' => $application->program?->program_title],
            'application_id' => (int) $application->id,
            'business_name' => $application->startup_name,
            'applicant_name' => MentorshipModule::personName($application->user),
            'progress' => $progress,
        ];
        if ($withSessions) {
            $card['sessions'] = collect($this->service->sessionList($milestone, $rows))
                ->map(fn ($s) => $s + ['can_mark' => $s['host_id'] === (int) request()->user()->id && $s['is_past']
                    && ! in_array($s['status'], ['cancelled', 'declined'], true)
                    && ! in_array($milestone->status, ['completed', 'completion_approved'], true)])
                ->values()->all();
        }

        return $card;
    }

    /** Coaches only: service providers cannot coach a mentorship milestone */
    private function coach(Request $request)
    {
        $user = $request->user();
        if (ProgramCoaches::isServiceProvider($user)) {
            throw new AccessRefused('Service providers cannot coach mentorship milestones.', 'forbidden', 403);
        }

        return $user;
    }

    /** A mentorship milestone the person leads, or one where they led a session (before a handover); else 404 */
    private function milestone($user, $id): ProgramMilestone
    {
        $milestone = is_numeric($id) ? ProgramMilestone::with('application.program')->find((int) $id) : null;
        $mine = $milestone && $milestone->isMentorship() && (
            (int) $milestone->coach_user_id === (int) $user->id
            || Meeting::where('linkable_type', MentorshipModule::LINKABLE)->where('linkable_id', $milestone->id)->where('host_id', $user->id)->exists()
        );
        if (! $mine || $milestone->application?->funding_setup_status !== 'completed' || ! MentorshipModule::on($milestone)) {
            throw new AccessRefused('Mentorship milestone not found.', 'not_found', 404);
        }

        return $milestone;
    }
}
