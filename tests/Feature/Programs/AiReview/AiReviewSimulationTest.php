<?php

use App\Models\Auth\User;
use App\Models\Programs\Ai\ApplicationAiReview;
use App\Models\Programs\Ai\ApplicationDocumentExtraction;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\Rounds\ApplicationRoundResponse;
use App\Models\Programs\Rounds\ApplicationScore;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundCustomQuestion;
use App\Models\Programs\Rounds\RoundRequiredDocument;
use App\Models\TestMode\TestModeApplication;
use App\Service\AiReview\AiReviewDispatcher;
use App\Service\AiReview\LlmException;
use App\Service\AiReview\LlmRequest;
use App\Service\AiReview\LlmResponse;
use App\Service\Misc\AutomatedAccounts;
use App\Service\TestMode\AiReviewSimulation;
use App\Service\TestMode\TestMode;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Programs\AiReview\AiReviewTestCase;
use Tests\Feature\Programs\AiReview\FakeLlmClient;

uses(AiReviewTestCase::class);

/**
 * Test Mode › Simulate AI review: a run makes N made-up applications in a hidden AI-only program (7-10 answers and
 * 4-5 documents each) and every one goes through the real AI review and scoring, so the real cost can be measured.
 */
beforeEach(function () {
    config(['test_mode.allowed' => true, 'test_mode.simulation_chunk' => 3]);
    TestMode::switchTo(true, 'test');
    // The provider answers every review with a full report and reports its tokens, as a real one does
    $this->llm = new class('groq', 'openai/gpt-oss-120b') extends FakeLlmClient {
        public function complete(LlmRequest $request): LlmResponse
        {
            $r = parent::complete($request);

            return new LlmResponse($r->text, $r->json, 9000, 1500, 'stop', 'groq', 'openai/gpt-oss-120b',
                ['prompt_tokens' => 9000, 'completion_tokens' => 1500, 'estimated_cost' => 0.004], 'req-'.bin2hex(random_bytes(6)), 1200);
        }
    };
    $this->llm->default = fn () => [
        'summary' => 'A growing supplier with clear accounts.',
        'findings' => [['dimension' => 'business_viability', 'polarity' => 'strength', 'title' => 'Steady sales', 'body' => 'Monthly sales grew last quarter.', 'confidence' => 'medium']],
        'scores' => array_map(fn ($c) => ['criterion' => $c, 'score' => 7, 'rationale' => 'Clear evidence.'],
            ['Business viability', 'Market opportunity', 'Team and operations', 'Financial health and use of funds', 'Impact']),
        'missing_items' => [],
    ];
    app()->instance('ai_review.client.groq', $this->llm);
});

function startSimulation($test, int $count): int
{
    return (int) $test->actingAs($test->orgUser, 'sanctum')->postJson('/api/v1/programs/test-data/ai-simulations', ['count' => $count, 'confirm' => true])
        ->assertStatus(201)->json('data.program_id');
}

it('starts only after the cost warning is accepted, as a hidden program with an AI-only round', function () {
    $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/ai-simulations', ['count' => 5])->assertStatus(422);
    expect(Program::count())->toBe(1);

    $res = $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/ai-simulations', ['count' => 5, 'confirm' => true])->assertStatus(201);
    $program = Program::find($res->json('data.program_id'));
    $round = ProgramRound::find($res->json('data.round_id'));

    // Never listed to applicants; the organization's own; set up as an owner sets up an AI-only round
    expect($program->status)->toBe('draft')->and((bool) $program->getAttribute('visible'))->toBeFalse()
        ->and((int) $program->organization_id)->toBe($this->organization->id)
        ->and($round->review_method)->toBe('ai_only')->and($round->assignment_type)->toBe('owner_only')
        ->and($round->ai_only_acknowledged_at)->not->toBeNull()->and($round->status)->toBe('published')
        ->and($round->required_documents)->toHaveCount(5)
        ->and(RoundCustomQuestion::where('round_id', $round->id)->count())->toBe(10)
        ->and(RoundCustomQuestion::where('round_id', $round->id)->where('is_required', true)->count())->toBe(7)
        ->and($res->json('data.applications_created'))->toBe(0)->and($res->json('data.creating'))->toBeTrue()
        ->and($res->json('data.provider'))->toBe('groq')
        ->and(AiReviewSimulation::providerFor($program))->toBe('groq');
});

it('adds applications a few at a time with 7-10 answers and 4-5 documents, and the AI reviews and scores each one', function () {
    $id = startSimulation($this, 5);
    $roundId = (int) ProgramRound::where('program_id', $id)->value('id');
    $url = "/api/v1/programs/test-data/ai-simulations/{$id}/applications";

    $first = $this->actingAsOrgOwner()->postJson($url)->assertOk();
    expect($first->json('data.made'))->toBe(3)->and($first->json('data.applications_created'))->toBe(3)->and($first->json('data.creating'))->toBeTrue();
    $second = $this->actingAsOrgOwner()->postJson($url)->assertOk();
    expect($second->json('data.made'))->toBe(2)->and($second->json('data.creating'))->toBeFalse();
    // Never more than the run's count
    expect($this->actingAsOrgOwner()->postJson($url)->assertOk()->json('data.made'))->toBe(0);

    $apps = ProgramApplication::where('program_id', $id)->get();
    expect($apps)->toHaveCount(5)
        ->and($apps->every(fn ($a) => AiReviewSimulation::isSimulated($a) && AutomatedAccounts::forApplication($a)))->toBeTrue()
        ->and($apps->pluck('user_id')->unique()->all())->toBe([(int) User::where('email', AiReviewSimulation::APPLICANT_EMAIL)->value('id')])
        ->and($apps->pluck('startup_name')->filter()->count())->toBe(5);
    foreach ($apps as $application) {
        $answers = ApplicationRoundResponse::where('application_id', $application->id)->get();
        $docs = RoundRequiredDocument::where('application_id', $application->id)->get();
        expect($answers->count())->toBeGreaterThanOrEqual(7)->toBeLessThanOrEqual(10)
            ->and($answers->filter(fn ($a) => strlen((string) $a->response) > 300)->count())->toBeGreaterThanOrEqual(5)
            ->and($docs->count())->toBeGreaterThanOrEqual(4)->toBeLessThanOrEqual(5)
            ->and($docs->pluck('document_type')->all())->toContain('Business plan')
            ->and($docs->every(fn ($d) => Storage::disk('s3')->exists($d->file_path)))->toBeTrue();
        // Every document was read (the CV is a Word file) and is long enough to fill what the AI reads of a document
        $read = ApplicationDocumentExtraction::where('source_type', 'round_document')->whereIn('source_id', $docs->pluck('id'))->get();
        expect($read)->toHaveCount($docs->count())
            ->and($read->every(fn ($e) => $e->status === 'ok' && strlen((string) $e->text_content) > 4000))->toBeTrue();
    }
    expect(RoundRequiredDocument::whereIn('application_id', $apps->pluck('id'))->where('document_type', 'Founder CV')->pluck('file_path')->every(fn ($p) => str_ends_with($p, '.docx')))->toBeTrue();

    // The real AI-only path: every application reviewed and scored by the AI; recorded as Test Mode simulation applications
    expect(ApplicationAiReview::where('round_id', $roundId)->where('status', 'ready')->count())->toBe(5)
        ->and(ApplicationScore::where('round_id', $roundId)->where('source', 'ai')->count())->toBe(5)
        ->and(ProgramApplication::where('program_id', $id)->where('round_status', 'scored')->count())->toBe(5)
        ->and(TestModeApplication::where('program_id', $id)->where('profile', 'simulation')->count())->toBe(5)
        ->and(json_encode(end($this->llm->requests)->messages))->toContain('BUSINESS PLAN');

    // Status: tokens and cost from the usage log, per application, projections, and the provider's own figure
    $status = $this->actingAsOrgOwner()->getJson("/api/v1/programs/test-data/ai-simulations/{$id}")->assertOk();
    expect($status->json('data.finished'))->toBeTrue()
        ->and($status->json('data.reviews.done'))->toBe(5)->and($status->json('data.reviews.scored'))->toBe(5)
        ->and($status->json('data.applications_reviewed'))->toBe(5)
        ->and($status->json('data.usage.input_tokens'))->toBe(5 * 9000)
        ->and($status->json('data.per_application.input_tokens'))->toBe(9000)
        // Groq's price: 9,000 x $0.33 + 1,500 x $0.71 per million = $0.004035 an application
        ->and((float) $status->json('data.per_application.cost_usd'))->toEqualWithDelta(0.004035, 0.000001)
        ->and((float) $status->json('data.projections.0.cost_usd'))->toEqualWithDelta(0.4035, 0.0001)
        ->and($status->json('data.projections.0.applications'))->toBe(100)
        ->and((float) $status->json('data.usage.provider_cost_usd'))->toEqualWithDelta(0.02, 0.000001);

    // The next estimate uses what this run measured
    $index = $this->actingAsOrgOwner()->getJson('/api/v1/programs/test-data/ai-simulations?count=200')->assertOk();
    expect($index->json('data.estimate.based_on'))->toBe('earlier_runs')
        ->and((float) $index->json('data.estimate.cost_usd'))->toEqualWithDelta(0.807, 0.001)
        ->and($index->json('data.runs'))->toHaveCount(1)
        ->and($index->json('data.max_applications'))->toBe(500);
});

it('uses only the provider it started with: no backup, so the cost is that provider\'s', function () {
    $backup = new FakeLlmClient('openai', 'gpt-6-luna');
    app()->instance('ai_review.client.openai', $backup);
    config(['ai_review.fallbacks' => ['openai'], 'ai_review.providers.openai.api_key' => 'k', 'ai_review.providers.openai.allow_applicant_data' => true,
        'ai_review.providers.openai.trains_on_data' => false, 'ai_review.providers.openai.limits' => ['rpm' => 1000, 'tpm' => 1000000, 'rpd' => 100000, 'reset_tz' => 'UTC']]);
    $id = startSimulation($this, 1);
    // The main provider's balance is empty: the review waits for it instead of moving to the backup
    $this->llm->default = new LlmException(LlmException::PAYMENT_REQUIRED, 'You need positive balance', null, 402);

    $this->actingAsOrgOwner()->postJson("/api/v1/programs/test-data/ai-simulations/{$id}/applications")->assertOk();

    expect($backup->requests)->toBe([])
        ->and(ApplicationAiReview::where('program_id', $id)->value('status'))->toBe('queued')
        ->and(app(\App\Service\AiReview\RateGovernor::class)->cooldownRemaining('groq'))->toBeGreaterThan(0);
});

it('still reviews simulated applications when generated test applications are kept away from the AI', function () {
    $id = startSimulation($this, 1);
    AutomatedAccounts::$reviewWithAi = false;
    try {
        $this->actingAsOrgOwner()->postJson("/api/v1/programs/test-data/ai-simulations/{$id}/applications")->assertOk();
        $application = ProgramApplication::where('program_id', $id)->first();
        expect(ApplicationAiReview::where('application_id', $application->id)->exists())->toBeTrue();

        // ...while an ordinary generated test application is still skipped
        $this->application->update(['reviewer_notes' => AutomatedAccounts::GENERATED_TEST_APPLICATION_NOTE]);
        $this->aiRound('ai_only');
        expect(app(AiReviewDispatcher::class)->dispatchFor($this->application->fresh()))->toBeNull();
    } finally {
        AutomatedAccounts::$reviewWithAi = true;
    }
});

it('is closed when Test Mode is off, to applicant and reviewer accounts, and to other organizations', function () {
    $id = startSimulation($this, 2);

    $this->actingAsApplicant()->getJson('/api/v1/programs/test-data/ai-simulations')->assertStatus(403);
    $this->actingAsReviewer()->postJson('/api/v1/programs/test-data/ai-simulations', ['count' => 1, 'confirm' => true])->assertStatus(403);
    $this->actingAs($this->otherOrgUser(), 'sanctum')->getJson("/api/v1/programs/test-data/ai-simulations/{$id}")->assertStatus(404);
    $this->actingAs($this->otherOrgUser(), 'sanctum')->postJson("/api/v1/programs/test-data/ai-simulations/{$id}/applications")->assertStatus(404);

    TestMode::switchTo(false, 'test');
    $this->actingAsOrgOwner()->getJson('/api/v1/programs/test-data/ai-simulations')->assertStatus(403);
    $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/ai-simulations', ['count' => 1, 'confirm' => true])->assertStatus(403);
    expect(ProgramApplication::where('program_id', $id)->count())->toBe(0);
});

it('does not start when the main AI provider has no key, and says so', function () {
    config(['ai_review.providers.groq.api_key' => '']);
    $res = $this->actingAsOrgOwner()->getJson('/api/v1/programs/test-data/ai-simulations')->assertOk();
    expect($res->json('data.refusal'))->toContain('no API key');

    $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/ai-simulations', ['count' => 1, 'confirm' => true])->assertStatus(422);
    expect(Program::count())->toBe(1);
});

it('estimates a run from the typical application size before any run has finished', function () {
    $res = $this->actingAsOrgOwner()->getJson('/api/v1/programs/test-data/ai-simulations?count=100')->assertOk();
    // 11,000 tokens in and 2,000 out at Groq's price: $0.00505 an application
    expect($res->json('data.estimate.based_on'))->toBe('typical_size')
        ->and((float) $res->json('data.estimate.cost_per_application_usd'))->toEqualWithDelta(0.00505, 0.000001)
        ->and((float) $res->json('data.estimate.cost_usd'))->toEqualWithDelta(0.505, 0.0001)
        ->and($res->json('data.max_document_chars'))->toBe(4000);
});

it('keeps nothing of an application whose files could not all be stored, and makes it on the next request', function () {
    $id = startSimulation($this, 2);
    $disk = Mockery::mock(Storage::disk('s3'));
    $disk->shouldReceive('put')->twice()->andReturn(true, false); // the second document cannot be stored
    $disk->shouldReceive('delete')->once()->andReturn(true);        // so the first one is taken away again
    Storage::set('s3', $disk);

    $res = $this->actingAsOrgOwner()->postJson("/api/v1/programs/test-data/ai-simulations/{$id}/applications")->assertStatus(422);
    expect($res->json('data.made'))->toBe(0)
        ->and($res->json('data.errors.0'))->toContain('could not be stored')
        ->and(ProgramApplication::where('program_id', $id)->count())->toBe(0)
        ->and(RoundRequiredDocument::count())->toBe(0)
        ->and(TestModeApplication::count())->toBe(0)
        ->and(ApplicationAiReview::count())->toBe(0);

    // Storage works again: nothing half-made is in the way, so the run gets both applications
    Storage::fake('s3');
    $this->actingAsOrgOwner()->postJson("/api/v1/programs/test-data/ai-simulations/{$id}/applications")->assertOk()
        ->assertJsonPath('data.applications_created', 2);
});

it('checks the main provider with one tiny call first, and does not start on an empty balance or a refused key', function () {
    $start = fn (int $count) => $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/ai-simulations', ['count' => $count, 'confirm' => true]);

    $this->llm->default = new LlmException(LlmException::PAYMENT_REQUIRED, 'You need positive balance', null, 402);
    expect($start(100)->assertStatus(422)->json('message'))->toContain('no balance left')
        ->and($this->llm->requests)->toHaveCount(1)
        ->and(Program::count())->toBe(1);

    $this->llm->default = new LlmException(LlmException::AUTH_ERROR, 'Invalid API key', null, 401);
    expect($start(100)->assertStatus(422)->json('message'))->toContain('refused the API key')
        ->and(Program::count())->toBe(1);

    // A rate limit is no reason to stop: the run starts and its reviews wait
    $this->llm->default = new LlmException(LlmException::RATE_LIMITED, 'Slow down', 30, 429);
    $start(1)->assertStatus(201);
    expect(Program::count())->toBe(2);
});
