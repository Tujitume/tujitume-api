<?php

namespace App\Modules\Mentorship\Services;

use App\Models\Auth\User;
use App\Models\Communication\Meeting;
use App\Models\Communication\Schedule;
use App\Models\Milestones\MilestoneCompletionSubmission;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\ProgramMilestone;
use App\Models\ReviewerOrder;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Approvals\ApprovalGate;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Approvals\Services\Engine;
use App\Modules\Mentorship\Approvals\ChangeApproval;
use App\Modules\Mentorship\Approvals\CompletionApproval;
use App\Modules\Mentorship\Support\MentorshipModule;
use App\Modules\Mentorship\Support\ProgramCoaches;
use App\Service\Misc\ErrorLogService;
use App\Service\Program\ApplicationCompletion;
use App\Service\Program\ReviewerPaymentService;
use App\Support\ApiContract;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * A mentorship milestone's life after the plan is active (Phase 10C, guide section 13):
 *   current     every milestone before it is finished: the applicant books sessions with the coach (in the coach's Office
 *               Hours, through Meetings), the coach marks each Attended or Missed ("2 of 4 sessions done");
 *   completion  once enough sessions are attended the applicant answers the completion questions; it is approved
 *               (through an approval template for mentorship.approve when one applies, otherwise by people holding
 *               mentorship.approve on the program, never the submitter) or sent back;
 *   approved    the milestone is finished, the next one opens, no money moves; with a coach fee a Business Coach payment
 *               order is made (fee × attended sessions) and paid from the organization wallet like coach review fees.
 * Changing the coach or the number of sessions after activation needs the program owner (or an approval template for
 * mentorship.edit). A new coach takes over: attended sessions stay counted, the old coach's future sessions are cancelled.
 */
class MentorshipService
{
    public function __construct(private MentorshipNotices $notices)
    {
    }

    // ── Sessions ─────────────────────────────────────────────────────────────────────────────────────────

    /** Every session row linked to the milestone (newest first), through the shared Meetings */
    public function sessionRows(ProgramMilestone $milestone): Collection
    {
        try {
            if (class_exists(\App\Modules\Meetings\Services\MeetingService::class)) {
                return collect(app(\App\Modules\Meetings\Services\MeetingService::class)->forLinkable(MentorshipModule::LINKABLE, (int) $milestone->id));
            }
            if (self::meetingsLinked()) {
                return Meeting::where('linkable_type', MentorshipModule::LINKABLE)->where('linkable_id', $milestone->id)->orderByDesc('id')->get();
            }
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['mentorship_sessions' => $milestone->id]);
        }

        return collect();
    }

    /** The applicant's own session rows (one row per invited person; the applicant's row carries their attendance) */
    public function applicantSessions(ProgramMilestone $milestone): Collection
    {
        $applicantId = (int) ($milestone->application?->user_id ?? 0);

        return $this->sessionRows($milestone)->filter(fn ($row) => (int) $row->client_id === $applicantId)->values();
    }

    /** ['attended', 'missed', 'open' (live and not marked yet), 'upcoming' (open and in the future), 'cancelled'] */
    public function counts(ProgramMilestone $milestone, ?Collection $rows = null): array
    {
        $rows ??= $this->applicantSessions($milestone);
        $now = now();
        $live = fn ($row) => ! in_array((string) $row->status, ['cancelled', 'declined'], true);

        return [
            'attended' => $rows->filter(fn ($row) => $row->attendance === 'attended')->count(),
            'missed' => $rows->filter(fn ($row) => $row->attendance === 'missed')->count(),
            'open' => $rows->filter(fn ($row) => $live($row) && $row->attendance === null)->count(),
            'upcoming' => $rows->filter(fn ($row) => $live($row) && $row->attendance === null && self::startsAt($row)?->gt($now))->count(),
            'cancelled' => $rows->filter(fn ($row) => ! $live($row))->count(),
        ];
    }

    public static function startsAt($row): ?\Carbon\Carbon
    {
        if (! empty($row->starts_at)) {
            return \Carbon\Carbon::parse($row->starts_at, 'UTC');
        }
        if (! empty($row->date) && ! empty($row->time)) {
            try {
                return \Carbon\Carbon::parse(substr((string) $row->date, 0, 10).' '.$row->time, $row->timezone ?: 'UTC')->utc();
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    public static function meetingsLinked(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasColumn('meetings', 'linkable_type') && Schema::hasColumn('meetings', 'attendance');
    }

    public function coachHasOfficeHours(?int $coachId): ?bool
    {
        if (! $coachId) {
            return null;
        }
        try {
            $coach = User::find($coachId);
            if ($coach && class_exists(\App\Modules\Meetings\Services\MeetingService::class)) {
                return (bool) app(\App\Modules\Meetings\Services\MeetingService::class)->hasOfficeHours($coach);
            }
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['mentorship_office_hours' => $coachId]);
        }

        return Schedule::where('user_id', $coachId)->exists();
    }

    // ── Where a milestone stands ─────────────────────────────────────────────────────────────────────────

    public function planActive(ProgramMilestone $milestone): bool
    {
        return ! $milestone->is_template && $milestone->application?->funding_setup_status === 'completed';
    }

    /** It is this milestone's turn: the plan is active, it is not finished and every milestone before it is */
    public function isCurrent(ProgramMilestone $milestone): bool
    {
        return $this->planActive($milestone) && $milestone->status !== 'completion_approved' && $milestone->waitingFor() === null;
    }

    public function isLate(ProgramMilestone $milestone): bool
    {
        $date = $milestone->estimated_completion_date ? substr((string) $milestone->estimated_completion_date, 0, 10) : null;

        return $date !== null && $this->planActive($milestone) && $milestone->status !== 'completion_approved'
            && $date < now()->toDateString();
    }

    public function status(ProgramMilestone $milestone, ?array $counts = null): string
    {
        if ($milestone->not_chosen_at) {
            return 'not_chosen';
        }
        if (! $this->planActive($milestone)) {
            return 'planned';
        }
        if ($milestone->status === 'completion_approved') {
            return 'completed';
        }
        if ($milestone->status === 'completed') {
            return $this->openCompletionApproval($milestone) ? 'pending_approval' : 'submitted';
        }
        if ($milestone->waitingFor() !== null) {
            return 'waiting';
        }
        if ($milestone->status === 'completion_rejected') {
            return 'sent_back';
        }
        $counts ??= $this->counts($milestone);

        return $counts['attended'] >= (int) $milestone->sessions_required ? 'ready_to_submit' : 'in_progress';
    }

    /**
     * Everything a page shows about a mentorship milestone. $viewer decides what is shown: the completion answers go
     * to the applicant and to staff only, never to the coach.
     */
    public function progress(ProgramMilestone $milestone, bool $withAnswers = false): array
    {
        $rows = $this->applicantSessions($milestone);
        $counts = $this->counts($milestone, $rows);
        $status = $this->status($milestone, $counts);
        $required = (int) $milestone->sessions_required;
        $current = $this->isCurrent($milestone);
        $organizationId = MentorshipModule::organizationOf($milestone);
        $bookingOn = MentorshipModule::bookingOn($organizationId);
        $left = max(0, $required - $counts['attended'] - $counts['open']);
        $submission = MilestoneCompletionSubmission::where('milestone_id', $milestone->id)->orderByDesc('attempt_number')->orderByDesc('id')->first();
        $order = $milestone->coach_order_id ? ReviewerOrder::find($milestone->coach_order_id) : null;
        $approval = $submission && $submission->decision === 'pending' ? $this->openApprovalFor($submission) : null;

        return [
            'status' => ApiContract::statusMeta('mentorship_progress', $status),
            'sessions_required' => $required,
            'sessions_attended' => $counts['attended'],
            'sessions_booked' => $counts['open'],
            'sessions_upcoming' => $counts['upcoming'],
            'sessions_missed' => $counts['missed'],
            'sessions_left_to_book' => $left,
            'is_current' => $current,
            'is_late' => $this->isLate($milestone),
            'booking_available' => $bookingOn,
            'can_book' => $current && $bookingOn && in_array($status, ['in_progress', 'sent_back'], true) && $left > 0,
            'can_submit' => $current && in_array($status, ['ready_to_submit', 'sent_back'], true) && $counts['attended'] >= $required,
            'coach' => ProgramCoaches::summary($milestone->coach_user_id ? User::find($milestone->coach_user_id) : null),
            'coach_has_office_hours' => $current ? $this->coachHasOfficeHours($milestone->coach_user_id ? (int) $milestone->coach_user_id : null) : null,
            'completion' => $submission ? $this->submissionSummary($submission, $withAnswers) : null,
            'approval' => $approval ? ['id' => (int) $approval->id, 'status' => $approval->status] : null,
            'coach_payment' => $order ? [
                'order_id' => (int) $order->id,
                'fee_amount' => (float) $order->fee_amount,
                'currency' => $order->currency,
                'payment_status' => ApiContract::statusMeta('reviewer_payment', $order->payment_status),
            ] : null,
        ];
    }

    public function submissionSummary(MilestoneCompletionSubmission $submission, bool $withAnswers): array
    {
        return [
            'id' => (int) $submission->id,
            'attempt' => (int) $submission->attempt_number,
            'decision' => ApiContract::statusMeta('milestone_completion', $submission->decision),
            'submitted_at' => $submission->created_at,
            'decided_at' => $submission->decided_at,
            'decision_notes' => $submission->decision_notes,
            'answers' => $withAnswers ? array_values((array) ($submission->answers ?? [])) : null,
        ];
    }

    /** The sessions, as the pages list them */
    public function sessionList(ProgramMilestone $milestone, ?Collection $rows = null): array
    {
        $rows ??= $this->applicantSessions($milestone);

        return $rows->map(fn ($row) => [
            'id' => (int) $row->id,
            'date' => $row->date ? substr((string) $row->date, 0, 10) : null,
            'time' => $row->time ? substr((string) $row->time, 0, 5) : null,
            'timezone' => $row->timezone,
            'starts_at' => self::startsAt($row)?->toIso8601String(),
            'duration_minutes' => (int) ($row->duration_minutes ?? $milestone->session_minutes ?? 30),
            'place_type' => $row->place_type ?? 'online',
            'link' => ($row->place_type ?? 'online') === 'online' ? ($row->link ?: null) : null,
            'location_address' => $row->location_address ?? null,
            'status' => $row->status,
            'attendance' => $row->attendance ?? null,
            'attendance_note' => $row->attendance_note ?? null,
            'host_id' => (int) $row->host_id,
            'with_current_coach' => (int) $row->host_id === (int) $milestone->coach_user_id,
            'is_past' => (bool) self::startsAt($row)?->isPast(),
        ])->values()->all();
    }

    // ── Booking (through the shared Meetings, Phase 10B) ─────────────────────────────────────────────────

    /**
     * The coach's free times for this milestone's session length, in the applicant's time zone. A coach without Office
     * Hours has no times: the page says "Your coach has no free times yet" and the coach is reminded (once a day).
     */
    public function slots(User $applicant, ProgramMilestone $milestone, array $query): array
    {
        $this->assertBookingOn($milestone);
        $validated = validator($query, [
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'timezone' => 'nullable|timezone',
        ])->validate();
        $zone = $this->zoneFor($applicant, $validated['timezone'] ?? null);
        $from = $validated['from'] ?? now($zone)->toDateString();
        $to = $validated['to'] ?? \Carbon\Carbon::parse($from, $zone)->addDays(13)->toDateString();
        if ($to < $from) {
            throw ValidationException::withMessages(['to' => ['The end date cannot be before the start date.']]);
        }
        if (\Carbon\Carbon::parse($from)->diffInDays(\Carbon\Carbon::parse($to)) > 61) {
            throw ValidationException::withMessages(['to' => ['Look at up to 62 days at a time.']]);
        }

        $coach = $milestone->coach_user_id ? User::find((int) $milestone->coach_user_id) : null;
        $meetings = $this->meetings();
        $hasHours = $coach ? $meetings->hasOfficeHours($coach) : false;
        if ($coach && ! $hasHours && $this->isCurrent($milestone)) {
            $this->notices->remindCoachWithoutHours($milestone);
        }
        $minutes = (int) ($milestone->session_minutes ?: 30);

        return [
            'coach' => ProgramCoaches::summary($coach),
            'has_office_hours' => $hasHours,
            'timezone' => $zone,
            'range_from' => $from,
            'range_to' => $to,
            'minutes' => $minutes,
            'slots' => $coach && $hasHours ? array_values($meetings->freeSlots($coach, $from, $to, $minutes, $zone)) : [],
        ];
    }

    /**
     * The applicant books one session: only for the current milestone of an active plan, while booked + attended is
     * below the number of sessions, inside the coach's Office Hours, of the milestone's length. It is accepted at once,
     * hosted by the coach, at the coach's Office Hours link (online) or the milestone's address (in person).
     */
    public function book(User $applicant, ProgramMilestone $milestone, array $data): Collection
    {
        $this->assertBookingOn($milestone);
        $validated = validator($data, [
            'starts_at' => 'required_without:date|nullable|date',
            'date' => 'required_without:starts_at|nullable|date_format:Y-m-d',
            'time' => 'required_with:date|nullable|date_format:H:i',
            'timezone' => 'nullable|timezone',
            'note' => 'nullable|string|max:1000',
        ])->validate();
        $zone = $this->zoneFor($applicant, $validated['timezone'] ?? null);
        if (! empty($validated['starts_at'])) {
            $start = \Carbon\Carbon::parse($validated['starts_at'])->setTimezone($zone);
            $date = $start->format('Y-m-d');
            $time = $start->format('H:i');
        } else {
            $date = $validated['date'];
            $time = $validated['time'];
        }

        $this->bookingRefusal($milestone);
        $coach = $milestone->coach_user_id ? User::find((int) $milestone->coach_user_id) : null;
        if (! $coach) {
            throw new AccessRefused('This milestone has no coach. Ask the program team.', 'no_coach', 422);
        }
        $meetings = $this->meetings();
        if (! $meetings->hasOfficeHours($coach)) {
            $this->notices->remindCoachWithoutHours($milestone);
            throw new AccessRefused('Your coach has no free times yet. We reminded them to add their Office Hours.', 'no_office_hours', 422);
        }

        return DB::transaction(function () use ($applicant, $milestone, $coach, $meetings, $date, $time, $zone, $validated) {
            // One booking at a time per milestone, so two quick clicks never book more sessions than needed
            $locked = ProgramMilestone::with('application.program')->whereKey($milestone->id)->lockForUpdate()->first();
            $this->bookingRefusal($locked);
            $online = ($locked->session_place ?: 'online') !== 'in_person';

            return $meetings->book([
                'host' => $coach,
                'invitees' => [$applicant],
                'booked_by' => $applicant,
                'date' => $date,
                'time' => $time,
                'timezone' => $zone,
                'duration_minutes' => (int) ($locked->session_minutes ?: 30),
                'title' => 'Mentorship session: '.($locked->title ?: 'milestone '.$locked->sequence_order),
                'description' => $validated['note'] ?? null,
                'place_type' => $online ? 'online' : 'in_person',
                'link' => $online ? (string) ($meetings->defaultLink($coach) ?? '') : '',
                'location_address' => $online ? null : $locked->session_address,
                'linkable_type' => MentorshipModule::LINKABLE,
                'linkable_id' => (int) $locked->id,
                'status' => 'accepted',
                'within_office_hours' => true,
            ]);
        });
    }

    /** Refuses a booking the milestone cannot take now (not its turn, answers sent, every session booked) */
    private function bookingRefusal(?ProgramMilestone $milestone): void
    {
        if (! $milestone) {
            throw new AccessRefused('Mentorship milestone not found.', 'not_found', 404);
        }
        if ($milestone->status === 'completion_approved') {
            throw new AccessRefused('This milestone is already complete.', 'already_complete', 409);
        }
        if ($milestone->status === 'completed') {
            throw new AccessRefused('Your answers were already sent. Wait for the decision.', 'already_submitted', 409);
        }
        if (! $this->isCurrent($milestone)) {
            throw new AccessRefused('You can book once the plan is active and the milestones before this one are complete.', 'not_current', 422);
        }
        $counts = $this->counts($milestone);
        $required = (int) $milestone->sessions_required;
        if ($counts['attended'] + $counts['open'] >= $required) {
            throw new AccessRefused("All {$required} sessions are booked or done. A missed session can be booked again.", 'all_booked', 422);
        }
    }

    /** The coach marks one session Attended or Missed (after it started). Attendance cannot change once answers are sent. */
    public function markAttendance(User $coach, ProgramMilestone $milestone, $meetingId, array $data): Meeting
    {
        $validated = validator($data, [
            'attendance' => 'required|in:attended,missed',
            'note' => 'nullable|string|max:1000',
        ])->validate();
        $applicantId = (int) ($milestone->application?->user_id ?? 0);
        $row = is_numeric($meetingId) ? Meeting::find((int) $meetingId) : null;
        if (! $row || $row->linkable_type !== MentorshipModule::LINKABLE || (int) $row->linkable_id !== (int) $milestone->id
            || (int) $row->client_id !== $applicantId) {
            throw new AccessRefused('Session not found.', 'not_found', 404);
        }
        if ((int) $row->host_id !== (int) $coach->id) {
            throw new AccessRefused('Only the coach who led this session can mark it.', 'not_host', 403);
        }
        if (in_array($milestone->status, ['completed', 'completion_approved'], true)) {
            throw new AccessRefused('The answers for this milestone are already sent, so attendance cannot change now.', 'attendance_locked', 422);
        }

        $before = $this->counts($milestone)['attended'];
        $saved = $this->meetings()->markAttendance($row, $coach, $validated['attendance'], $validated['note'] ?? null);
        $after = $this->counts($milestone)['attended'];
        $required = (int) $milestone->sessions_required;
        if ($before < $required && $after >= $required && $this->isCurrent($milestone)) {
            $this->notices->sessionsDone($milestone);
        }

        return $saved;
    }

    private function assertBookingOn(ProgramMilestone $milestone): void
    {
        if (! MentorshipModule::bookingOn(MentorshipModule::organizationOf($milestone))) {
            throw new AccessRefused('Booking sessions is not open for this program yet. Ask the program team.', 'booking_off', 422);
        }
    }

    private function zoneFor(User $user, ?string $zone): string
    {
        return \App\Support\UserDateFormatter::zone($zone ?: \App\Modules\Meetings\Support\MeetingsModule::zoneOf($user));
    }

    private function meetings(): \App\Modules\Meetings\Services\MeetingService
    {
        return app(\App\Modules\Meetings\Services\MeetingService::class);
    }

    // ── Completion ───────────────────────────────────────────────────────────────────────────────────────

    /** The applicant answers the completion questions once enough sessions are attended */
    public function submitCompletion(User $applicant, ProgramMilestone $milestone, array $answers): MilestoneCompletionSubmission
    {
        if ($milestone->status === 'completed') {
            throw new AccessRefused('Your answers were already sent. Wait for the decision.', 'already_submitted', 409);
        }
        if ($milestone->status === 'completion_approved') {
            throw new AccessRefused('This milestone is already complete.', 'already_complete', 409);
        }
        if (! $this->isCurrent($milestone)) {
            throw new AccessRefused('This milestone opens once the milestones before it are complete.', 'not_current', 422);
        }
        $counts = $this->counts($milestone);
        $required = (int) $milestone->sessions_required;
        if ($counts['attended'] < $required) {
            throw new AccessRefused("Attend all sessions first: {$counts['attended']} of {$required} done.", 'sessions_not_done', 422);
        }
        if ($this->openChangeApproval($milestone, true)) {
            throw new AccessRefused('A change to this milestone is waiting for approval. Send your answers once it is decided.', 'change_pending', 409);
        }
        $stored = $this->checkAnswers($milestone, $answers);

        $submission = DB::transaction(function () use ($applicant, $milestone, $stored, $counts, $required) {
            $locked = ProgramMilestone::whereKey($milestone->id)->lockForUpdate()->first();
            if (! $locked || $locked->status === 'completed' || $locked->status === 'completion_approved') {
                throw new AccessRefused('Your answers were already sent. Wait for the decision.', 'already_submitted', 409);
            }
            $attempt = (int) MilestoneCompletionSubmission::where('milestone_id', $milestone->id)->max('attempt_number') + 1;
            $submission = MilestoneCompletionSubmission::create([
                'milestone_id' => $milestone->id,
                'submitted_by' => $applicant->id,
                'attempt_number' => $attempt,
                'completion_report' => "Mentorship: {$counts['attended']} of {$required} sessions attended.",
                'answers' => $stored,
                'decision' => 'pending',
            ]);
            $locked->update(['status' => 'completed', 'completed_at' => now()]);

            return $submission;
        });

        $organizationId = (int) MentorshipModule::organizationOf($milestone);
        AccessAudit::log($organizationId, $applicant, 'mentorship_completion_submitted', 'program_milestone', (int) $milestone->id, $this->label($milestone), [
            'status' => ['old' => $milestone->status, 'new' => 'completed'],
            'attempt' => ['old' => null, 'new' => (int) $submission->attempt_number],
            'sessions_attended' => ['old' => null, 'new' => $counts['attended']],
        ]);
        $this->notices->completionSubmitted($milestone->fresh());

        return $submission;
    }

    /** @return list<array{id:string, question:string, answer:string}> */
    private function checkAnswers(ProgramMilestone $milestone, array $answers): array
    {
        $stored = [];
        $errors = [];
        // Answers come as [{id, answer}] (the API) or as {id: answer}
        if (array_is_list($answers)) {
            $answers = collect($answers)->filter(fn ($a) => is_array($a) && isset($a['id']))
                ->mapWithKeys(fn ($a) => [(string) $a['id'] => $a['answer'] ?? null])->all();
        }
        foreach ((array) ($milestone->completion_questions ?? []) as $question) {
            $id = (string) ($question['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $raw = $answers[$id] ?? null;
            $answer = is_scalar($raw) ? trim((string) $raw) : '';
            $max = ($question['type'] ?? '') === 'short_answer' ? 500 : 5000;
            if ($answer === '' && ! empty($question['required'])) {
                $errors["answers.{$id}"] = ['Answer this question.'];
                continue;
            }
            if (strlen($answer) > $max) {
                $errors["answers.{$id}"] = ["An answer has at most {$max} characters."];
                continue;
            }
            $stored[] = ['id' => $id, 'question' => (string) ($question['question'] ?? ''), 'answer' => $answer];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $stored;
    }

    /** The submission waiting for a decision, or a refusal */
    public function pendingSubmission(ProgramMilestone $milestone): MilestoneCompletionSubmission
    {
        $submission = $milestone->status === 'completed'
            ? MilestoneCompletionSubmission::where('milestone_id', $milestone->id)->where('decision', 'pending')->orderByDesc('id')->first()
            : null;
        if (! $submission) {
            throw new AccessRefused('There is nothing waiting for a decision on this milestone.', 'nothing_to_decide', 422);
        }

        return $submission;
    }

    private function assertNotSubmitter(User $user, ProgramMilestone $milestone, MilestoneCompletionSubmission $submission): void
    {
        if ((int) $submission->submitted_by === (int) $user->id || (int) $milestone->application?->user_id === (int) $user->id) {
            throw new AccessRefused('You cannot decide on your own submission.', 'self_approval', 403);
        }
    }

    /**
     * Approve. With an approval template for mentorship.approve it is sent for approval (status pending_approval);
     * otherwise it is approved now. Returns ['status' => 'approved'|'pending_approval', 'approval_request_id' => ?int].
     */
    public function approve(User $user, ProgramMilestone $milestone, ?string $note): array
    {
        $submission = $this->pendingSubmission($milestone);
        $this->assertNotSubmitter($user, $milestone, $submission);
        $organizationId = (int) MentorshipModule::organizationOf($milestone);
        $context = $this->completionContext($milestone);

        if (class_exists(ApprovalGate::class) && ApprovalGate::requires($organizationId, CompletionApproval::PERMISSION, (int) $milestone->application->program_id, $context)) {
            $payload = ['note' => $note !== null ? substr($note, 0, 2000) : null];
            $open = ApprovalGate::openFor($submission);
            if ($open && $open->status === ApprovalRequest::PENDING) {
                return ['status' => 'pending_approval', 'approval_request_id' => (int) $open->id];
            }
            if ($open) {
                if ((int) $open->submitted_by !== (int) $user->id) {
                    throw new AccessRefused('This approval was returned to the person who sent it.', 'approval_returned', 409, ['approval_request_id' => (int) $open->id]);
                }
                $request = app(Engine::class)->resubmit($user, $open, $payload);
            } else {
                $request = ApprovalGate::submit($user, CompletionApproval::PERMISSION, $submission, $context, $payload);
            }
            if ($request->status === ApprovalRequest::APPROVED && $milestone->fresh()->status === 'completion_approved') {
                return ['status' => 'approved', 'approval_request_id' => (int) $request->id];
            }

            return ['status' => 'pending_approval', 'approval_request_id' => (int) $request->id];
        }

        $this->finishApproval($milestone, $submission, $user, $note);

        return ['status' => 'approved', 'approval_request_id' => null];
    }

    /** The approval itself (now, or after the last approver of the template) */
    public function finishApproval(ProgramMilestone $milestone, MilestoneCompletionSubmission $submission, User $by, ?string $note): void
    {
        $counts = $this->counts($milestone);
        $done = DB::transaction(function () use ($milestone, $submission, $by, $note) {
            $locked = ProgramMilestone::whereKey($milestone->id)->lockForUpdate()->first();
            $fresh = MilestoneCompletionSubmission::whereKey($submission->id)->lockForUpdate()->first();
            if (! $locked || ! $fresh || $fresh->decision !== 'pending' || $locked->status !== 'completed') {
                return false;
            }
            $fresh->update(['decision' => 'approved', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_notes' => $note]);
            $locked->update(['status' => 'completion_approved', 'completion_approved_by' => $by->id, 'completion_approved_at' => now()]);

            return true;
        });
        if (! $done) {
            throw new AccessRefused('This was already decided.', 'already_decided', 409);
        }

        $milestone = $milestone->fresh();
        $orders = $this->createCoachOrders($milestone, $by);
        $next = $milestone->openNext((int) $by->id);
        ApplicationCompletion::refresh($milestone->application);

        $organizationId = (int) MentorshipModule::organizationOf($milestone);
        AccessAudit::log($organizationId, $by, 'mentorship_completion_approved', 'program_milestone', (int) $milestone->id, $this->label($milestone), [
            'status' => ['old' => 'completed', 'new' => 'completion_approved'],
            'sessions_attended' => ['old' => null, 'new' => $counts['attended']],
            'coach_orders' => ['old' => null, 'new' => array_map(fn ($o) => (int) $o->id, $orders) ?: null],
        ]);
        $this->notices->completionApproved($milestone, $next);
        foreach ($orders as $order) {
            $this->payOrder($order);
        }
    }

    /** Send the answers back to the applicant, with what to change */
    public function sendBack(User $user, ProgramMilestone $milestone, string $reason): void
    {
        $submission = $this->pendingSubmission($milestone);
        $this->assertNotSubmitter($user, $milestone, $submission);
        $open = $this->openApprovalFor($submission);
        if ($open && $open->status === ApprovalRequest::PENDING) {
            throw new AccessRefused('This is waiting for approval: the approvers can return or reject it there.', 'approval_pending', 409, ['approval_request_id' => (int) $open->id]);
        }
        $this->finishSendBack($milestone, $submission, $user, $reason);
    }

    public function finishSendBack(ProgramMilestone $milestone, MilestoneCompletionSubmission $submission, ?User $by, string $reason): void
    {
        $done = DB::transaction(function () use ($milestone, $submission, $by, $reason) {
            $locked = ProgramMilestone::whereKey($milestone->id)->lockForUpdate()->first();
            $fresh = MilestoneCompletionSubmission::whereKey($submission->id)->lockForUpdate()->first();
            if (! $locked || ! $fresh || $fresh->decision !== 'pending') {
                return false;
            }
            $fresh->update(['decision' => 'rejected', 'decided_by' => $by?->id, 'decided_at' => now(), 'decision_notes' => $reason]);
            $locked->update(['status' => 'completion_rejected']);

            return true;
        });
        if (! $done) {
            throw new AccessRefused('This was already decided.', 'already_decided', 409);
        }
        $organizationId = (int) MentorshipModule::organizationOf($milestone);
        AccessAudit::log($organizationId, $by, 'mentorship_completion_sent_back', 'program_milestone', (int) $milestone->id, $this->label($milestone), [
            'status' => ['old' => 'completed', 'new' => 'completion_rejected'],
        ]);
        $this->notices->completionSentBack($milestone->fresh(), $reason);
    }

    public function completionContext(ProgramMilestone $milestone): array
    {
        $attended = $this->counts($milestone)['attended'];

        return [
            'program_id' => (int) $milestone->application->program_id,
            'amount' => (int) round(((float) $milestone->coach_fee_per_session) * $attended),
            'currency' => 'KES',
            'sessions' => (int) $milestone->sessions_required,
        ];
    }

    public function openApprovalFor(MilestoneCompletionSubmission $submission): ?ApprovalRequest
    {
        return class_exists(ApprovalGate::class) && Schema::hasTable('approval_requests') ? ApprovalGate::openFor($submission) : null;
    }

    private function openCompletionApproval(ProgramMilestone $milestone): ?ApprovalRequest
    {
        $submission = MilestoneCompletionSubmission::where('milestone_id', $milestone->id)->where('decision', 'pending')->orderByDesc('id')->first();
        $open = $submission ? $this->openApprovalFor($submission) : null;

        return $open && $open->status === ApprovalRequest::PENDING ? $open : null;
    }

    private function openChangeApproval(ProgramMilestone $milestone, bool $pendingOnly = false): ?ApprovalRequest
    {
        if (! class_exists(ApprovalGate::class) || ! Schema::hasTable('approval_requests')) {
            return null;
        }
        $open = ApprovalRequest::where('subject_type', $milestone->getMorphClass())->where('subject_id', $milestone->id)
            ->where('permission', ChangeApproval::PERMISSION)
            ->whereIn('status', $pendingOnly ? [ApprovalRequest::PENDING] : ApprovalRequest::OPEN)->orderByDesc('id')->first();

        return $open;
    }

    // ── The coach's pay ──────────────────────────────────────────────────────────────────────────────────

    /**
     * One Business Coach payment order per coach who held attended sessions (fee × their attended sessions), made when
     * the milestone is approved. No fee, or no attended sessions: no order.
     *
     * @return list<ReviewerOrder>
     */
    public function createCoachOrders(ProgramMilestone $milestone, ?User $by = null): array
    {
        $fee = round((float) $milestone->coach_fee_per_session, 2);
        $program = $milestone->application?->program;
        $organizationId = MentorshipModule::organizationOf($milestone);
        if ($fee <= 0 || ! $program || ! $organizationId || $milestone->coach_order_id) {
            return [];
        }
        $byCoach = $this->applicantSessions($milestone)->filter(fn ($row) => $row->attendance === 'attended')
            ->groupBy(fn ($row) => (int) $row->host_id);
        $currency = in_array(strtoupper((string) ($program->currency ?? 'KES')), ['KES', 'USD'], true) ? strtoupper((string) ($program->currency ?? 'KES')) : 'KES';
        $orders = [];
        foreach ($byCoach as $coachId => $rows) {
            if (! $coachId || ! User::whereKey($coachId)->exists()) {
                continue;
            }
            $orders[] = ReviewerOrder::create([
                'organization_id' => $organizationId,
                'reviewer_id' => $coachId,
                'program_id' => $program->id,
                'order_type' => 'mentorship',
                'fee_amount' => round($fee * $rows->count(), 2),
                'fee_type' => 'flat',
                'currency' => $currency,
                'work_status' => 'approved',
                'acceptance_status' => 'accepted',
                'accepted_at' => now(),
                'delivered_at' => now(),
                'approved_at' => now(),
                'delivery_note' => $rows->count().' mentorship session(s) attended: milestone '.$milestone->sequence_order.' ('.substr((string) $milestone->title, 0, 120).') '.self::orderMarker($milestone),
                'payment_status' => 'unpaid',
            ]);
        }
        if (! $orders) {
            return [];
        }
        $own = collect($orders)->first(fn ($o) => (int) $o->reviewer_id === (int) $milestone->coach_user_id) ?? $orders[0];
        $milestone->forceFill(['coach_order_id' => $own->id])->save();
        foreach ($orders as $order) {
            AccessAudit::log((int) $organizationId, $by, 'mentorship_coach_order_created', 'reviewer_order', (int) $order->id, $this->label($milestone), [
                'coach_id' => ['old' => null, 'new' => (int) $order->reviewer_id],
                'fee_amount' => ['old' => null, 'new' => (float) $order->fee_amount],
                'currency' => ['old' => null, 'new' => $order->currency],
            ]);
        }

        return $orders;
    }

    /** Starts (or retries) a coach payment, the way approved site visit fees are paid */
    public function payOrder(ReviewerOrder $order): array
    {
        try {
            $result = app(ReviewerPaymentService::class)->pay($order->fresh());
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['mentorship_order' => $order->id]);
            $result = ['ok' => false, 'message' => 'The payment could not be started. Please try again.'];
        }
        if ($result['ok'] ?? false) {
            $this->notices->coachPaymentStarted($order->fresh());
        }

        return $result;
    }

    /** The mentorship payment orders of a milestone (the current coach's and any earlier coach's) */
    public function ordersOf(ProgramMilestone $milestone): Collection
    {
        return ReviewerOrder::where('order_type', 'mentorship')->where('program_id', (int) $milestone->application?->program_id)
            ->where('delivery_note', 'like', '%'.self::orderMarker($milestone))->orderBy('id')->get();
    }

    /** Ends each mentorship order's note, so a milestone finds its orders without a new column on reviewer_orders */
    public static function orderMarker(ProgramMilestone $milestone): string
    {
        return '[mentorship milestone #'.$milestone->id.']';
    }

    // ── Changes after activation ─────────────────────────────────────────────────────────────────────────

    /**
     * Change the coach or the number of sessions of an active mentorship milestone. Through an approval template for
     * mentorship.edit when one applies; otherwise only the program's owner changes it directly.
     * Returns ['status' => 'changed'|'pending_approval', 'approval_request_id' => ?int].
     */
    public function change(User $user, ProgramMilestone $milestone, array $data): array
    {
        $changes = $this->validateChange($milestone, $data);
        $organizationId = (int) MentorshipModule::organizationOf($milestone);
        $programId = (int) $milestone->application->program_id;
        $context = ['program_id' => $programId, 'sessions' => (int) ($changes['sessions_required'] ?? $milestone->sessions_required)];

        if (class_exists(ApprovalGate::class) && ApprovalGate::requires($organizationId, ChangeApproval::PERMISSION, $programId, $context)) {
            $open = $this->openChangeApproval($milestone);
            if ($open && $open->status === ApprovalRequest::PENDING) {
                throw new AccessRefused('A change to this milestone is already waiting for approval.', 'already_open', 409, ['approval_request_id' => (int) $open->id]);
            }
            $payload = $changes + ['reason' => isset($data['reason']) ? substr((string) $data['reason'], 0, 1000) : null];
            $request = $open
                ? ((int) $open->submitted_by === (int) $user->id
                    ? app(Engine::class)->resubmit($user, $open, $payload)
                    : throw new AccessRefused('This change was returned to the person who asked for it.', 'approval_returned', 409, ['approval_request_id' => (int) $open->id]))
                : ApprovalGate::submit($user, ChangeApproval::PERMISSION, $milestone, $context, $payload);

            return [
                'status' => $request->status === ApprovalRequest::APPROVED ? 'changed' : 'pending_approval',
                'approval_request_id' => (int) $request->id,
            ];
        }

        if (! MentorshipModule::isProgramOwner($user, $milestone->application->program)) {
            throw new AccessRefused('Only the program owner can change the coach or the sessions of an active milestone.', 'owner_approval_required', 403);
        }
        $this->applyChange($milestone, $user, $changes, $data['reason'] ?? null);

        return ['status' => 'changed', 'approval_request_id' => null];
    }

    /** @return array{coach_user_id?:int, sessions_required?:int} only what really changes */
    public function validateChange(ProgramMilestone $milestone, array $data): array
    {
        if (! $this->planActive($milestone)) {
            throw new AccessRefused('The plan is not active yet: edit the milestone in Milestone Setup.', 'use_edit', 422);
        }
        if (in_array($milestone->status, ['completed', 'completion_approved'], true)) {
            throw new AccessRefused('This milestone is complete or its answers are being reviewed, so it cannot change.', 'not_changeable', 422);
        }
        $validated = validator($data, [
            'coach_user_id' => 'sometimes|integer',
            'sessions_required' => 'sometimes|integer|min:1|max:'.MentorshipModule::MAX_SESSIONS,
            'reason' => 'nullable|string|max:1000',
        ])->validate();

        $changes = [];
        if (isset($validated['coach_user_id']) && (int) $validated['coach_user_id'] !== (int) $milestone->coach_user_id) {
            if (! ProgramCoaches::isCoachOf((int) $milestone->application->program_id, (int) $validated['coach_user_id'])) {
                throw ValidationException::withMessages(['coach_user_id' => ['Choose a Business Coach of this program (one who accepted a round).']]);
            }
            $changes['coach_user_id'] = (int) $validated['coach_user_id'];
        }
        if (isset($validated['sessions_required']) && (int) $validated['sessions_required'] !== (int) $milestone->sessions_required) {
            $attended = $this->counts($milestone)['attended'];
            if ((int) $validated['sessions_required'] < max(1, $attended)) {
                throw ValidationException::withMessages(['sessions_required' => ["{$attended} sessions are already attended: the number cannot go below that."]]);
            }
            $changes['sessions_required'] = (int) $validated['sessions_required'];
        }
        if (! $changes) {
            throw new AccessRefused('Change the coach or the number of sessions.', 'no_change', 422);
        }

        return $changes;
    }

    /** The change itself (now, or after the last approver): the new coach takes over */
    public function applyChange(ProgramMilestone $milestone, ?User $by, array $changes, ?string $reason = null): void
    {
        $milestone = $milestone->fresh();
        $old = ['coach_user_id' => $milestone->coach_user_id ? (int) $milestone->coach_user_id : null, 'sessions_required' => (int) $milestone->sessions_required];
        $milestone->update($changes);

        $cancelled = 0;
        $rows = $this->applicantSessions($milestone);
        $future = $rows->filter(fn ($row) => ! in_array((string) $row->status, ['cancelled', 'declined'], true) && $row->attendance === null && self::startsAt($row)?->isFuture());
        if (isset($changes['coach_user_id']) && $old['coach_user_id']) {
            foreach ($future->filter(fn ($row) => (int) $row->host_id === $old['coach_user_id']) as $row) {
                $cancelled += $this->cancelHostSide($row, 'The coach of this mentorship milestone changed. Book again with the new coach.');
            }
        }
        if (isset($changes['sessions_required'])) {
            $rows = $this->applicantSessions($milestone);
            $counts = $this->counts($milestone, $rows);
            $excess = $counts['attended'] + $counts['open'] - (int) $changes['sessions_required'];
            if ($excess > 0) {
                $latest = $rows->filter(fn ($row) => ! in_array((string) $row->status, ['cancelled', 'declined'], true) && $row->attendance === null && self::startsAt($row)?->isFuture())
                    ->sortByDesc(fn ($row) => self::startsAt($row)?->timestamp ?? 0)->take($excess);
                foreach ($latest as $row) {
                    $cancelled += $this->cancelHostSide($row, 'The number of sessions of this mentorship milestone changed.');
                }
            }
        }

        $organizationId = (int) MentorshipModule::organizationOf($milestone);
        $audit = [];
        foreach ($changes as $field => $value) {
            $audit[$field] = ['old' => $old[$field] ?? null, 'new' => $value];
        }
        $audit['sessions_cancelled'] = ['old' => null, 'new' => $cancelled];
        if ($reason) {
            $audit['reason'] = ['old' => null, 'new' => substr($reason, 0, 250)];
        }
        AccessAudit::log($organizationId, $by, 'mentorship_changed', 'program_milestone', (int) $milestone->id, $this->label($milestone), $audit);
        $this->notices->changed($milestone->fresh(), $old, $changes, $cancelled);
    }

    /** Cancels one session as its host (the coach), so it never counts against the applicant */
    private function cancelHostSide($row, string $reason): int
    {
        try {
            $host = User::find((int) $row->host_id);
            if ($host && class_exists(\App\Modules\Meetings\Services\MeetingService::class)) {
                app(\App\Modules\Meetings\Services\MeetingService::class)->cancel($row instanceof Meeting ? $row : Meeting::find($row->id), $host, $reason);

                return 1;
            }
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['mentorship_cancel_session' => $row->id ?? null]);
        }

        return 0;
    }

    // ── Award option and the awardee's choice ────────────────────────────────────────────────────────────

    public function setAwardOption(User $user, ProgramApplication $application, string $option): ProgramApplication
    {
        if ($application->funding_setup_status === 'completed') {
            throw new AccessRefused('The plan is already active.', 'plan_active', 409);
        }
        $old = $application->award_option ?: 'all';
        if ($old === $option) {
            return $application;
        }
        DB::transaction(function () use ($application, $option) {
            $application->forceFill(['award_option' => $option])->save();
            if ($option === 'all') {
                $this->resetChoice($application, 'the award option changed');
            }
        });
        AccessAudit::log((int) MentorshipModule::organizationOf($application), $user, 'mentorship_award_option_changed', 'program_application', (int) $application->id,
            $application->startup_name ?: 'Application #'.$application->id, ['award_option' => ['old' => $old, 'new' => $option]]);
        if ($option === 'choice' && $application->funding_setup_status === 'awaiting_applicant_revision') {
            $this->notices->choiceOffered($application);
        }

        return $application->fresh();
    }

    /** The awardee picks funding or mentorship when agreeing to the plan; the other kind is set aside */
    public function choose(User $applicant, ProgramApplication $application, string $choice): ProgramApplication
    {
        if (($application->award_option ?: 'all') !== 'choice') {
            throw new AccessRefused('This plan runs every milestone in order: there is nothing to choose.', 'no_choice', 422);
        }
        if ($application->funding_setup_status !== 'awaiting_applicant_revision') {
            throw new AccessRefused('You can choose while the plan is with you.', 'plan_not_with_you', 422);
        }
        $kinds = ProgramMilestone::withoutGlobalScope('chosen')->where('app_id', $application->id)->pluck('milestone_type')
            ->map(fn ($t) => $t ?: 'funding')->unique()->values()->all();
        if (! in_array($choice, $kinds, true)) {
            throw ValidationException::withMessages(['choice' => ['This plan has no '.$choice.' milestones.']]);
        }
        $old = $application->award_choice;
        DB::transaction(function () use ($application, $choice) {
            ProgramMilestone::withoutGlobalScope('chosen')->where('app_id', $application->id)->where('milestone_type', $choice)
                ->whereNotNull('not_chosen_at')->get()->each(fn ($m) => $m->forceFill(['not_chosen_at' => null])->save());
            ProgramMilestone::withoutGlobalScope('chosen')->where('app_id', $application->id)->where('milestone_type', '!=', $choice)
                ->whereNull('not_chosen_at')->get()->each(fn ($m) => $m->forceFill(['not_chosen_at' => now()])->save());
            $fill = ['award_choice' => $choice];
            // A locked plan has no "send back" step for the applicant: choosing returns it to the owner to activate
            if ($application->planning_mode !== 'hybrid') {
                $fill['funding_setup_status'] = 'awaiting_owner_review';
            }
            $application->forceFill($fill)->save();
        });
        AccessAudit::log((int) MentorshipModule::organizationOf($application), $applicant, 'mentorship_award_chosen', 'program_application', (int) $application->id,
            $application->startup_name ?: 'Application #'.$application->id, ['award_choice' => ['old' => $old, 'new' => $choice]]);
        $this->notices->choiceMade($application->fresh(), $choice);

        return $application->fresh();
    }

    /** The plan changed after the awardee chose: every milestone is back and they choose again */
    public function resetChoice(ProgramApplication $application, string $why = ''): void
    {
        if (! $application->award_choice) {
            return;
        }
        ProgramMilestone::withoutGlobalScope('chosen')->where('app_id', $application->id)->whereNotNull('not_chosen_at')->get()
            ->each(fn ($m) => $m->forceFill(['not_chosen_at' => null])->save());
        $application->forceFill(['award_choice' => null])->save();
    }

    /** The milestones set aside by the awardee's choice (kept for the record) */
    public function notChosen(ProgramApplication $application): array
    {
        return ProgramMilestone::withoutGlobalScope('chosen')->where('app_id', $application->id)->whereNotNull('not_chosen_at')
            ->orderBy('sequence_order')->get(['id', 'title', 'milestone_type', 'sequence_order', 'amount', 'not_chosen_at'])
            ->map(fn ($m) => [
                'id' => (int) $m->id, 'title' => $m->title, 'milestone_type' => $m->getAttributes()['milestone_type'] ?? 'funding',
                'sequence_order' => (int) $m->sequence_order, 'amount' => (float) $m->amount, 'not_chosen_at' => $m->not_chosen_at,
            ])->all();
    }

    public function label(ProgramMilestone $milestone): string
    {
        $application = $milestone->application;
        $who = $application?->startup_name ?: ($application?->contact_person_name ?: 'application #'.$milestone->app_id);

        return 'Mentorship milestone '.($milestone->sequence_order ?: $milestone->id).' of '.$who;
    }
}
