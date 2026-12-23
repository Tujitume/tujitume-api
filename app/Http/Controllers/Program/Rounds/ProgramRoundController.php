<?php

namespace App\Http\Controllers\Program\Rounds;

use App\Support\Options;
use App\Http\Controllers\Controller;
use App\Models\ApplicationRoundHistory;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\Rounds\ApplicationRoundResponse;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundCustomQuestion;
use App\Models\Programs\Rounds\RoundRequiredDocument;
use App\Models\ProgramEmailTemplate;
use App\Models\ReviewerOrder;
use App\Service\Program\KnockoutEvaluator;
use App\Service\Program\RoundFinalizationService;
use App\Service\Program\ProgramAccess;
use App\Support\ApiContract;
use App\Support\ProgramSchedule;
use App\Service\Program\RoundHelperService;
use App\Service\Program\RoundParticipation;
use App\Service\Program\RoundApplicantList;
use App\Service\Program\RoundHistoryService;
use App\Service\Program\RoundMatchScore;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\ProgramNotificationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProgramRoundController extends Controller
{
    /**
     * Create a round
     * POST /api/v1/program/programs/{program}/rounds
     */

    protected $roundHistory;
    protected $programNotification;

    public function __construct()
    {
        $this->roundHistory = new RoundHistoryService();
        $this->programNotification = new ProgramNotificationService();
        parent::__construct();
    }
    public function index(Program $program){
        // Rounds carry their review set-up and every applicant in them: only the program's own team and the Business
        // Coaches of its rounds may list them (a draft program's rounds were open to any signed-in user)
        (new ProgramAccess())->authorizeProgramStaff(auth()->user(), $program);

        $rounds = ProgramRound::with('applications')
            ->withCount('applications')
            ->where('program_id', $program->id)
            ->get();

        // Everyone who took part in a round counts for it, not only those still in it: round 1 keeps its whole field
        // after people advance, and a later round counts the advanced applicants as soon as they are placed in it.
        $history = ApplicationRoundHistory::whereIn('round_id', $rounds->pluck('id'))->get(['round_id', 'application_id', 'submitted_at', 'outcome', 'round_number'])->groupBy('round_id');

        $rounds = $rounds->map(function($round) use ($program, $history){
                $rows = $history->get($round->id, collect());
                $participants = $rows->pluck('application_id')->merge($round->applications->pluck('id'))->unique();
                // From round 2 on, someone placed in the round who has not handed it in yet
                // An applicant who left this round is not undecided in it: a row still "in progress" for someone who has
                // moved on is an advance that was never closed in the history (older data), so it counts as advanced
                $currentIds = $round->applications->pluck('id');
                $outcomes = $rows->map(fn ($row) => $row->outcome === 'in_progress' && !$currentIds->contains($row->application_id) ? 'advanced' : $row->outcome);
                $awaiting = (int) $round->round_number > 1
                    ? $rows->filter(fn ($row) => $row->submitted_at === null && $row->outcome === 'in_progress')->count()
                    : 0;

                return[
                    ...$round->toArray(),
                    'applications_count' => $participants->count(),
                    'awaiting_submission_count' => $awaiting,
                    // Which of the setup steps are done, so the overview can show how ready each round is
                    'configuration_progress' => $this->configurationProgress($round),
                    'readiness' => $this->config()->readiness($round),
                    'advanced_count' => $outcomes->filter(fn ($outcome) => in_array($outcome, ['advanced', 'awarded'], true))->count(),
                    'not_selected_count' => $outcomes->filter(fn ($outcome) => $outcome === 'not_selected')->count(),
                    'status' => ApiContract::statusMeta('program_round', $round->status),
                    // A multi-round program is only finished at its last planned round, not at the last one created so far
                    'program_total_rounds' => (int) ($program->total_rounds ?? 1),
                ];
            });

        return ApiContract::listResponse('Rounds fetched successfully.', $rounds, null, ['rounds']);
    }

    //added by owen
    public function showRound(ProgramRound $round)
    {
        // The program's team only (the round set-up page). The old check compared organization ids, which let in anyone
        // linked to the organization and, when neither had an organization, anyone at all (null === null) (S-25).
        if (!\App\Service\Program\ProgramAccess::owns($round->program)
            && !(new \App\Service\Program\ProgramAccess())->ownsProgram(auth()->user(), $round->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }
        return response()->json([
            'data' => [
                ...$round->makeVisible(ProgramRound::AI_PRIVATE_FIELDS)->toArray(),
                'status' => ApiContract::statusMeta('program_round', $round->status),
                'reviewers' => $round->reviewers,
                'configuration_progress' => $this->configurationProgress($round),
                'readiness' => $this->config()->readiness($round),
            ]
        ], 200);
    }

    /**
     * Is this the program's last planned round, the one whose advancing applicants are awarded?
     * Rounds are created one at a time, so "no later round exists yet" says nothing: a 3-round program with
     * only round 1 created is not finished after round 1.
     */
    private function isFinalRound(ProgramRound $round): bool
    {
        $program = $round->program;

        if (($program->program_type ?? 'single_round') !== 'multi_round') {
            return true;
        }

        return (int) $round->round_number >= max(1, (int) ($program->total_rounds ?? 1));
    }

    private function nextRoundExists(ProgramRound $round): bool
    {
        return ProgramRound::where('program_id', $round->program_id)
            ->where('round_number', $round->round_number + 1)
            ->exists();
    }

    private function config(): \App\Service\Program\RoundConfiguration
    {
        return app(\App\Service\Program\RoundConfiguration::class);
    }

    // The wizard steps the person has confirmed, stored on the round (program_rounds.confirmed_steps)
    private function confirmedSteps(ProgramRound $round): array
    {
        return $this->config()->confirmedSteps($round);
    }

    /** The wizard steps a person confirms themselves; publishing is decided by the round's status. */
    private const CONFIRMABLE_STEPS = \App\Service\Program\RoundConfiguration::CONFIRMABLE_STEPS;

    /** Wizard steps (before publish) that are not done yet, as step => label, for the publish check. */
    public function unfinishedSteps(ProgramRound $round): array
    {
        return $this->config()->unfinished($round);
    }

    private function configurationProgress(ProgramRound $round, bool $requireConfirmation = true): array
    {
        return $this->config()->progress($round, $requireConfirmation);
    }

    /**
     * The person confirms a wizard step (saved it, or moved on from it).
     * POST /programs/rounds/{round}/configuration-steps  { step }
     * Refused while the step's data is still incomplete, so a step can never show done when it is not.
     */
    public function confirmStep(Request $request, ProgramRound $round)
    {
        if (!\App\Service\Program\ProgramAccess::owns($round->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $step = $request->validate([
            'step' => 'required|string|in:' . implode(',', self::CONFIRMABLE_STEPS),
        ])['step'];

        $ready = $this->configurationProgress($round, false)['steps'][$step] ?? false;
        if (!$ready) {
            return response()->json([
                'message' => 'This step is not complete yet.',
                'configuration_progress' => $this->configurationProgress($round),
            ], 422);
        }

        $confirmed = collect($this->confirmedSteps($round))->push($step)->unique()->values()->all();
        $round->update(['confirmed_steps' => $confirmed]);

        return response()->json([
            'message' => 'Step confirmed.',
            'configuration_progress' => $this->configurationProgress($round->fresh()),
        ], 200);
    }


    # get applications for a round
    // No list parameters: every applicant of the round (the round page, its cards, panels and modals read the whole field).
    // page / per_page / search / filters / sort / export: the round's table on the server (see RoundApplicantList).
    public function applications(Request $request, $round_id)
    {
        $round = ProgramRound::findOrFail($round_id);
        (new ProgramAccess())->authorizeRound(auth()->user(), $round);

        [$mapped, $stats] = RoundApplicantList::build($round);

        // summary=1: only the counts (the page's cards), not every applicant
        if ($request->boolean('summary')) {
            return response()->json(['success' => true, 'message' => 'Round summary retrieved', 'stats' => $stats, 'data' => ['stats' => $stats]], 200);
        }

        if (! RoundApplicantList::wanted($request)) {
            return response()->json([
                'applications' => $mapped,
                'stats'        => $stats,
            ], 200);
        }

        $list = RoundApplicantList::list($mapped, $request, $round);
        [$items, $page] = $list->fetch();
        $data = [
            'items' => $items->values(),
            'facets' => $list->facets(RoundApplicantList::FACETS),
            'filter_schema' => $list->filterSchema(),
            'stats' => $stats,
            'export_truncated' => $list->exportTruncated(),
        ];
        if ($page) {
            $data['pagination'] = ApiContract::pagination($page);
        }

        return response()->json([
            'success' => true,
            'message' => 'Round applications retrieved',
            'applications' => $items->values(),
            'stats' => $stats,
            'data' => $data,
        ], 200);
    }

    /**
     * GET programs/rounds/{round}/applications/score-line?mode=accept|reject&score=N
     * What a "decide by score" line would do in a manual round, without doing it: the applicants still to be decided who
     * have submitted and sit at or above the line (accept) or at or below it (reject), and how many have no score yet.
     * A pass / fail round counts criteria passed (0 to the number of criteria); the others points (0 to 100).
     */
    public function scoreLine(Request $request, $round_id)
    {
        $round = ProgramRound::findOrFail($round_id);
        (new ProgramAccess())->authorizeRound(auth()->user(), $round);
        $data = $request->validate(['mode' => 'required|in:accept,reject', 'score' => 'nullable|numeric']);

        $passFail = $round->rubric_mode === 'pass_fail';
        $criteria = is_array($round->scoring_criteria) ? count($round->scoring_criteria) : 0;
        $top = $passFail ? max($criteria, 1) : 100;
        $score = isset($data['score']) ? min($top, max(0, (float) $data['score'])) : null;

        [$mapped] = RoundApplicantList::build($round);
        $line = RoundApplicantList::scoreLine($mapped, $round, $data['mode'], $score);

        return response()->json(['success' => true, 'message' => 'Score line preview', 'data' => [
            'mode' => $data['mode'],
            'score' => $score,
            'pass_fail' => $passFail,
            'criteria_count' => $criteria,
            'top' => $top,
            'waiting' => $line['waiting'],
            'scored' => $line['scored'],
            'unscored' => $line['unscored'],
            'count' => $line['rows']->count(),
            'items' => $line['rows']->map(fn ($a) => [
                'id' => $a['id'],
                'name' => $a['startup_name'] ?? RoundApplicantList::name($a),
                'score' => RoundApplicantList::lineScore($a, $passFail),
            ])->values(),
        ]], 200);
    }

    /**
     * POST programs/rounds/{round}/applications/decide
     * Accept (advance) or reject many applicants of a manual round at once, checked here rather than in the browser:
     *   action  advance | reject
     *   ids     the applicants picked, or
     *   score   a score line instead of ids (advance: at or above it; reject: at or below it), see scoreLine
     *   reason  the note kept with a rejection (required to reject)
     * Each applicant goes through the same single advance / reject as one by one. Skipped (and why): not in this round
     * now, already decided, or (to advance) not submitted yet. Answers {done: [ids], skipped: [{id, reason}], failed: [{id, message}]}.
     */
    public function decideMany(Request $request, $round_id)
    {
        $round = ProgramRound::findOrFail($round_id);
        (new ProgramAccess())->authorizeRound(auth()->user(), $round);
        if (! \App\Service\Program\ProgramAccess::owns($round->program)) {
            return response()->json(['message' => 'Only the program team can decide applications.', 'error' => 'Unauthorized'], 403);
        }
        $data = $request->validate([
            'action' => 'required|in:advance,reject',
            'ids' => 'required_without:score|array|max:1000',
            'ids.*' => 'integer',
            'score' => 'required_without:ids|nullable|numeric',
            'reason' => 'required_if:action,reject|nullable|string|max:2000',
        ]);
        if ($round->advancement_mode !== 'manual') {
            return response()->json(['message' => 'This round decides by its own rule when it is finalized.', 'error' => 'Round does not allow manual decisions'], 422);
        }

        [$mapped] = RoundApplicantList::build($round);
        $rows = $mapped->keyBy('id');
        $ids = array_key_exists('ids', $data) && $data['ids'] !== null
            ? array_values(array_unique(array_map('intval', $data['ids'])))
            : RoundApplicantList::scoreLine($mapped, $round, $data['action'] === 'advance' ? 'accept' : 'reject', (float) $data['score'])['rows']->pluck('id')->all();

        $done = [];
        $skipped = [];
        $failed = [];
        foreach ($ids as $id) {
            $row = $rows->get($id);
            $reason = match (true) {
                ! $row || (int) ($row['current_round_id'] ?? 0) !== (int) $round->id => 'not_in_round',
                RoundApplicantList::decision($row) !== 'pending' => 'decided',
                $data['action'] === 'advance' && RoundApplicantList::awaiting($row) => 'awaiting',
                default => null,
            };
            if ($reason) {
                $skipped[] = ['id' => $id, 'reason' => $reason];
                continue;
            }

            $application = ProgramApplication::find($id);
            $single = new Request(['notes' => $data['action'] === 'reject' ? $data['reason'] : null]);
            $response = $data['action'] === 'advance' ? $this->advanceManual($single, $application) : $this->rejectManual($single, $application);
            if ($response->getStatusCode() < 300) {
                $done[] = $id;
            } else {
                $body = $response->getData(true);
                $failed[] = ['id' => $id, 'message' => $body['message'] ?? $body['error'] ?? 'Could not be decided.'];
            }
        }

        return response()->json([
            'success' => true,
            'message' => count($done).' decided, '.count($skipped).' skipped, '.count($failed).' failed.',
            'data' => ['done' => $done, 'skipped' => $skipped, 'failed' => $failed],
        ], 200);
    }

    /**
     * GET programs/{program}/round-applications
     * Everyone in the program once, in the round they are in now (each round's own list also holds people who moved on
     * from it), with the round attached as `in_round`. The program's team sees every round; a Business Coach sees the
     * rounds they review (as before, when the page read each round's list on its own).
     * Takes the shared list request: search, filters[round|status|ai|sector][], sort (applied|name), page, export.
     */
    public function programApplications(Request $request, Program $program)
    {
        $access = new ProgramAccess();
        $access->authorizeProgramStaff(auth()->user(), $program);

        $rounds = ProgramRound::where('program_id', $program->id)->orderBy('round_number')->get();
        if (! $access->ownsProgram(auth()->user(), $program)) {
            $mine = \App\Models\Programs\Rounds\RoundReviewer::where('user_id', auth()->id())->whereIn('round_id', $rounds->pluck('id'))->pluck('round_id')->all();
            $rounds = $rounds->filter(fn ($r) => in_array($r->id, $mine))->values();
        }

        $rows = collect();
        foreach ($rounds as $round) {
            [$mapped] = RoundApplicantList::build($round);
            $mapped->filter(fn ($a) => ($a['participation']['is_current'] ?? null) !== false)
                ->each(fn ($a) => $rows->push($a + ['in_round' => ['id' => $round->id, 'round_name' => $round->round_name, 'round_number' => (int) $round->round_number]]));
        }

        $statusKey = fn ($a) => RoundApplicantList::awaiting($a) ? 'awaiting'
            : (($d = RoundApplicantList::decision($a)) === 'pending' ? 'in_review' : $d);
        $aiGroup = fn ($a) => match ($a['ai_review']['status'] ?? null) {
            'queued', 'extracting', 'analyzing' => 'working',
            'ready' => 'ready',
            'needs_attention', 'failed' => 'attention',
            default => null,
        };
        $name = fn ($a) => ($a['startup_name'] ?? null) ?: (($a['business_name'] ?? null) ?: (($a['contact_person_name'] ?? null) ?: (($a['applicant_name'] ?? null) ?: '#'.$a['id'])));
        $applied = fn ($a) => ($v = $a['created_at'] ?? null) ? \Illuminate\Support\Carbon::parse($v)->format('Y-m-d H:i:s') : '';

        $list = \App\Support\CollectionList::for($rows, $request)
            ->search(fn ($a) => implode(' ', [$name($a), $a['contact_person_name'] ?? '', $a['applicant_name'] ?? '', $a['contact_person_email'] ?? '', $a['email'] ?? '', $a['in_round']['round_name']]))
            ->filter('id', fn ($a) => $a['id'])
            ->filter('round', fn ($a) => $a['in_round']['id'])
            ->filter('status', $statusKey)
            ->filter('ai', $aiGroup)
            ->filter('sector', fn ($a) => RoundApplicantList::clean($a['sector'] ?? null))
            ->sortable(['applied' => $applied, 'name' => fn ($a) => mb_strtolower($name($a))], default: '-applied');

        [$items, $page] = $list->fetch();
        $data = [
            'items' => $items->values(),
            'facets' => $list->facets(['round', 'status', 'ai', 'sector']),
            'stats' => ['total' => $rows->count(), 'rounds' => $rounds->count()],
            'export_truncated' => $list->exportTruncated(),
        ];
        if ($page) {
            $data['pagination'] = ApiContract::pagination($page);
        }

        return response()->json(['success' => true, 'message' => 'Program applications retrieved', 'data' => $data], 200);
    }

    public function application_show($application_id)
    {
        $application = ProgramApplication::findOrFail($application_id);
        (new ProgramAccess())->authorizeApplication(auth()->user(), $application);

        $round = $application->currentRound;
        if (! $round) {
            return response()->json(['application' => $application->toArray()], 200);
        }

        return response()->json(['application' => $this->roundApplicationPayload($application, $round)], 200);
    }

    /**
     * One application as it stands in ONE round (the round in the address), not wherever it is now.
     * GET /programs/rounds/{round}/applications/{application}
     */
    public function roundApplicationShow($round_id, $application_id)
    {
        $round = ProgramRound::findOrFail($round_id);
        $application = ProgramApplication::findOrFail($application_id);

        (new ProgramAccess())->authorizeApplication(auth()->user(), $application);

        if ((int) $application->program_id !== (int) $round->program_id) {
            return response()->json(['message' => 'This application is not part of this round.'], 404);
        }

        $participation = RoundParticipation::for($application, $round);
        if ($participation['state'] === 'not_in_round') {
            // Not an error for the page: a round nobody has been advanced into yet simply has nobody in it.
            return response()->json(['message' => $participation['reason'], 'participation' => $participation], 404);
        }

        return response()->json(['application' => $this->roundApplicationPayload($application, $round)], 200);
    }

    /**
     * What the program team may read about an application in a round. Answers, documents and scores belong to
     * that round alone, and only exist for them once the applicant has submitted it: an advanced applicant who has
     * not submitted yet shows the round's setup (its questions and documents) and the reason, not saved drafts.
     */
    private function roundApplicationPayload(ProgramApplication $application, ProgramRound $round): array
    {
        $round->load(['questions', 'knockoutQuestions']);
        // The program (title, currency, the organization's logo) is what pages show beside the application
        $application->loadMissing('program');
        $roundId = $round->id;
        $history = ApplicationRoundHistory::where('application_id', $application->id)->where('round_id', $roundId)->first();
        $participation = RoundParticipation::for($application, $round, $history);
        $isCurrent = $participation['is_current'];

        if ($participation['submitted']) {
            $application->load([
                'roundAnswers' => fn ($q) => $q->where('round_id', $roundId),
                'scores' => fn ($q) => $q->where('round_id', $roundId),
                'scores.reviewer',
                'roundDocuments' => fn ($q) => $q->where('round_id', $roundId),
            ]);
        } else {
            foreach (['roundAnswers', 'scores', 'roundDocuments'] as $relation) {
                $application->setRelation($relation, collect());
            }
        }

        // Is this application assigned to the signed-in person to review in this round? (a team member or an external reviewer)
        $myReviewAssignment = \App\Models\Programs\Rounds\ReviewerApplicationAssignment::where('application_id', $application->id)
            ->where('round_id', $roundId)
            ->where('reviewer_id', auth()->id())
            ->latest('id')
            ->first();

        // The status words describe THIS round. For a round the application has left, they come from what happened there.
        $roundStatus = $application->round_status;
        $knockoutStatus = $application->knockout_status;
        $averageScore = $application->average_score;
        if (! $participation['submitted']) {
            $roundStatus = $participation['state'] === 'not_submitted' ? ($history?->outcome === 'not_selected' ? 'not_selected' : 'draft') : 'draft';
            $knockoutStatus = 'pending';
            $averageScore = null;
        } elseif (! $isCurrent) {
            $outcome = RoundParticipation::outcome($history, false);
            $roundStatus = match ($outcome) {
                'advanced', 'awarded' => 'advanced',
                'not_selected' => 'not_selected',
                default => 'submitted',
            };
            $knockoutStatus = in_array($outcome, ['advanced', 'awarded'], true) ? 'passed' : $knockoutStatus;
            $averageScore = $history?->average_score;
        }

        if ((new ProgramAccess())->isApplicant(auth()->user(), $application)) {
            foreach (['questions', 'knockoutQuestions'] as $relation) {
                if ($round->relationLoaded($relation)) {
                    $round->setRelation($relation, $round->{$relation}->map(
                        fn (RoundCustomQuestion $question) => $question->applicantView()
                    ));
                }
            }
        }

        $roundData = $round->toArray();

        // Who the application is assigned to, for the program team only (an applicant never sees their reviewer)
        $assignedReviewer = null;
        if ($application->assigned_reviewer_id && ! (new ProgramAccess())->isApplicant(auth()->user(), $application)) {
            // Name and photo only: the page offers a Message button, so the email is not needed
            $assignedReviewer = $application->reviewer()->first()?->only(['id', 'first_name', 'last_name', 'image']);
        }

        return [
            ...$application->toArray(),
            'assigned_reviewer' => $assignedReviewer,
            'current_round' => $roundData,
            'viewed_round_id' => $roundId,
            'participation' => $participation,
            'average_score' => $averageScore,
            'my_review_assignment' => $myReviewAssignment,
            'status' => \App\Support\ApiContract::statusMeta('program_application', $application->status),
            'round_status' => \App\Support\ApiContract::statusMeta('program_application_round', $roundStatus),
            'knockout_status' => \App\Support\ApiContract::statusMeta('knockout', $knockoutStatus),
            'funding_setup_status' => \App\Support\ApiContract::statusMeta('funding_setup', $application->funding_setup_status),
        ];
    }

    /**
     * A later round opens after the round before it closes. Rounds can be created at any time;
     * this only constrains the dates they are given.
     */
    private function assertOpensAfterPreviousRound(int $programId, int $roundNumber, ?\Carbon\CarbonInterface $opensAt): void
    {
        if ($roundNumber < 2 || ! $opensAt) {
            return;
        }

        $previous = ProgramRound::where('program_id', $programId)->where('round_number', $roundNumber - 1)->first();
        $previousCloses = $previous?->closesAt();
        if (! $previous || ! $previousCloses) {
            return;
        }

        // Finalized early: that round is over, whatever its planned close date was
        if ($previous->status === 'finalized') {
            return;
        }

        if ($opensAt->lessThanOrEqualTo($previousCloses)) {
            throw ValidationException::withMessages([
                'open_date' => ['Round ' . $roundNumber . ' must open after Round ' . ($roundNumber - 1) . ' closes on ' . ProgramSchedule::describe($previousCloses, $previous->scheduleTimezone()) . ', unless Round ' . ($roundNumber - 1) . ' is finalized early.'],
            ]);
        }
    }

    /** Round moment fields => the date field each one fills. */
    private const ROUND_MOMENTS = ['opens_at' => 'open_date', 'closes_at' => 'close_date'];

    /**
     * Puts the parsed moments (UTC) in place of the raw ones and refuses a closing moment that is not after the
     * opening one. $round is the saved round on an update (its other moment counts), null on a create.
     */
    private function withRoundMoments(array $validated, array $moments, ?ProgramRound $round): array
    {
        unset($validated['opens_at'], $validated['closes_at'], $validated['timezone']);
        $opens = $moments['opens_at'] ?? $round?->opensAt();
        $closes = $moments['closes_at'] ?? $round?->closesAt();
        if ($moments !== [] && $opens && $closes && $closes->lte($opens)) {
            throw ValidationException::withMessages(['closes_at' => ['The round must close after it opens.']]);
        }

        return array_merge($validated, $moments);
    }

    /** When the round being saved opens: the moment sent, else the start of the open date in the program's zone. */
    private function sentOpening(array $validated, string $timezone): ?\Carbon\CarbonInterface
    {
        return $validated['opens_at'] ?? (isset($validated['open_date']) ? ProgramSchedule::dayBound($validated['open_date'], $timezone, false) : null);
    }

    public function store(Request $request, Program $program)
    {
        $userId = auth()->id();

        // Authorization
        if (!\App\Service\Program\ProgramAccess::owns($program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        // Moments sent with their time (opens_at / closes_at) fill open_date / close_date, so the date rules still apply
        $moments = ProgramSchedule::readMoments($request, self::ROUND_MOMENTS, ProgramSchedule::forRequest($request));

        DB::beginTransaction();
        try {
            $validated = $request->validate([
                'round_name' => 'required|string|max:100',
                'open_date' => 'required|date',
                'close_date' => 'required|date|' . (isset($moments['closes_at']) ? 'after_or_equal' : 'after') . ':open_date',
                'opens_at' => 'nullable|date',
                'closes_at' => 'nullable|date',
                'review_period_end' => 'nullable|date|after:close_date',
                'announcement_date' => 'nullable|date|after:close_date',

                // Scoring rubric
                'rubric_mode' => ['nullable', Options::in('rubric_modes')],
                // Criteria can be added after the questions exist (they are required to publish, not to save)
                'scoring_criteria' => 'nullable|array',

                // Question
                'round_questions' => 'nullable|array',
                'round_questions.*.question_text' => 'nullable|string|max:255',
                'round_questions.*.question_type' => 'required|in:knockout,short_answer,long_text,long_answer,paragraph,multiple_choice,checkbox,checkboxes,dropdown,yes_no,true_false,rating,rating_scale,linear_scale,number,email,phone,phone_number,url,url_website,video_link,date,time,datetime,date_time,file_upload,address,currency,currency_money,percentage,matrix,matrix_grid,ranking,signature,budget_breakdown,knockout_yes_no,location',
                'round_questions.*.options' => 'nullable|array',
                'round_questions.*.file_category' => 'nullable',
                'round_questions.*.is_required' => 'nullable|boolean',
                'round_questions.*.display_order' => 'nullable|integer|min:1',
                'round_questions.*.knockout_fail_value' => 'nullable|string|max:45',
                'round_questions.*.use_in_match_score' => 'sometimes|boolean',
                'round_questions.*.match_points' => 'nullable|integer|min:1|max:100',
                'round_questions.*.match_answers' => 'nullable|array',

                'knockout_questions' => 'nullable|array',
                'knockout_questions.*.text' => 'required|string|max:500',
                'knockout_questions.*.disqualify_if' => 'required|string|max:100',

                'required_documents' => 'nullable|array',

                // Reviewer settings
                'assignment_type' => ['nullable', Options::in('round_assignment_types')],
                'assignment_method' => ['nullable', Options::in('round_assignment_methods')],
                // Share applications out by the coaches' expertise (round robin / load balanced only)
                'match_expertise' => 'sometimes|boolean',
                'min_reviewers_required' => 'nullable|integer|min:1',

                // Advancement settings
                'advancement_mode' => ['nullable', Options::in('advancement_modes')],
                'score_threshold' => 'nullable|numeric|min:0|max:100',
                'max_advancing' => 'nullable|integer|min:1',
                'tie_breaker_rule' => ['nullable', Options::in('tie_rules')],
            ] + app(\App\Service\AiReview\AiRoundSettings::class)->rules());
            $aiChanges = app(\App\Service\AiReview\AiRoundSettings::class)->apply($validated, null, $request, $program);

            // Check if round number already exists
            $rounds = ProgramRound::where('program_id', $program->id)->count();
            $max_rounds = $program->total_rounds;
            if ($max_rounds && $rounds >= $max_rounds) {
                throw ValidationException::withMessages([
                    'round_number' => ['Maximum number of rounds reached for this program']
                ]);
            }

            $validated['program_id'] = $program->id;
            $validated['round_number'] = $rounds ? $rounds + 1 : 1;
            $validated = $this->withRoundMoments($validated, $moments, null);
            $this->assertOpensAfterPreviousRound($program->id, $validated['round_number'], $this->sentOpening($validated, $program->scheduleTimezone()));
            $validated['rubric_mode'] = $validated['rubric_mode'] ?? 'weighted';
            $validated['assignment_type'] = $validated['assignment_type'] ?? 'owner_only';
            $validated['assignment_method'] = $validated['assignment_method'] ?? 'manual';
            $validated['advancement_mode'] = $validated['advancement_mode'] ?? 'manual';
            $validated['status'] = 'draft';

            // round_questions are saved as the round's questions below, not as a column of the round
            $round = ProgramRound::create(\Illuminate\Support\Arr::except($validated, ['round_questions']));
            app(\App\Service\AiReview\AiRoundSettings::class)->record($aiChanges, $round);

            if ($request->has('round_questions') || $request->has('knockout_questions')) {
                RoundCustomQuestion::where('round_id', $round->id)->delete();
            }

            $matchScore = app(RoundMatchScore::class);
            foreach ($validated['round_questions'] ?? [] as $index => $q) {
                $questionData = [
                    'round_id' => $round->id,
                    'question_text' => $q['question_text'] ?? '',
                    'question_type' => $q['question_type'],
                    'options' => $q['options'] ?? null,
                    'is_required' => $q['is_required'] ?? true,
                    'display_order' => $q['display_order'] ?? ($index + 1),
                    'knockout_fail_value' => $q['knockout_fail_value'] ?? null,
                ];
                $questionData = $matchScore->prepareQuestionForSave($round, $questionData + array_intersect_key($q, array_flip([
                    'use_in_match_score', 'match_points', 'match_answers', 'file_category',
                ])));
                RoundCustomQuestion::create($questionData);
            }

            // Knockout questions
            foreach ($validated['knockout_questions'] ?? [] as $index => $q) {
                RoundCustomQuestion::create([
                    'round_id' => $round->id,
                    'question_text' => $q['text'] ?? '',
                    'question_type' => 'knockout',
                    'is_required' => true,
                    'display_order' => count($validated['round_questions'] ?? []) + $index + 1,
                    'knockout_fail_value' => $q['disqualify_if'] ?? null,
                    'use_in_match_score' => false,
                    'match_points' => null,
                    'match_answers' => null,
                ]);
            }

            if($max_rounds == $validated['round_number']){
                $program->status = 'published';
                $program->save();
            }

            DB::commit();
            return response()->json([
                'message' => 'Round created successfully',
                'data' => $round->makeVisible(ProgramRound::AI_PRIVATE_FIELDS),
            ], 201);

        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'Validation failed.', 'errors' => $e->errors()
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    /**
     * Update round
     * PATCH /api/v1/program/rounds/{round}
     */
    public function update(Request $request, ProgramRound $round)
    {
        $userId = auth()->id();

        // Authorization
        if (!\App\Service\Program\ProgramAccess::owns($round->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $moments = ProgramSchedule::readMoments($request, self::ROUND_MOMENTS, ProgramSchedule::forRequest($request));

        DB::beginTransaction();
        try {
            $validated = $request->validate([
                'round_name' => 'sometimes|required|string|max:100',
                'open_date' => 'sometimes|required|date',
                'close_date' => 'sometimes|required|date',
                'opens_at' => 'sometimes|nullable|date',
                'closes_at' => 'sometimes|nullable|date',
                'review_period_end' => 'nullable|date',
                'announcement_date' => 'nullable|date',
                'rubric_mode' => ['sometimes', Options::in('rubric_modes')],
                // Criteria can be added after the questions exist (they are required to publish, not to save)
                'scoring_criteria' => 'nullable|array',

                // Question
                'round_questions' => 'nullable|array',
                'round_questions.*.id' => 'nullable|integer',
                'round_questions.*.question_text' => 'nullable|string|max:255',
                'round_questions.*.question_type' => 'required|in:knockout,short_answer,long_text,long_answer,paragraph,multiple_choice,checkbox,checkboxes,dropdown,yes_no,true_false,rating,rating_scale,linear_scale,number,email,phone,phone_number,url,url_website,video_link,date,time,datetime,date_time,file_upload,address,currency,currency_money,percentage,matrix,matrix_grid,ranking,signature,budget_breakdown,knockout_yes_no,location',
                'round_questions.*.options' => 'nullable|array',
                'round_questions.*.file_category' => 'nullable',
                'round_questions.*.is_required' => 'nullable|boolean',
                'round_questions.*.display_order' => 'nullable|integer|min:1',
                'round_questions.*.knockout_fail_value' => 'nullable|string|max:45',
                'round_questions.*.use_in_match_score' => 'sometimes|boolean',
                'round_questions.*.match_points' => 'nullable|integer|min:1|max:100',
                'round_questions.*.match_answers' => 'nullable|array',

                'knockout_questions' => 'nullable|array',
                'knockout_questions.*.text' => 'required|string|max:500',
                'knockout_questions.*.disqualify_if' => 'required|string|max:100',

                'required_documents' => 'nullable|array',
                'assignment_type' => ['sometimes', Options::in('round_assignment_types')],
                'assignment_method' => ['sometimes', Options::in('round_assignment_methods')],
                'match_expertise' => 'sometimes|boolean',
                'min_reviewers_required' => 'nullable|integer|min:1',
                'advancement_mode' => ['sometimes', Options::in('advancement_modes')],
                'score_threshold' => 'nullable|numeric|min:0|max:100',
                'max_advancing' => 'nullable|integer|min:1',
                'tie_breaker_rule' => ['nullable', Options::in('tie_rules')],
            ] + app(\App\Service\AiReview\AiRoundSettings::class)->rules());
            $aiChanges = app(\App\Service\AiReview\AiRoundSettings::class)->apply($validated, $round, $request);

            // The status is never set from here: publishing and finalizing have their own endpoints with their own checks
            $validated = $this->withRoundMoments($validated, $moments, $round);
            if (array_key_exists('open_date', $validated)) {
                $this->assertOpensAfterPreviousRound($round->program_id, (int) $round->round_number, $this->sentOpening($validated, $round->scheduleTimezone()));
            }

            // round_questions are saved as the round's questions below, not as a column of the round (as in store)
            $round->update(\Illuminate\Support\Arr::except($validated, ['round_questions']));
            app(\App\Service\AiReview\AiRoundSettings::class)->record($aiChanges, $round);

            $matchScore = app(RoundMatchScore::class);
            foreach ($validated['round_questions'] ?? [] as $index => $q) {
                $question = isset($q['id'])
                    ? RoundCustomQuestion::where('round_id', $round->id)->find($q['id'])
                    : null;
                if (isset($q['id']) && ! $question) {
                    throw ValidationException::withMessages([
                        "round_questions.{$index}.id" => ['The selected question does not belong to this round.'],
                    ]);
                }

                $questionData = [
                    'round_id' => $round->id,
                    'question_text' => $q['question_text'] ?? '',
                    'question_type' => $q['question_type'],
                    'options' => $q['options'] ?? null,
                    'is_required' => $q['is_required'] ?? true,
                    'display_order' => $q['display_order'] ?? ($index + 1),
                    'knockout_fail_value' => $q['knockout_fail_value'] ?? null,
                ];
                $questionData = $matchScore->prepareQuestionForSave($round, array_merge(
                    $questionData,
                    array_intersect_key($q, array_flip(['use_in_match_score', 'match_points', 'match_answers', 'file_category']))
                ), $question);
                $question ? $question->update($questionData) : RoundCustomQuestion::create($questionData);
            }

            // Knockout questions
            foreach ($validated['knockout_questions'] ?? [] as $index => $q) {
                $question = isset($q['id'])
                    ? RoundCustomQuestion::where('round_id', $round->id)->find($q['id'])
                    : null;
                if (isset($q['id']) && ! $question) {
                    throw ValidationException::withMessages([
                        "knockout_questions.{$index}.id" => ['The selected question does not belong to this round.'],
                    ]);
                }

                $questionData = [
                    'round_id' => $round->id,
                    'question_text' => $q['text'] ?? '',
                    'question_type' => 'knockout',
                    'is_required' => true,
                    'display_order' => count($validated['round_questions'] ?? []) + $index + 1,
                    'knockout_fail_value' => $q['disqualify_if'] ?? null,
                    'use_in_match_score' => false,
                    'match_points' => null,
                    'match_answers' => null,
                ];
                $question ? $question->update($questionData) : RoundCustomQuestion::create($questionData);
            }

            $matchScore->recalculateRound($round);

            DB::commit();

            // Notify if needed (e.g. if round is published or closed)

            return response()->json([
                'message' => 'Round updated successfully',
                'data' => $round->makeVisible(ProgramRound::AI_PRIVATE_FIELDS),
            ]);

        } catch (ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $e->errors()
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, [
                'input' => request()->except(['password', 'token'])
            ]);
            return response()->json([
                'message' => 'Something went wrong, please try again later.'
            ], 500);
        }
    }

    /**
     * Delete round
     * DELETE /api/v1/program/rounds/{round}
     */
    public function destroy(ProgramRound $round)
    {
        $userId = auth()->id();

        // Authorization
        if (!\App\Service\Program\ProgramAccess::owns($round->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        // Cannot delete if applications exist
        $hasApplications = ProgramApplication::where('current_round_id', $round->id)->exists();

        if ($hasApplications) {
            return response()->json([
                'error' => 'Cannot delete round with existing applications'
            ], 422);
        }

        $round->delete();

        return response()->json([
            'message' => 'Round deleted successfully',
        ]);
    }

    /**
     * Finalize round and process advancement
     * POST /api/v1/program/rounds/{round}/finalize
     */
    public function finalize(Request $request, ProgramRound $round)
    {
        $userId = auth()->id();

        if (!\App\Service\Program\ProgramAccess::owns($round->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        if ($round->status === 'finalized') {
            return response()->json(['error' => 'Round already finalized'], 422);
        }

        // A round that was never published has nothing to finalize; publish it first
        if ($round->status === 'draft') {
            $message = 'This round is still a draft. Finish setting it up and publish it before it can be finalized.';
            return response()->json(['message' => $message, 'error' => $message], 422);
        }

        $reviewPeriodEnd = $round->review_period_end ?? $round->close_date;
        if (!$reviewPeriodEnd || now()->startOfDay()->lte($reviewPeriodEnd->copy()->startOfDay())) {
            $message = $reviewPeriodEnd
                ? 'This round can only be finalized after the review period ends on ' . $reviewPeriodEnd->format('j M Y') . '.'
                : 'Set a review period end date before finalizing this round.';
            return response()->json(['message' => $message, 'error' => $message], 422);
        }

        // A manual round has no scores to total up: the owner accepts or rejects each application, and the round is
        // finalized once every one has a decision.
        if (($round->advancement_mode ?? 'manual') === 'manual') {
            $undecided = ProgramApplication::where('current_round_id', $round->id)
                ->whereIn('round_status', ['submitted', 'assigned', 'under_review', 'scored', 'draft'])
                ->count();

            if ($undecided > 0) {
                $message = $undecided === 1
                    ? '1 application still needs a decision. Accept or reject it before finalizing this round.'
                    : "{$undecided} applications still need a decision. Accept or reject each one before finalizing this round.";

                return response()->json(['message' => $message, 'error' => $message, 'undecided_applications' => $undecided], 422);
            }

            if (!$this->isFinalRound($round) && !$this->nextRoundExists($round)) {
                $message = 'Create round ' . ($round->round_number + 1) . ' before finalizing this round, so the applicants who advance have somewhere to go.';
                return response()->json(['message' => $message, 'error' => $message], 422);
            }

            $this->rejectUnderCapReviewerOrders($round);

            $isFinal = $this->isFinalRound($round);
            $advancedCount = $this->roundOutcomes($round)->whereIn('outcome', ['advanced', 'awarded'])->count();

            $round->status = 'finalized';
            $round->save();

            if ($isFinal) {
                $program = $round->program;
                $program->status = 'awarded';
                $program->save();

                $awarded = ProgramApplication::where('program_id', $round->program_id)->whereIn('status', ['awarded', 'in_monitoring', 'completed'])->count();
                $this->programNotification->send('program.awarded', \App\Service\Program\ProgramTeam::members($program)->all(), [
                    'program_title' => $program->program_title,
                    'awarded_count' => $awarded,
                    'total_amount'  => $awarded * $program->funding_per_business,
                    'program_id'    => $program->id,
                ]);
            }

            // Applicants were told one by one when they were accepted or rejected, so only the reviewers are paid here
            $payments = $this->startReviewerPayments($round);

            return response()->json([
                'message' => 'Round finalized successfully',
                'data' => ['advanced' => $advancedCount, 'not_selected' => 0, 'payments' => $payments],
            ]);
        }

        return $this->finalizeScoredRound($round);
    }

    /**
     * DECISION-1 (warn only): a score-based round with applications that have no score yet would turn them all down for
     * not being reviewed, so the preview says so. In an AI-only round the reason is usually that the AI review is off or
     * has not run, so it says that.
     */
    private function unscoredBlocker(ProgramRound $round, int $unscored): ?string
    {
        if ($unscored < 1) return null;

        $apps = $unscored === 1 ? '1 application has' : "{$unscored} applications have";
        if ($round->isAiOnly()) {
            return config('ai_review.enabled')
                ? "{$apps} no score yet: the AI review has not run for them. Finalizing now turns them down without a review; wait for it to finish (or re-run it) first."
                : "{$apps} no score yet: AI review is switched off, so this AI-only round cannot score them. Finalizing now turns them down without a review; turn AI review on, or change the round to manual review.";
        }

        return "{$apps} no score yet. Finalizing now turns them down without a review.";
    }

    /** Apply scoring outcomes and finish a scored round after its preconditions pass. */
    private function finalizeScoredRound(ProgramRound $round)
    {
        DB::beginTransaction();
        try {
            $knockoutService = new KnockoutEvaluator();

            // The review window has ended; applications without a completed review cannot advance.
            $unreviewedApplications = ProgramApplication::where('current_round_id', $round->id)
                ->where(function ($query) {
                    $query->whereNull('round_status')->orWhereIn('round_status', ['draft', 'submitted', 'assigned', 'under_review']);
                })->get();
            $unreviewedApplications->each(function ($app) {
                    $app->round_status = 'not_selected';
                    $app->status = 'rejected'; // ISSUE-29: not "approved" from an earlier round
                    $app->save();
                    $this->roundHistory->update($app, 'not_selected', 'Review period ended without a completed score');
                });
            $unreviewedApplicationIds = $unreviewedApplications->pluck('id')->all();

            $applications = ProgramApplication::where('current_round_id', $round->id)
                ->where('round_status', 'scored')->get();

            foreach ($applications as $app) {
                $knockoutService->evaluate($app);
            }
            $failedKoApps = $applications->where('knockout_status', 'failed');
            $applications = $applications->where('knockout_status', '!=', 'failed');

            $advanced = []; $notSelected = $unreviewedApplications->all();

            // 3. Immediately handle failed apps
            foreach ($failedKoApps as $app) {
                $app->round_status = 'not_selected';
                $app->status = 'rejected'; // ISSUE-29
                $this->roundHistory->update($app, 'not_selected', 'failed knockout');
                $app->save();

                $notSelected[] = $app;
            }

            // Check if this is the final round
            $isFinalRound = $this->isFinalRound($round);

            // Applicants cannot advance to a round that has not been created yet
            if (!$isFinalRound && !$this->nextRoundExists($round)) {
                DB::rollBack();
                return response()->json([
                    'error' => 'Create round ' . ($round->round_number + 1) . ' before finalizing this round, so the applicants who advance have somewhere to go.',
                ], 422);
            }

            // Apply the round's rule (score threshold or top N). A tie at the cut-off follows the round's tie-breaker;
            // when the owner has not chosen one, finalizing stops so no applicant is dropped by chance.
            $selection = $this->selectByRule($round, $applications);

            if ($selection['tie'] && empty($selection['tie']['resolved'])) {
                DB::rollBack();
                $message = $this->tieMessage($selection['tie']);
                return response()->json(['message' => $message, 'error' => $message, 'tie' => $selection['tie']], 422);
            }

            $advanced = $selection['advanced'];
            $notSelected = array_merge($notSelected, $selection['not_selected']);

            $program = $round->program;
            $maxAwardees = $program->max_awardees ?? floor($program->total_program_amount / $program->funding_per_business);
            $awardedCount = 0;

            $total_applicants = $round->applications()->count();

            // Update application statuses
            $nextRound = null;

            if (!$isFinalRound) {
                $nextRound = ProgramRound::where('program_id', $round->program_id)
                    ->where('round_number', $round->round_number + 1)->first();
            }

            foreach ($advanced as $app) {
                $app->round_status = 'advanced';
                $app->assigned_reviewer_id = null;

                if($app->status == 'pending'){
                    $app->status = 'approved';
                }

                if ($isFinalRound) {
                    // NEW: Auto-award in final round

                    if ($awardedCount >= $maxAwardees) {
                        $app->round_status = 'not_selected';
                        $app->status = 'rejected'; // ISSUE-29

                        // not_selected on a round
                        $this->roundHistory->update($app, 'not_selected', 'max limit');

                        $notSelected[] = $app;
                        $app->save();
                        continue;
                    }

                    // Calculate total from milestones
                    $totalAmount = $app->program_milestones()->sum('amount');

                    //if ($wallet->balance < $totalAmount) {$app->round_status = 'not_selected';$notSelected[] = $app;$app->save();continue;}
                    //$wallet->balance -= $totalAmount;$wallet->total_reserved += $totalAmount;

                    // Award application
                    $app->status = 'awarded';
                    $app->awarded_amount = $totalAmount;
                    //$app->awarded_at = now();

                    $awardedCount++;

                    $this->roundHistory->update($app, 'awarded', 'Manually awarded');


                } else {
                    // Move to next round

                    // Close & create round history
                    $this->roundHistory->closeAndCreate(
                        $app, $nextRound, $total_applicants, 'in_progress'
                    );

                    if ($nextRound) {
                        $app->current_round_id = $nextRound->id;
                        $app->round_status = 'draft';

                        $app->average_score          = null;      // ← reset
                        $app->is_eligible_to_advance = false;     // ← reset
                        $app->knockout_status        = 'pending'; // ← reset
                    }
                }


                $app->save();
            }

            foreach ($notSelected as $app) {
                if ($app->knockout_status === 'failed') {
                    continue; // already handled
                }

                if (in_array($app->id, $unreviewedApplicationIds, true)) {
                    continue; // already marked not selected with the review period reason
                }

                $app->round_status = 'not_selected';
                $app->status = 'rejected'; // ISSUE-29

                // not_selected on a round
                $this->roundHistory->update($app, 'not_selected', 'low avg score');

                $app->save();
            }

            if ($isFinalRound) {
                $program->status = 'awarded';
                $program->save();

                // Notify program owner
                $this->programNotification->send('program.awarded', \App\Service\Program\ProgramTeam::members($round->program)->all(), [
                    'program_title'   => $round->program->program_title,
                    'awarded_count' => $awardedCount,
                    'total_amount'  => $awardedCount * $round->program->funding_per_business,
                    'program_id'      => $round->program->id,
                ]);
            }

            // Update round status
            $round->status = 'finalized';
            $round->save();
            $this->rejectUnderCapReviewerOrders($round);



            DB::commit();

            // ─── Pay the reviewers ─────────────────────────────────────────────
            $payments = $this->startReviewerPayments($round);

            // notify
            $roundFinalize = new RoundFinalizationService();
            $roundFinalize->sendFinalizationNotifications(
                $round, $advanced, $notSelected, $nextRound, $isFinalRound, $awardedCount
            );

            return response()->json([
                'message' => 'Round finalized successfully',
                'data' => [
                    'advanced' => count($advanced),
                    'not_selected' => count($notSelected),
                    'payments' => $payments,
                ],
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    /** Orders below their agreed paid workload are closed unpaid when the round is finalized. */
    private function rejectUnderCapReviewerOrders(ProgramRound $round): void
    {
        ReviewerOrder::where('round_id', $round->id)
            ->where('order_type', 'round_review')
            ->whereNotIn('work_status', ['approved', 'rejected'])
            ->get()
            ->each(function (ReviewerOrder $order) {
                $required = $order->minimumPaidApplications();
                $completed = $order->applicationAssignments()->where('status', 'completed')->count();
                if ((float) $order->fee_amount > 0 && ($required < 1 || $completed < $required)) {
                    $order->update([
                        'work_status' => 'rejected',
                        'rejection_reason' => 'Minimum paid application threshold was not met before round finalization.',
                    ]);
                }
            });
    }

    /** Has this reviewer scored every application assigned to them in the round? */
    private function reviewerFinishedScoring(ProgramRound $round, $reviewerId): bool
    {
        $assigned = \App\Models\Programs\Rounds\ReviewerApplicationAssignment::where('round_id', $round->id)
            ->where('reviewer_id', $reviewerId)->count();

        if ($assigned === 0) {
            return false;
        }

        $scored = \App\Models\Programs\Rounds\ApplicationScore::where('round_id', $round->id)
            ->where('reviewer_id', $reviewerId)->distinct('application_id')->count('application_id');

        return $scored >= $assigned;
    }

    /**
     * Finalization only retries payment for work the owner has approved.
     * Safe to run again: it only touches fees that are not paid or already on their way. A reviewer who cannot be paid
     * yet (no LIPR wallet, wallet too low) stays "started" and is listed in the result so the owner knows why.
     * @return array{started: int, sent: int, problems: array<int, string>}
     */
    private function startReviewerPayments(ProgramRound $round): array
    {
        return app(\App\Service\Program\ReviewerPaymentService::class)->payApprovedRoundOrders($round);
    }

    /**
     * Start the reviewer payments of a round that is already finalized (for example one finalized before payments
     * were started automatically). Only fees not yet started are touched.
     * POST /api/v1/program/rounds/{round}/reviewer-payments
     */
    public function startPayments(ProgramRound $round)
    {
        if (!\App\Service\Program\ProgramAccess::owns($round->program)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        if ($round->status !== 'finalized') {
            return response()->json(['message' => 'Finalize the round first. Business Coach payments start when it is finalized.'], 422);
        }

        $result = $this->startReviewerPayments($round);

        if ($result['sent'] === 0 && empty($result['problems'])) {
            $message = 'Nothing is ready to pay. Reviewers must meet their paid application threshold and have their work approved first.';
        } else {
            $message = ($result['sent'] > 0
                ? ($result['sent'] === 1 ? '1 reviewer payment was sent over LIPR.' : "{$result['sent']} reviewer payments were sent over LIPR.")
                : 'No payment could be sent.')
                . (empty($result['problems']) ? '' : ' ' . implode(' ', $result['problems']));
        }

        return response()->json(['message' => $message, 'started' => $result['sent'], 'result' => $result]);
    }

    // ─── Finalizing: the rule, ties and a preview ────────────────────────────────

    /**
     * Who the round's rule moves on. Pure: it saves nothing, so the preview and the real finalize agree.
     * @return array{advanced: array, not_selected: array, tie: ?array}
     */
    private function selectByRule(ProgramRound $round, $applications): array
    {
        $apps = collect($applications)->values();

        if ($round->advancement_mode === 'score_threshold') {
            $passing = collect();
            $failing = [];

            foreach ($apps as $app) {
                $eligible = (float) $app->average_score >= (float) $round->score_threshold && $app->is_eligible_to_advance;
                if ($eligible) {
                    $passing->push($app);
                } else {
                    $failing[] = $app;
                }
            }

            $cap = (int) ($round->max_advancing ?? 0);
            if ($cap > 0 && $passing->count() > $cap) {
                $capped = $this->applyCap($round, $passing, $cap);
                return [
                    'advanced' => $capped['advanced'],
                    'not_selected' => array_merge($failing, $capped['not_selected']),
                    'tie' => $capped['tie'],
                ];
            }

            return ['advanced' => $passing->all(), 'not_selected' => $failing, 'tie' => null];
        }

        if ($round->advancement_mode === 'fixed_quota') {
            return $this->applyCap($round, $apps, (int) ($round->max_advancing ?: 10));
        }

        return ['advanced' => [], 'not_selected' => [], 'tie' => null];
    }

    /** Keep the best $cap applications. A tie that straddles the cut-off is resolved by the round's tie-breaker. */
    private function applyCap(ProgramRound $round, $applications, int $cap): array
    {
        $rule = $round->tie_breaker_rule ?: 'manual';

        $ranked = collect($applications)->sort(function ($a, $b) use ($rule) {
            $byScore = (float) $b->average_score <=> (float) $a->average_score;
            return ($byScore === 0 && $rule === 'secondary_metric')
                ? ((float) $b->match_score <=> (float) $a->match_score)
                : $byScore;
        })->values();

        if ($ranked->count() <= $cap) {
            return ['advanced' => $ranked->all(), 'not_selected' => [], 'tie' => null];
        }

        $cut = (float) $ranked[$cap - 1]->average_score;
        $above = $ranked->filter(fn ($a) => (float) $a->average_score > $cut)->count();
        $tied = $ranked->filter(fn ($a) => (float) $a->average_score === $cut)->values();
        $slots = $cap - $above;

        if ($tied->count() <= $slots) {
            return ['advanced' => $ranked->take($cap)->all(), 'not_selected' => $ranked->slice($cap)->values()->all(), 'tie' => null];
        }

        $tie = [
            'score' => $cut,
            'tied' => $tied->count(),
            'slots' => $slots,
            'names' => $tied->map(fn ($a) => $a->startup_name)->values()->all(),
            'resolved' => null,
        ];

        if ($rule === 'allow_over_cap') {
            $tie['resolved'] = 'Everyone tied at the cut-off moves on, so more than ' . $cap . ' advance.';
            return [
                'advanced' => $ranked->filter(fn ($a) => (float) $a->average_score >= $cut)->values()->all(),
                'not_selected' => $ranked->filter(fn ($a) => (float) $a->average_score < $cut)->values()->all(),
                'tie' => $tie,
            ];
        }

        if ($rule === 'secondary_metric') {
            // ISSUE-24: the match score only settles it when it differs at the cut-off; when the last one in and the first
            // one out have the same match score too, it is still a tie for the owner to decide, never an arbitrary pick
            $byMatch = $tied->sortByDesc(fn ($a) => (float) $a->match_score)->values();
            $lastIn = $byMatch[$slots - 1] ?? null;
            $firstOut = $byMatch[$slots] ?? null;
            $stillTied = $lastIn && $firstOut && (float) $lastIn->match_score === (float) $firstOut->match_score;
            $tie['resolved'] = $stillTied ? null : 'Tied applicants are ranked by their match score.';
            if ($stillTied) $tie['still_tied_on_match_score'] = true;
        }

        return ['advanced' => $ranked->take($cap)->all(), 'not_selected' => $ranked->slice($cap)->values()->all(), 'tie' => $tie];
    }

    private function tieMessage(array $tie): string
    {
        if (! empty($tie['still_tied_on_match_score'])) {
            return "{$tie['tied']} applicants tie at {$tie['score']} and have the same match score too, and only {$tie['slots']} place(s) are left. "
                . 'Decide them yourself, or change the tie-breaker to let all tied applicants through.';
        }

        return "{$tie['tied']} applicants tie at {$tie['score']} and only {$tie['slots']} place(s) are left, so the round cannot choose between them. "
            . 'Open the round setup and pick a tie-breaker (let all tied applicants through, or rank them by match score), or decide them yourself.';
    }

    /** The round's rule in plain words, for the owner to read before finalizing. */
    private function ruleText(ProgramRound $round, bool $isFinal): string
    {
        $where = $isFinal ? 'are awarded' : 'move to the next round';

        return match ($round->advancement_mode) {
            'score_threshold' => 'Applicants with an average of ' . ($round->score_threshold ?? 0) . ' or more ' . $where
                . ($round->max_advancing ? ", up to {$round->max_advancing}, highest scores first" : '') . '. Everyone else is not selected.',
            'fixed_quota' => 'The top ' . ($round->max_advancing ?: 10) . ' applicants by average score ' . $where . '. Everyone else is not selected.',
            default => 'You decide each application yourself. Finalizing closes the round once every application has been accepted or rejected.',
        };
    }

    /**
     * This round's history rows by application, with what each applicant's outcome really was. A row still
     * "in progress" for an applicant who has moved on is an advance that was never closed in the history, so it counts
     * as advanced (the same rule the round list and the applications stats use), instead of showing 0 advanced.
     */
    private function roundOutcomes(ProgramRound $round)
    {
        $history = ApplicationRoundHistory::where('round_id', $round->id)->get()->keyBy('application_id');
        $currentRoundIds = ProgramApplication::whereIn('id', $history->keys())->pluck('current_round_id', 'id');

        return $history->each(function ($row) use ($currentRoundIds, $round) {
            if ($row->outcome === 'in_progress' && (int) ($currentRoundIds[$row->application_id] ?? $round->id) !== (int) $round->id) {
                $row->outcome = 'advanced';
            }
        });
    }

    /**
     * What finalizing would do, without doing it.
     * GET /api/v1/program/rounds/{round}/finalize-preview
     */
    public function finalizePreview(ProgramRound $round)
    {
        if (!\App\Service\Program\ProgramAccess::owns($round->program)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $isFinal = $this->isFinalRound($round);
        $manual = ($round->advancement_mode ?? 'manual') === 'manual';
        $blockers = [];
        // Things the owner should know before finalizing, that do not stop it
        $warnings = [];

        if ($round->status === 'finalized') {
            $blockers[] = 'This round is already finalized.';
        } elseif ($round->status === 'draft') {
            $blockers[] = 'This round is still a draft. Publish it before it can be finalized.';
        }

        $reviewPeriodEnd = $round->review_period_end ?? $round->close_date;
        if (!$reviewPeriodEnd || now()->startOfDay()->lte($reviewPeriodEnd->copy()->startOfDay())) {
            $blockers[] = $reviewPeriodEnd
                ? 'This round can only be finalized after the review period ends on ' . $reviewPeriodEnd->format('j M Y') . '.'
                : 'Set a review period end date before finalizing this round.';
        }

        if (!$isFinal && !$this->nextRoundExists($round)) {
            $blockers[] = 'Create round ' . ($round->round_number + 1) . ' first, so the applicants who advance have somewhere to go.';
        }

        $apps = ProgramApplication::where('current_round_id', $round->id)->get();
        // The score shown is this round's: once someone moves on, their running average is cleared for the next round
        $person = function ($a) {
            $score = $a->round_score ?? $a->average_score;
            return ['id' => $a->id, 'name' => $a->startup_name, 'score' => $score !== null ? round((float) $score, 1) : null];
        };

        $advanced = []; $notSelected = []; $undecided = []; $tie = null;

        if ($manual) {
            $undecided = $apps->whereIn('round_status', ['submitted', 'assigned', 'under_review', 'scored', 'draft'])->values()->all();

            // Accepting an applicant moves them to the next round straight away, so who was accepted or rejected is
            // read from this round's own record, not from where the applicants are now
            $history = $this->roundOutcomes($round);
            $decided = ProgramApplication::whereIn('id', $history->filter(fn ($h) => in_array($h->outcome, ['advanced', 'awarded', 'not_selected'], true))->keys())->get()
                ->each(fn ($a) => $a->round_score = $history[$a->id]->average_score);

            $advanced = $decided->filter(fn ($a) => in_array($history[$a->id]->outcome, ['advanced', 'awarded'], true))->values()->all();
            $notSelected = $decided->filter(fn ($a) => $history[$a->id]->outcome === 'not_selected')->values()->all();

            if ($undecided) {
                $count = count($undecided);
                $blockers[] = $count === 1
                    ? '1 application still needs a decision. Accept or reject it first.'
                    : "{$count} applications still need a decision. Accept or reject each one first.";
            }
        } else {
            $failedKnockout = $apps->where('knockout_status', 'failed')->values();
            // An applicant who failed a knockout is listed once, as a failed knockout, not again as unscored
            $unscored = $apps->filter(fn ($a) => $a->knockout_status !== 'failed'
                && (in_array($a->round_status, ['draft', 'submitted', 'assigned', 'under_review'], true) || $a->round_status === null))->values();

            $scored = $apps->where('round_status', 'scored')->where('knockout_status', '!=', 'failed')->values();
            $selection = $this->selectByRule($round, $scored);
            $advanced = $selection['advanced'];
            $notSelected = array_merge($unscored->all(), $failedKnockout->all(), $selection['not_selected']);
            $tie = $selection['tie'];

            if ($tie && empty($tie['resolved'])) {
                $blockers[] = $this->tieMessage($tie);
            }

            // DECISION-1 (owner, 27 Nov: warn only): say who would be turned down without a score, but do not block
            if ($message = $this->unscoredBlocker($round, $unscored->count())) {
                $warnings[] = $message;
            }
        }

        $currency = $round->program->currency ?: config('app.currency', 'KES');
        $orders = ReviewerOrder::with(['reviewer:id,first_name,last_name,lipr_wallet', 'roundReviewer'])
            ->withCount('applicationAssignments')
            ->where('round_id', $round->id)
            ->where('order_type', 'round_review')
            ->where('acceptance_status', 'accepted')
            ->get();

        $reviewerPay = $orders->map(function ($order) use ($round) {
            $assignment = $order->roundReviewer;
            $feeType = $assignment?->fee_type ?? $order->fee_type ?? 'per_application';
            $assigned = (int) $order->application_assignments_count;
            $scored = \App\Models\Programs\Rounds\ApplicationScore::where('round_id', $round->id)->where('reviewer_id', $order->reviewer_id)->count();
            $completed = $order->applicationAssignments()->where('status', 'completed')->count();
            $minimum = $order->minimumPaidApplications();
            $amount = (float) $order->fee_amount;

            if ($order->payment_status === 'completed') {
                $state = 'paid';
            } elseif ($amount <= 0) {
                $state = 'no_fee';
            } elseif ($order->work_status === 'approved') {
                $state = 'ready';
            } elseif ($minimum > 0 && $completed >= $minimum) {
                $state = 'awaiting_approval';
            } elseif ($round->status === 'finalized' || now()->startOfDay()->gt(($round->review_period_end ?? $round->close_date)?->copy()->startOfDay())) {
                $state = 'below_cap';
            } else {
                $state = 'waiting';
            }

            return [
                // Which order this row is, so the finalize page can open it and approve or send it back
                'order_id' => $order->id,
                'reviewer_id' => $order->reviewer_id,
                'work_status' => $order->work_status,
                'payment_status' => $order->payment_status,
                'name' => trim(($order->reviewer?->first_name ?? '') . ' ' . ($order->reviewer?->last_name ?? '')),
                'fee_type' => $feeType,
                // internal = one of the organisation's own team; external = an invited Business Coach or service provider
                'reviewer_type' => $assignment?->reviewer_type,
                'rate' => (float) ($assignment?->reviewer_fee ?? 0),
                'assigned' => $assigned,
                'scored' => $scored,
                'minimum_apps_to_get_paid' => $minimum,
                'amount' => $amount,
                'state' => $state,
                // Reviewers are paid into their own LIPR wallet, so one without it cannot be paid
                'has_wallet' => filled($order->reviewer?->lipr_wallet),
            ];
        })->values();

        $payNow = (float) $reviewerPay->where('state', 'ready')->sum('amount');
        $walletBalance = (float) ($round->program->wallet?->balance ?? 0);

        return response()->json([
            'data' => [
                'reviewer_pay' => [
                    'currency' => $currency,
                    'reviewers' => $reviewerPay,
                    'pay_now' => $payNow,
                    'wallet_balance' => $walletBalance,
                    'shortfall' => max(0, $payNow - $walletBalance),
                ],
                'mode' => $round->advancement_mode ?? 'manual',
                'rubric_mode' => $round->rubric_mode,
                'rule' => $this->ruleText($round, $isFinal),
                'is_final_round' => $isFinal,
                'destination' => $isFinal ? 'awarded' : 'round ' . ($round->round_number + 1),
                'blockers' => $blockers,
                'warnings' => $warnings,
                'can_finalize' => empty($blockers),
                'advanced' => array_map($person, $advanced),
                'not_selected' => array_map($person, $notSelected),
                'undecided' => array_map($person, $undecided),
                'tie' => $tie,
            ],
        ]);
    }

    /**
     * Manually advance specific application
     * POST /api/v1/program/applications/{application}/advance
     */
    public function advanceManual(Request $request, ProgramApplication $application)
    {
        $userId = auth()->id();

        if (!\App\Service\Program\ProgramAccess::owns($application->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $round = $application->currentRound;

        if (!$round || $round->advancement_mode !== 'manual') {
            return response()->json([
                'error' => 'Round does not allow manual advancement'
            ], 422);
        }

        if ($round->status !== 'published') {
            return response()->json([
                'error' => 'Round is not published. Current status: ' . $round->status
            ], 422);
        }

        // From round 2 on, "draft" means the applicant has not submitted what the round asks for. In round 1 it is just
        // the status an application starts with, so it is allowed there.
        if ($application->round_status === 'draft' && (int) $round->round_number > 1) {
            $message = 'This applicant has not submitted what ' . $round->round_name . ' requires yet, so they cannot be advanced. '
                . 'Wait for their submission, or reject them if they will not submit.';
            return response()->json(['message' => $message, 'error' => $message], 422);
        }

        $advanceable = ['draft', 'submitted', 'assigned', 'under_review', 'scored'];
        if (!in_array($application->round_status, $advanceable, true)) {
            $message = 'This application can no longer be advanced from this round. Its status is: ' . str_replace('_', ' ', (string) $application->round_status) . '.';
            return response()->json(['message' => $message, 'error' => $message], 422);
        }

        DB::beginTransaction();
        try {
            $validated = $request->validate([
                'notes' => 'nullable|string',
            ]);

            $program        = $application->program;
            $isFinalRound = $this->isFinalRound($round);

            $nextRound = null;

            // Fix pending status
            if ($application->status === 'pending') {
                $application->status = 'approved';
            }

            if ($isFinalRound) {
                $awardedCount = ProgramApplication::where('program_id', $program->id)
                    ->whereIn('status', ['awarded', 'in_monitoring', 'completed'])->count();

                $maxAwardees = $program->max_awardees ?? floor($program->total_program_amount / $program->funding_per_business);

                if ($awardedCount >= $maxAwardees) {
                    DB::rollBack();
                    return response()->json([
                        'error' => "Cannot advance. Maximum of {$maxAwardees} businesses can be funded ({$awardedCount} already awarded)."
                    ], 422);
                }

                $application->status         = 'awarded';
                $application->awarded_amount = $application->program_milestones()->sum('amount');
                $application->round_status   = 'advanced';



                // The round stays open: the owner closes it with Finalize, which also starts reviewer payments
                $awardedCount++;

                // Round history for final round
                $totalApplicants = $round->applications()->count();
                $this->roundHistory->update($application, 'awarded', $validated['notes'] ?? 'Manually awarded');

            } else {
                $nextRound = ProgramRound::where('program_id', $round->program_id)
                    ->where('round_number', $round->round_number + 1)
                    ->first();

                if (!$nextRound) {
                    DB::rollBack();
                    return response()->json(['error' => 'Next round not found'], 422);
                }


                // Round history
                $totalApplicants = $round->applications()->count();
                $this->roundHistory->closeAndCreate(
                    $application, $nextRound, $totalApplicants, 'in_progress'
                );

                $application->current_round_id       = $nextRound->id;
                $application->round_status           = 'draft';
                $application->average_score          = null;
                $application->is_eligible_to_advance = false;
                $application->knockout_status        = 'pending';
                // The new round starts with nobody assigned: last round's reviewer does not carry over
                $application->assigned_reviewer_id   = null;

                // The round stays open: the owner closes it with Finalize, which also starts reviewer payments
            }

            $application->save();
            DB::commit();

            // Notifications
            if ($isFinalRound) {
                $this->programNotification->send('application.awarded', [$application->user], [
                    'program_title'    => $program->program_title,
                    'amount'         => $application->awarded_amount,
                    'application_id' => $application->id,
                    'recipientName' => $application->user->first_name,
                ]);

                // to program owner
                $this->programNotification->send('program.awarded', \App\Service\Program\ProgramTeam::members($application->program)->all(), [
                    'program_title' => $application->program->program_title,
                    'awarded_count' => $awardedCount,
                    'total_amount'  => $awardedCount * $application->program->funding_per_business,
                    'program_id'    => $application->program->id,
                    'application_id' => $application->id,
                    'recipientName' => $application->user->first_name,
                ]);

            } else {
                $this->programNotification->send('round.advanced', [$application->user], [
                    'program_title'    => $program->program_title,
                    'round_name'     => $nextRound->round_name,
                    'application_id' => $application->id,
                    'recipientName' => $application->user->first_name,
                ]);
            }

            return response()->json([
                'message' => 'Application advanced successfully',
                'data'    => $application
            ]);

        } catch (ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Validation failed.', 'errors'  => $e->errors(),
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    public function rejectManual(Request $request, ProgramApplication $application)
    {
        $userId = auth()->id();

        if (!\App\Service\Program\ProgramAccess::owns($application->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $round = $application->currentRound;

        if (!$round || $round->advancement_mode !== 'manual') {
            return response()->json([
                'error' => 'Round does not allow manual rejection'
            ], 422);
        }

        if (!in_array($application->round_status, ['submitted', 'assigned', 'under_review', 'scored', 'draft'], true)) {
            $message = 'This application can no longer be rejected in this round. Its status is: ' . str_replace('_', ' ', (string) $application->round_status) . '.';
            return response()->json(['message' => $message, 'error' => $message], 422);
        }

        DB::beginTransaction();
        try {
            $validated = $request->validate([
                'notes' => 'nullable|string',
            ]);

            $application->round_status = 'not_selected';
            // ISSUE-29: someone turned down in a later round is no longer "approved" (from advancing earlier)
            $application->status = 'rejected';
            $this->roundHistory->update(
                $application, 'not_selected', $validated['notes'] ?? 'Manually rejected'
            );

            // The round stays open: the owner closes it with Finalize, which also starts reviewer payments

            $application->save();

            DB::commit();

            $this->programNotification->send('round.not_selected', [$application->user], [
                'program_title' => $round->program->program_title,
                'round_name'  => $round->round_name,
                'program_id'  => $round->program->id,
                'recipientName' => $application->user->first_name,
            ]);

            return response()->json(['message' => 'Application rejected successfully']);

        } catch (ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Validation failed.',
                'errors'  => $e->errors(),
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }


    // submit application to current round
    public function submitRound(Request $request, $applicationId)
    {
        $roundHelper = new RoundHelperService();
        $userId = auth()->id();

        // ✅ Request structure validation (frontend guidance)
        $request->validate([
            'round_answers' => 'nullable|array',
            'round_answers.*.question_id' => 'required_with:round_answers|integer|exists:round_custom_questions,id',
            'round_answers.*.response' => 'nullable|string|max:1000',

            'round_documents' => 'nullable|array',
            'round_documents.*.document_type' => 'required_with:round_documents|string|max:100',
            'round_documents.*.file' => 'required_with:round_documents|file|max:20480',
        ]);

        DB::beginTransaction();

        try {
            $application = ProgramApplication::with('currentRound')->findOrFail($applicationId);

            if ($application->user_id !== $userId) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }

            if (in_array($application->round_status, ['submitted', 'not_selected'])) {
                return response()->json(['error' => 'Round cannot be submitted in current state'], 422);
            }

            // A round that has not opened can only be read
            if ($application->currentRound && ($reason = $application->currentRound->notOpenReason())) {
                return response()->json(['message' => $reason, 'error' => $reason], 422);
            }
            // ...and one past its closing time (date and time) takes nothing more
            if ($application->currentRound && ($reason = $application->currentRound->closedReason())) {
                return response()->json(['message' => $reason, 'error' => $reason, 'code' => 'round_closed'], 422);
            }

            if (!$application->currentRound || $application->currentRound->status !== 'published') {
                return response()->json(['message' => 'This round is not open for submissions.', 'error' => 'Round is not open for submissions'], 400);
            }

            // ✅ SINGLE SERVICE handles everything
            $result = $roundHelper->handleRoundSubmission($request, $application);

            // If validation fails
            if (!empty($result['errors'])) {
                return response()->json([
                    'error' => 'Round submission incomplete',
                    'validation_errors' => $result['errors'],
                    'summary' => [
                        'total_errors' => count($result['errors']),
                    ]], 422);
            }

            // The round's own record (application_round_history.submitted_at, set just below) is what says when it was
            // handed in. The application row only keeps a copy where that column exists, so a schema without it
            // does not make every submission fail.
            $application->update(array_filter([
                'round_status' => 'submitted',
                'submitted_at' => \Illuminate\Support\Facades\Schema::hasColumn($application->getTable(), 'submitted_at') ? now() : null,
            ], fn ($value) => $value !== null));

            // Update submitted_at in round history (don't change outcome)
            ApplicationRoundHistory::where('application_id', $application->id)
                ->where('round_id', $application->current_round_id)
                ->update(['submitted_at' => now()]);

            DB::commit();

            // AI-assisted / AI-only rounds: queue the review (a no-op for manual rounds)
            \App\Service\AiReview\AiReviewDispatcher::safely($application, false, $request->user()?->id);

            // Thank the applicant, from the organization (best effort: never fails the submission)
            try {
                $program = $application->program;
                $round = $application->currentRound;
                $this->programNotification->send('application.received', [auth()->user()], [
                    'program_id' => $application->program_id,
                    'program_title' => $program?->program_title,
                    'application_id' => $application->id,
                    'business_name' => $application->startup_name,
                    'round_name' => $round?->round_name,
                    'round_submission' => true,
                    'organization_name' => $program?->owner?->display_name,
                    'announcement_date' => $round?->announcement_date?->format('j F Y'),
                    'submitted_at' => now()->format('j M Y, H:i'),
                    'recipientName' => auth()->user()->first_name ?: auth()->user()->display_name,
                ]);
            } catch (\Throwable $e) {
                ErrorLogService::report($e, ['application_id' => $application->id]);
            }

            return response()->json([
                'message' => 'Application submitted successfully',
                'data' => [
                    'application_id' => $application->id,
                    'round_id' => $application->current_round_id,
                    'round_name' => $application->currentRound->round_name,
                    'status' => 'submitted',
                ]
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'Application not found'], 404);

        } catch (\Exception $e) {
            DB::rollBack(); ErrorLogService::report($e);

            return response()->json([
                'message' => 'Something went wrong while submitting round',
            ], 500);
        }
    }

}
