<?php

namespace App\Service\TestMode;

use App\Models\ApplicationRoundHistory;
use App\Models\Auth\User;
use App\Models\Misc\Setting;
use App\Models\Organizations\Organization;
use App\Models\Programs\Ai\ApplicationAiFinding;
use App\Models\Programs\Ai\ApplicationAiReview;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\ProgramWallet;
use App\Models\Programs\Rounds\ApplicationRoundResponse;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundCustomQuestion;
use App\Models\Programs\Rounds\RoundRequiredDocument;
use App\Models\TestMode\TestModeApplication;
use App\Service\AiReview\AiReviewDispatcher;
use App\Service\AiReview\LlmException;
use App\Service\AiReview\LlmRequest;
use App\Service\AiReview\PrivacyGate;
use App\Service\AiReview\ProviderRouter;
use App\Service\Misc\AutomatedAccounts;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Test Mode: "Simulate AI review". Measures what the AI review of N applications really costs.
 *
 * A run is a new hidden program (draft, never listed to applicants) with one AI-only round, set up as a program owner
 * would set it up: ten questions (seven required) and five required documents. Its applications are made up
 * (SimulationContent): each answers 7 to 10 questions and sends 4 or 5 medium documents (3-5 page PDFs, the CV as a
 * Word file), stored like real uploads. Every application then goes through the real AI review exactly as a submitted
 * one in an AI-only round: queued, extracted, analysed by the AI provider (real tokens, real cost) and scored.
 *
 * All applications of a run belong to one applicant account (ai-review-simulation@simulation.invalid: nothing is ever
 * sent to it, and nobody can sign in with it). They carry the test-data note, so no AI credits of the organization are
 * used and the usage is recorded as internal test usage. The run uses only the main AI provider (no backup), so its
 * cost is that provider's; see the run's status for tokens, cost, the average per application and 100/200/500 projections.
 *
 * Runs are kept in the settings table ('ai_review_simulation:{program id}'); applications in test_mode_applications
 * (profile 'simulation'), so Admin > Test Mode lists their cost too. No migration is needed.
 */
class AiReviewSimulation
{
    public const NOTE = AutomatedAccounts::GENERATED_TEST_APPLICATION_NOTE.' AI review simulation';
    public const KEY_PREFIX = 'ai_review_simulation:';
    public const APPLICANT_EMAIL = 'ai-review-simulation@simulation.invalid';
    public const PROFILE = 'simulation';
    public const PROJECTIONS = [100, 200, 500, 1000];

    /** Pages per document of a simulated application: [min, max] */
    private const PAGES = ['Business plan' => [4, 5], 'Founder CV' => [2, 3], 'Founder bio' => [2, 3], 'Financial statements' => [3, 4], 'Impact report' => [3, 4]];

    /** Tokens of one application when no run has finished yet (about 11,000 in and 2,000 out, the measured range). */
    private const DEFAULT_TOKENS = ['input' => 11000, 'output' => 2000];

    public function __construct(private User $actor)
    {
    }

    public static function max(): int
    {
        return max(1, (int) config('test_mode.max_simulation_applications', 500));
    }

    public static function chunk(): int
    {
        return max(1, min(25, (int) config('test_mode.simulation_chunk', 10)));
    }

    /** An application made by a simulation run (always reviewed by the AI, whatever AutomatedAccounts::$reviewWithAi says). */
    public static function isSimulated(ProgramApplication $application): bool
    {
        return str_starts_with((string) $application->reviewer_notes, self::NOTE);
    }

    /** The provider a simulation program's reviews are held to, or null for any other program. */
    public static function providerFor(Program|int $program): ?string
    {
        $run = self::find((int) ($program instanceof Program ? $program->id : $program));

        return $run ? (string) $run['provider'] : null;
    }

    /** @return ?array the run of a simulation program */
    public static function find(int $programId): ?array
    {
        try {
            $value = Setting::where('key', self::KEY_PREFIX.$programId)->value('value');
        } catch (\Throwable) {
            return null; // no settings table (a database not migrated yet): no simulation either
        }
        $run = is_string($value) ? json_decode($value, true) : null;

        return is_array($run) ? $run : null;
    }

    /** The actor's organization (owner or member), or null for a program owner without one. */
    public function organizationId(): ?int
    {
        $id = $this->actor->organization_id ?: Organization::where('owner_user_id', $this->actor->id)->value('id');

        return $id ? (int) $id : null;
    }

    /** Runs of the actor's organization (or their own runs without one), newest first. */
    public function runs(int $limit = 20): array
    {
        $org = $this->organizationId();

        return Setting::where('key', 'like', self::KEY_PREFIX.'%')->orderByDesc('id')->limit(200)->pluck('value')
            ->map(fn ($v) => json_decode((string) $v, true))
            ->filter(fn ($run) => is_array($run) && ($org ? (int) ($run['organization_id'] ?? 0) === $org : (int) ($run['user_id'] ?? 0) === (int) $this->actor->id))
            ->filter(fn ($run) => Program::whereKey($run['program_id'])->exists())
            ->take($limit)->map(fn ($run) => $this->status($run))->values()->all();
    }

    /** Whether the actor may see and continue this run (their organization's, or their own). */
    public function canSee(array $run): bool
    {
        $org = $this->organizationId();

        return $org ? (int) ($run['organization_id'] ?? 0) === $org : (int) ($run['user_id'] ?? 0) === (int) $this->actor->id;
    }

    /**
     * Why a run cannot start now (null = it can): the AI must be on, the main provider set up and allowed for this
     * organization's data, and not a demo account.
     */
    public function refusal(): ?string
    {
        if (! config('ai_review.enabled') || config('ai_review.external_calls_disabled')) {
            return 'AI review is switched off on this server, so nothing would be reviewed.';
        }
        $provider = (string) config('ai_review.default_provider');
        $gate = app(PrivacyGate::class);
        if (! $gate->configured($provider)) {
            return "The main AI provider ({$provider}) has no API key on this server. Add it to the server's .env first.";
        }
        $org = $this->organizationId() ? Organization::find($this->organizationId()) : null;
        if ($org && $org->is_trial) {
            return 'AI review does not run in a demo account.';
        }
        if (! $gate->satisfied($provider, $org)) {
            return 'Your organization has not yet confirmed that applicant data may be sent to the AI provider. Confirm it in a round\'s AI review panel first.';
        }

        return null;
    }

    /**
     * One tiny call to the main provider just before a run starts (a few dozen tokens), so no run is made only to wait
     * on an account with no balance or a key the provider refuses. Null = it can start. A rate limit or a slow moment
     * does not stop a run: its reviews wait and continue on their own.
     */
    public function preflight(): ?string
    {
        $provider = (string) config('ai_review.default_provider');
        try {
            app(ProviderRouter::class)->make($provider)
                ->complete(new LlmRequest([['role' => 'user', 'content' => 'Reply with the JSON {"ok":true}']], ['type' => 'object'], 400));
        } catch (LlmException $e) {
            return match ($e->kind) {
                LlmException::PAYMENT_REQUIRED => "The main AI provider ({$provider}) has no balance left. Top up the account, then start the simulation.",
                LlmException::AUTH_ERROR => "The main AI provider ({$provider}) refused the API key. Check the key in the server's .env.",
                LlmException::MODEL_NOT_FOUND => "The main AI provider ({$provider}) does not offer the model set for it. Check the model in the server's .env.",
                default => null,
            };
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /** What a run of `$count` applications is expected to cost, from earlier runs (or the usual size when there is none). */
    public function estimate(int $count): array
    {
        $provider = (string) config('ai_review.default_provider');
        $model = (string) config("ai_review.providers.{$provider}.model");
        $measured = $this->measuredPerApplication($provider);
        $tokens = $measured ?? ['input' => self::DEFAULT_TOKENS['input'], 'output' => self::DEFAULT_TOKENS['output'], 'cost' => null];
        $perApp = $tokens['cost'] ?? $this->price($provider, $model, $tokens['input'], $tokens['output']);

        return [
            'applications' => $count,
            'provider' => $provider,
            'model' => $model,
            'based_on' => $measured ? 'earlier_runs' : 'typical_size',
            'tokens_per_application' => ['input' => (int) round($tokens['input']), 'output' => (int) round($tokens['output'])],
            'cost_per_application_usd' => $perApp,
            'cost_usd' => $perApp === null ? null : round($perApp * $count, 4),
        ];
    }

    /** Starts a run: a hidden program with an AI-only round. The applications are added by addApplications(). */
    public function start(int $count): array
    {
        $count = max(1, min(self::max(), $count));
        $provider = (string) config('ai_review.default_provider');
        $orgId = $this->organizationId();

        $run = DB::transaction(function () use ($count, $provider, $orgId) {
            $program = Program::create([
                'user_id' => $this->actor->id,
                'organization_id' => $orgId,
                'program_title' => "AI review simulation: {$count} applications (".now()->format('j M Y H:i').')',
                'program_description' => 'Test Mode: made-up applications, each one really reviewed and scored by the AI (real cost). '
                    .'Applicants never see this program.',
                'total_program_amount' => 50000000,
                'available_amount' => 50000000,
                'funding_per_business' => 1000000,
                'max_awardees' => 50,
                'program_type' => 'single_round',
                'total_rounds' => 1,
                'application_start_date' => now()->toDateString(),
                'application_deadline' => now()->addDays(30)->toDateString(),
                'require_kyc_verification_to_apply' => false,
                'use_match_score' => false,
                'status' => 'draft',
                'visible' => false,
                'currency' => 'KES',
            ]);
            ProgramWallet::create([
                'program_id' => $program->id, 'total_deposited' => 0, 'total_disbursed' => 0, 'total_reserved' => 0,
                'balance' => 0, 'status' => 'inactive', 'currency' => 'KES',
            ]);
            // As an owner sets up an AI-only round: AI-only confirmed, owner only, weighted rubric, every step confirmed
            $round = ProgramRound::create([
                'program_id' => $program->id,
                'round_number' => 1,
                'round_name' => 'Applications (AI-only review)',
                'open_date' => now()->toDateString(),
                'close_date' => now()->addDays(30)->toDateString(),
                'status' => 'published',
                'review_method' => 'ai_only',
                'assignment_type' => 'owner_only',
                'ai_only_acknowledged_at' => now(),
                'ai_only_acknowledged_by' => $this->actor->id,
                'assignment_method' => 'manual',
                'min_reviewers_required' => 1,
                'advancement_mode' => 'manual',
                'rubric_mode' => 'weighted',
                'scoring_criteria' => [
                    ['name' => 'Business viability', 'description' => 'Is there a real market, and does the business earn from it?', 'weight' => 25, 'scoreRange' => '0-10'],
                    ['name' => 'Market opportunity', 'description' => 'How large and reachable is the market, and how strong is the competition?', 'weight' => 20, 'scoreRange' => '0-10'],
                    ['name' => 'Team and operations', 'description' => 'Can this team run and grow the business?', 'weight' => 20, 'scoreRange' => '0-10'],
                    ['name' => 'Financial health and use of funds', 'description' => 'Are the accounts sound and the funding plan clear and realistic?', 'weight' => 20, 'scoreRange' => '0-10'],
                    ['name' => 'Impact', 'description' => 'Jobs, income and community benefit the business brings.', 'weight' => 15, 'scoreRange' => '0-10'],
                ],
                'required_documents' => SimulationContent::DOCUMENTS,
                'ai_review_config' => ['dimensions' => ApplicationAiFinding::DIMENSIONS],
                'confirmed_steps' => \App\Service\Program\RoundConfiguration::CONFIRMABLE_STEPS,
            ]);
            foreach (SimulationContent::QUESTIONS as $i => [$text, $type, $required]) {
                RoundCustomQuestion::create([
                    'round_id' => $round->id, 'question_text' => $text, 'question_type' => $type,
                    'is_required' => $required, 'display_order' => $i + 1,
                ]);
            }

            $run = [
                'program_id' => $program->id, 'round_id' => $round->id, 'organization_id' => $orgId, 'user_id' => $this->actor->id,
                'count' => $count, 'provider' => $provider, 'model' => (string) config("ai_review.providers.{$provider}.model"),
                'batch' => (string) Str::uuid(), 'started_at' => now()->toIso8601String(), 'created_at' => null,
            ];
            Setting::create(['key' => self::KEY_PREFIX.$program->id, 'value' => json_encode($run)]);

            return $run;
        });
        return $run;
    }

    /**
     * Adds up to `$max` more applications to the run (never past its count) and sends each to the AI review.
     *
     * @return array{made:int, errors:string[]}
     */
    public function addApplications(array $run, int $max): array
    {
        $out = ['made' => 0, 'errors' => []];
        $program = Program::find($run['program_id']);
        $round = ProgramRound::find($run['round_id']);
        if (! $program || ! $round) {
            $out['errors'][] = 'This simulation no longer exists.';

            return $out;
        }

        // One request at a time per run, so two clicks never make more than the run's count
        $lock = cache()->lock('ai-review-simulation:'.$program->id, 300);
        if (! $lock->get()) {
            $out['errors'][] = 'Applications are already being added to this simulation. Wait a moment.';

            return $out;
        }
        try {
            $left = (int) $run['count'] - ProgramApplication::where('program_id', $program->id)->count();
            $todo = max(0, min($max, $left));
            $applicant = $this->applicant();
            $questions = RoundCustomQuestion::where('round_id', $round->id)->orderBy('display_order')->get()->values();

            for ($i = 0; $i < $todo; $i++) {
                try {
                    $application = $this->makeApplication($program, $round, $applicant, $questions, $run);
                    $out['made']++;
                    // The same call a real submission makes: queued for the AI review (a worker, or a background process)
                    AiReviewDispatcher::safely($application, false, $this->actor->id);
                } catch (\Throwable $e) {
                    \App\Service\Misc\ErrorLogService::report($e, ['program_id' => $program->id, 'ai_review_simulation' => true]);
                    $out['errors'][] = 'An application could not be made: '.$e->getMessage();
                    break;
                }
            }
            if (ProgramApplication::where('program_id', $program->id)->count() >= (int) $run['count'] && empty($run['created_at'])) {
                $run['created_at'] = now()->toIso8601String();
                Setting::where('key', self::KEY_PREFIX.$program->id)->update(['value' => json_encode($run)]);
            }
        } finally {
            $lock->release();
        }

        return $out;
    }

    /** Where the run is: applications made, reviews by status, tokens and cost so far, per application and projected. */
    public function status(array $run): array
    {
        $roundId = (int) $run['round_id'];
        $programId = (int) $run['program_id'];
        $made = ProgramApplication::where('program_id', $programId)->count();
        $statuses = ApplicationAiReview::where('round_id', $roundId)->where('status', '!=', ApplicationAiReview::STATUS_STALE)
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn ($v) => (int) $v)->all();
        $done = $statuses[ApplicationAiReview::STATUS_READY] ?? 0;
        $finished = $done + ($statuses[ApplicationAiReview::STATUS_FAILED] ?? 0) + ($statuses[ApplicationAiReview::STATUS_NEEDS_ATTENTION] ?? 0);
        $scored = DB::table('application_scores')->where('round_id', $roundId)->where('source', 'ai')->count();

        $calls = DB::table('ai_usage_logs')->where('round_id', $roundId)
            ->selectRaw("provider, model, count(*) as calls, sum(case when status in ('failed', 'error') then 1 else 0 end) as failed,
                sum(coalesce(input_tokens, 0)) as input_tokens, sum(coalesce(cached_tokens, 0)) as cached_tokens,
                sum(coalesce(output_tokens, 0)) as output_tokens, sum(coalesce(reasoning_tokens, 0)) as reasoning_tokens,
                sum(coalesce(total_cost, 0)) as cost, min(created_at) as first_at, max(created_at) as last_at")
            ->groupBy('provider', 'model')->get();
        $providerCost = DB::table('ai_usage_logs')->where('round_id', $roundId)->whereNotNull('metadata')->pluck('metadata')
            ->map(fn ($m) => (float) (json_decode((string) $m, true)['provider_estimated_cost'] ?? 0))->sum();

        $input = (int) $calls->sum('input_tokens');
        $output = (int) $calls->sum('output_tokens');
        $cost = round((float) $calls->sum('cost'), 6);
        $reviewed = DB::table('ai_usage_logs')->where('round_id', $roundId)->whereNotIn('status', ['failed', 'error'])->distinct()->count('application_id');
        $perApp = $reviewed > 0 ? $cost / $reviewed : null;
        $firstAt = $calls->min('first_at');
        $lastAt = $calls->max('last_at');
        $minutes = $firstAt && $lastAt ? abs(\Carbon\Carbon::parse($lastAt)->diffInSeconds(\Carbon\Carbon::parse($firstAt))) / 60 : null;
        $pace = $minutes && $reviewed > 1 ? $reviewed / max($minutes, 0.01) : null; // reviews per minute
        $left = max(0, (int) $run['count'] - $finished);
        $last = ApplicationAiReview::where('round_id', $roundId)->whereNotNull('error')->latest('updated_at')->value('error');

        return [
            'program_id' => $programId,
            'round_id' => $roundId,
            'program_title' => (string) Program::whereKey($programId)->value('program_title'),
            'count' => (int) $run['count'],
            'provider' => (string) $run['provider'],
            'model' => (string) ($run['model'] ?? ''),
            'started_at' => $run['started_at'] ?? null,
            'applications_created' => $made,
            'creating' => $made < (int) $run['count'],
            'reviews' => [
                'queued' => ($statuses[ApplicationAiReview::STATUS_QUEUED] ?? 0) + ($statuses[ApplicationAiReview::STATUS_PAUSED_CREDITS] ?? 0),
                'running' => ($statuses[ApplicationAiReview::STATUS_EXTRACTING] ?? 0) + ($statuses[ApplicationAiReview::STATUS_ANALYZING] ?? 0),
                'done' => $done,
                'needs_attention' => $statuses[ApplicationAiReview::STATUS_NEEDS_ATTENTION] ?? 0,
                'failed' => $statuses[ApplicationAiReview::STATUS_FAILED] ?? 0,
                'scored' => $scored,
            ],
            'finished' => $made >= (int) $run['count'] && $finished >= (int) $run['count'],
            'usage' => [
                'calls' => (int) $calls->sum('calls'),
                'failed_calls' => (int) $calls->sum('failed'),
                'input_tokens' => $input,
                'cached_tokens' => (int) $calls->sum('cached_tokens'),
                'output_tokens' => $output,
                'reasoning_tokens' => (int) $calls->sum('reasoning_tokens'),
                'cost_usd' => $cost,
                // The provider's own figure where it reports one (DeepInfra's usage.estimated_cost)
                'provider_cost_usd' => $providerCost > 0 ? round($providerCost, 6) : null,
                'by_provider' => $calls->map(fn ($c) => ['provider' => $c->provider, 'model' => $c->model, 'calls' => (int) $c->calls, 'cost_usd' => round((float) $c->cost, 6)])->values()->all(),
            ],
            'applications_reviewed' => $reviewed,
            'per_application' => $reviewed > 0 ? [
                'input_tokens' => (int) round($input / $reviewed),
                'output_tokens' => (int) round($output / $reviewed),
                'cost_usd' => round($perApp, 6),
            ] : null,
            'projections' => $perApp === null ? null : array_map(fn ($n) => ['applications' => $n, 'cost_usd' => round($perApp * $n, 4)], self::PROJECTIONS),
            'minutes_elapsed' => $minutes === null ? null : round($minutes, 1),
            'reviews_per_minute' => $pace === null ? null : round($pace, 2),
            'minutes_left' => $pace && $left > 0 ? (int) ceil($left / $pace) : null,
            'last_error' => $last,
            'cooldown_seconds' => app(\App\Service\AiReview\RateGovernor::class)->cooldownRemaining((string) $run['provider']),
        ];
    }

    // ── making one application ───────────────────────────────────────────────────

    private function makeApplication(Program $program, ProgramRound $round, User $applicant, Collection $questions, array $run): ProgramApplication
    {
        $business = new TestBusiness((float) $program->funding_per_business, 2);
        $content = new SimulationContent($business);
        $now = now();
        $disk = Storage::disk('s3');
        $stored = [];

        // All of it or nothing: a half-made application would count towards the run without ever being reviewed
        try {
            $application = DB::transaction(function () use ($program, $round, $applicant, $questions, $business, $content, $now, $disk, &$stored, $run) {
                $application = $this->makeSubmission($program, $round, $applicant, $questions, $business, $content, $now);
                $this->attachDocuments($application, $round, $business, $content, $disk, $stored, $run);

                return $application;
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                try {
                    $disk->delete($path);
                } catch (\Throwable) {
                    // A file left behind is harmless: nothing points to it
                }
            }
            throw $e;
        }

        try {
            app(\App\Service\Program\KnockoutEvaluator::class)->evaluate($application->fresh());
        } catch (\Throwable $e) {
            // No knockout question in a simulation round: nothing depends on it
        }

        return $application->fresh();
    }

    /** The application, its round entry and its answers (every required question, each optional one half of the time). */
    private function makeSubmission(Program $program, ProgramRound $round, User $applicant, Collection $questions, TestBusiness $business, SimulationContent $content, CarbonInterface $now): ProgramApplication
    {
        $application = ProgramApplication::create([
            'program_id' => $program->id,
            'program_owner_id' => $program->user_id,
            'user_id' => $applicant->id,
            'email' => $applicant->email,
            'contact_person_email' => $applicant->email,
            'contact_person_name' => $business->founder,
            'startup_name' => $business->name,
            'sector' => $business->sector,
            'headquarters_location' => $business->county.', Kenya',
            'total_amount_requested' => $business->requested,
            'stage' => $business->stage,
            'revenue_last_12_months' => $business->revenue12,
            'team_experience_avg_years' => $business->years,
            'traction_kpis' => $business->traction(),
            'status' => 'pending',
            'round_status' => 'submitted',
            'knockout_status' => 'pending',
            'current_round_id' => $round->id,
            'reviewer_notes' => self::NOTE." (program {$program->id})",
        ]);
        ApplicationRoundHistory::create([
            'application_id' => $application->id, 'round_id' => $round->id, 'round_number' => $round->round_number,
            'entered_at' => $now, 'submitted_at' => $now, 'outcome' => 'in_progress',
        ]);
        // 7 to 10 answers
        foreach ($questions as $index => $question) {
            if (! $question->is_required && random_int(0, 1) === 0) continue;
            ApplicationRoundResponse::create([
                'application_id' => $application->id, 'round_id' => $round->id, 'question_id' => $question->id,
                'response' => $content->answer((int) $index),
            ]);
        }

        return $application;
    }

    /**
     * Four or five documents (every one, or all but one, never the business plan), stored like real uploads, and the
     * application's Test Mode record (files, pages, characters). `$stored` gets each file's path as soon as it is written.
     */
    private function attachDocuments(ProgramApplication $application, ProgramRound $round, TestBusiness $business, SimulationContent $content, $disk, array &$stored, array $run): void
    {
        $types = SimulationContent::DOCUMENTS;
        if (random_int(0, 1) === 0) {
            unset($types[random_int(1, count($types) - 1)]);
        }
        $totals = ['files' => 0, 'pages' => 0, 'chars' => 0];
        foreach ($types as $type) {
            [$min, $maxPages] = self::PAGES[$type] ?? [3, 5];
            $lines = $content->documentLines($type, random_int($min, $maxPages));
            $docx = $type === 'Founder CV' && class_exists(\ZipArchive::class);
            [$bytes, $pages] = $docx ? [self::docx($lines), (int) ceil(count($lines) / 46)] : self::pdf($lines);
            $name = Str::slug($type).'-'.Str::slug($business->name).($docx ? '.docx' : '.pdf');
            $path = "files/roundDocuments/{$application->id}/{$round->id}/".Str::random(8).'-'.$name;
            if (! $disk->put($path, $bytes)) {
                throw new \RuntimeException("The {$type} file could not be stored.");
            }
            $stored[] = $path;
            RoundRequiredDocument::create([
                'application_id' => $application->id, 'round_id' => $round->id, 'document_type' => $type, 'file_path' => $path,
                'original_filename' => $name, 'file_size' => strlen($bytes),
                'mime_type' => $docx ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' : 'application/pdf',
                'verification_status' => 'pending',
            ]);
            $totals['files']++;
            $totals['pages'] += $pages;
            $totals['chars'] += strlen(implode("\n", $lines));
        }

        $answerChars = (int) ApplicationRoundResponse::where('application_id', $application->id)->get(['response'])->sum(fn ($r) => strlen((string) $r->response));
        TestModeApplication::create([
            'application_id' => $application->id, 'user_id' => $application->user_id, 'program_id' => $application->program_id, 'round_id' => $round->id,
            'profile' => self::PROFILE, 'files_count' => $totals['files'], 'pages_count' => $totals['pages'],
            'text_chars' => $totals['chars'] + $answerChars, 'batch' => substr((string) $run['batch'], 0, 40), 'created_by' => $this->actor->id,
        ]);
    }

    /** The one applicant account of every simulated application. Nobody can sign in with it and nothing is sent to it. */
    private function applicant(): User
    {
        $user = User::where('email', self::APPLICANT_EMAIL)->first();
        if ($user) return $user;

        $user = User::create([
            'first_name' => 'Simulated',
            'last_name' => 'Applicant',
            'email' => self::APPLICANT_EMAIL,
            'password' => Hash::make(Str::random(48)),
            'country' => 'KE',
            'user_type_id' => 1,
            'email_verified_at' => now(),
        ]);
        \App\Models\Auth\UserSetting::firstOrCreate(['user_id' => $user->id], ['timezone' => 'Africa/Nairobi']);

        return $user;
    }

    /** @return array{0:string, 1:int} a PDF of the lines (46 a page, wrapped at 92 characters) and its page count */
    private static function pdf(array $lines): array
    {
        $wrapped = [];
        foreach ($lines as $line) {
            foreach (explode("\n", wordwrap((string) $line, 92, "\n", true)) as $w) $wrapped[] = $w;
        }
        $pages = array_chunk($wrapped, 46);

        return [TestDocuments::multiPagePdf($pages), count($pages)];
    }

    /** A Word document (.docx) with one paragraph per line, read by the AI review like an uploaded one. */
    private static function docx(array $lines): string
    {
        $paragraphs = '';
        foreach ($lines as $line) {
            $text = htmlspecialchars((string) $line, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $paragraphs .= '<w:p><w:r><w:t xml:space="preserve">'.$text.'</w:t></w:r></w:p>';
        }
        $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$paragraphs
            .'<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440"/></w:sectPr></w:body></w:document>';

        $file = tempnam(sys_get_temp_dir(), 'simdocx');
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/document.xml', $document);
        $zip->close();
        $bytes = (string) file_get_contents($file);
        @unlink($file);

        return $bytes;
    }

    /** Average tokens and cost of one application in this organization's finished runs on `$provider` (null: none yet). */
    private function measuredPerApplication(string $provider): ?array
    {
        $rounds = collect($this->runsRaw())->where('provider', $provider)->pluck('round_id')->all();
        if (! $rounds) return null;
        $row = DB::table('ai_usage_logs')->whereIn('round_id', $rounds)->where('provider', $provider)->whereNotIn('status', ['failed', 'error'])
            ->selectRaw('count(distinct application_id) as apps, sum(coalesce(input_tokens, 0)) as input_tokens, sum(coalesce(output_tokens, 0)) as output_tokens, sum(coalesce(total_cost, 0)) as cost')
            ->first();
        if (! $row || (int) $row->apps === 0) return null;

        return ['input' => $row->input_tokens / $row->apps, 'output' => $row->output_tokens / $row->apps, 'cost' => round((float) $row->cost / $row->apps, 6)];
    }

    private function runsRaw(): array
    {
        return Setting::where('key', 'like', self::KEY_PREFIX.'%')->pluck('value')
            ->map(fn ($v) => json_decode((string) $v, true))->filter(fn ($run) => is_array($run) && $this->canSee($run))->values()->all();
    }

    /** USD for these tokens at the configured price of the provider's model (null: no price set). */
    private function price(string $provider, string $model, float $input, float $output): ?float
    {
        $priced = app(\App\Service\AiReview\AiPricingService::class)->calculate($provider, $model, ['input_tokens' => (int) round($input), 'output_tokens' => (int) round($output)]);

        return $priced['total_cost'] === null ? null : round((float) $priced['total_cost'], 6);
    }
}
