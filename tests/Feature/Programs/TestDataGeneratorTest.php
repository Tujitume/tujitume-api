<?php

use App\Models\Auth\User;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\Rounds\ApplicationRoundResponse;
use App\Models\Programs\Rounds\RoundCustomQuestion;
use App\Models\TestMode\TestModeApplication;
use App\Service\TestData\RealisticAnswers;
use App\Service\TestMode\TestMode;
use Illuminate\Support\Facades\Storage;

uses(Tests\Feature\Programs\ProgramTestCase::class);

// Test Mode is allowed on this "server" and switched on by an admin; tests that need it off switch it off themselves
beforeEach(function () {
    config(['test_mode.allowed' => true]);
    TestMode::switchTo(true, 'test');
});

function generatorQuestions($test): array
{
    $test->round->update(['round_number' => 1, 'review_method' => 'manual']);
    RoundCustomQuestion::where('round_id', $test->round->id)->delete();
    $mk = fn (string $text, string $type, array $options = [], int $order = 1) => RoundCustomQuestion::create(['round_id' => $test->round->id, 'question_text' => $text, 'question_type' => $type, 'is_required' => true, 'display_order' => $order, 'options' => $options]);

    return [
        'name' => $mk('Your first and last name', 'short_answer', [], 1),
        'company' => $mk('Your company email', 'short_answer', [], 2),
        'phone' => $mk('Your mobile phone number', 'short_answer', [], 3),
        'stage' => $mk('Business stage', 'dropdown', ['Idea', 'Pilot', 'Growing'], 4),
        'team' => $mk('How many people are on your team?', 'number', [], 5),
        'cv' => tap($mk('Upload your CV', 'file_upload', ['max_files:3'], 6))->update(['file_category' => ['document']]),
        'market' => $mk('Describe your market opportunity', 'long_text', [], 7),
    ];
}

it('makes real applications through the apply path, from new accounts on the tester\'s mailbox', function () {
    $q = generatorQuestions($this);
    $before = ProgramApplication::count();

    $response = $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/generate-applications', [
        'round_id' => $this->round->id, 'num_applications' => 3, 'email' => 'QA@Flow.test', 'size' => 'small',
    ])->assertStatus(201);

    // Three new entrepreneur accounts qa+01, qa+02, qa+03 (plus addressing: all mail lands in qa@flow.test)
    $emails = ['qa+01@flow.test', 'qa+02@flow.test', 'qa+03@flow.test'];
    $accounts = User::whereIn('email', $emails)->get();
    expect($accounts)->toHaveCount(3)
        ->and($accounts->every(fn ($u) => (int) $u->user_type_id === 1 && $u->email_verified_at !== null))->toBeTrue()
        ->and($response->json('data.accounts_created'))->toBe(3)
        ->and($response->json('data.password'))->toBeString()->toStartWith('Test-')
        ->and($response->json('data.mailbox'))->toBe('QA@Flow.test')
        ->and($response->json('data.errors'))->toBe([]);

    // Each one applied as itself, in the round, and is recorded as a Test Mode application of this size and batch
    $made = ProgramApplication::where('program_id', $this->program->id)->whereIn('user_id', $accounts->pluck('id'))->get();
    expect(ProgramApplication::count())->toBe($before + 3)
        ->and($made)->toHaveCount(3)
        ->and($made->every(fn ($a) => (int) $a->current_round_id === $this->round->id && $a->contact_person_email === $accounts->firstWhere('id', $a->user_id)->email))->toBeTrue()
        ->and($made->every(fn ($a) => (float) $a->total_amount_requested > 0))->toBeTrue()
        ->and(empty($made->pluck('reviewer_notes')->filter()->all()))->toBeTrue();
    $rows = TestModeApplication::whereIn('application_id', $made->pluck('id'))->get();
    expect($rows)->toHaveCount(3)
        ->and($rows->pluck('profile')->unique()->all())->toBe(['small'])
        ->and($rows->pluck('batch')->unique()->all())->toBe([$response->json('data.batch')])
        ->and($rows->every(fn ($r) => (int) $r->created_by === $this->orgUser->id && $r->files_count >= 1 && $r->pages_count >= 1 && $r->text_chars > 0))->toBeTrue();

    // Answers are real: a choice of the question, a number, prose, and a PDF with text stored where every upload goes (S3)
    $answers = fn ($question) => ApplicationRoundResponse::where('question_id', $question->id)->whereIn('application_id', $made->pluck('id'))->get();
    expect($answers($q['stage'])->every(fn ($r) => in_array($r->response, ['Idea', 'Pilot', 'Growing'], true)))->toBeTrue()
        ->and($answers($q['team'])->every(fn ($r) => is_numeric($r->response)))->toBeTrue()
        ->and($answers($q['market'])->every(fn ($r) => strlen((string) $r->response) > 40 && ! str_contains(strtolower((string) $r->response), 'lorem')))->toBeTrue();
    $cv = $answers($q['cv'])->first();
    expect($cv->file_path)->not->toBeNull()
        ->and(Storage::disk('s3')->exists($cv->file_path))->toBeTrue()
        ->and(Storage::disk('s3')->get($cv->file_path))->toStartWith('%PDF-1.4')->toContain('Tj');

    // No temporary file is left behind
    expect(glob(storage_path('app/test-mode/*')) ?: [])->toBe([]);
});

it('continues the numbering and reuses free accounts on the next run', function () {
    generatorQuestions($this);
    $body = ['round_id' => $this->round->id, 'num_applications' => 2, 'email' => 'qa@flow.test', 'size' => 'small'];
    $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/generate-applications', $body)->assertStatus(201);

    // An account of the mailbox that has not applied to this program yet is used before a new one is made
    User::factory()->create(['email' => 'qa+03@flow.test', 'user_type_id' => 1]);
    $second = $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/generate-applications', $body)->assertStatus(201);

    expect($second->json('data.accounts_created'))->toBe(1)
        ->and(User::where('email', 'like', 'qa+%@flow.test')->pluck('email')->sort()->values()->all())
        ->toBe(['qa+01@flow.test', 'qa+02@flow.test', 'qa+03@flow.test', 'qa+04@flow.test'])
        ->and(TestModeApplication::where('program_id', $this->program->id)->count())->toBe(4);
});

it('uses the mailbox an admin saved when the tester gives none', function () {
    generatorQuestions($this);
    TestMode::saveEmail('Team.QA+old@Flow.test');

    $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/generate-applications', [
        'round_id' => $this->round->id, 'num_applications' => 1, 'size' => 'small',
    ])->assertStatus(201)->assertJsonPath('data.mailbox', 'team.qa+old@flow.test');

    expect(User::where('email', 'team.qa+01@flow.test')->exists())->toBeTrue();
});

it('makes large applications with many long files and small ones with one short file', function () {
    generatorQuestions($this);
    $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/generate-applications', ['round_id' => $this->round->id, 'num_applications' => 1, 'email' => 'qa@flow.test', 'size' => 'large'])->assertStatus(201);
    $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/generate-applications', ['round_id' => $this->round->id, 'num_applications' => 1, 'email' => 'qa@flow.test', 'size' => 'small'])->assertStatus(201);

    $large = TestModeApplication::where('profile', 'large')->firstOrFail();
    $small = TestModeApplication::where('profile', 'small')->firstOrFail();
    // Large: pitch deck (20 pages), business plan (30) and the CV question's limit of 3 files of 12-20 pages each
    expect($large->files_count)->toBe(5)->and($large->pages_count)->toBeGreaterThanOrEqual(86)
        ->and($small->files_count)->toBe(1)->and($small->pages_count)->toBe(1)
        ->and($large->text_chars)->toBeGreaterThan($small->text_chars * 3);
    $application = ProgramApplication::findOrFail($large->application_id);
    expect($application->pitch_deck_file)->not->toBeNull()->and($application->business_plan_file)->not->toBeNull()
        ->and(ProgramApplication::findOrFail($small->application_id)->pitch_deck_file)->toBeNull();
});

it('refuses while Test Mode is off, or on a server that does not allow it', function () {
    generatorQuestions($this);
    $body = ['round_id' => $this->round->id, 'num_applications' => 1, 'email' => 'qa@flow.test'];

    TestMode::switchTo(false, 'test');
    $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/generate-applications', $body)->assertStatus(403);

    TestMode::switchTo(true, 'test');
    config(['test_mode.allowed' => false]);
    $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/generate-applications', $body)->assertStatus(403);

    expect(User::where('email', 'like', 'qa+%@flow.test')->count())->toBe(0);
});

it('lets only the program\'s own team generate applications (F-1407)', function () {
    generatorQuestions($this);
    $body = ['round_id' => $this->round->id, 'num_applications' => 1, 'email' => 'qa@flow.test'];

    $other = User::factory()->create(['user_type_id' => 4]);
    $this->actingAs($other, 'sanctum')->postJson('/api/v1/programs/test-data/generate-applications', $body)->assertStatus(403);
    $this->actingAsApplicant()->postJson('/api/v1/programs/test-data/generate-applications', $body)->assertStatus(403);
    $this->app['auth']->forgetGuards();
    $this->postJson('/api/v1/programs/test-data/generate-applications', $body)->assertStatus(401);

    expect(User::where('email', 'like', 'qa+%@flow.test')->count())->toBe(0);
});

it('keeps the count within the limit and checks the size', function () {
    config(['test_mode.max_applications' => 5]);
    $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/generate-applications', ['round_id' => $this->round->id, 'num_applications' => 6])
        ->assertStatus(422)->assertJsonValidationErrors('num_applications');
    $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/generate-applications', ['round_id' => $this->round->id, 'num_applications' => 1, 'size' => 'huge'])
        ->assertStatus(422)->assertJsonValidationErrors('size');
});

it('says so when no generated application waits in a later round', function () {
    $round2 = \App\Models\Programs\Rounds\ProgramRound::factory()->create(['program_id' => $this->program->id, 'round_number' => 2, 'status' => 'published', 'advancement_mode' => 'manual']);

    $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/generate-applications', ['round_id' => $round2->id, 'num_applications' => 2])
        ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'No generated application is waiting'));
});

it('fills in and submits a later round as each generated applicant', function () {
    generatorQuestions($this);
    $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/generate-applications', [
        'round_id' => $this->round->id, 'num_applications' => 2, 'email' => 'qa@flow.test', 'size' => 'small',
    ])->assertStatus(201);

    // Round 1 decided: both advanced to round 2, which asks a question and a file and needs a document
    $round2 = \App\Models\Programs\Rounds\ProgramRound::factory()->create(['program_id' => $this->program->id, 'round_number' => 2, 'status' => 'published',
        'advancement_mode' => 'manual', 'review_method' => 'manual', 'required_documents' => ['Financial statements']]);
    $plan = RoundCustomQuestion::create(['round_id' => $round2->id, 'question_text' => 'How will you use the grant?', 'question_type' => 'long_text', 'is_required' => true, 'display_order' => 1]);
    $budget = RoundCustomQuestion::create(['round_id' => $round2->id, 'question_text' => 'Upload a budget', 'question_type' => 'file_upload', 'is_required' => true, 'display_order' => 2, 'options' => []]);
    $made = TestModeApplication::where('program_id', $this->program->id)->pluck('application_id');
    ProgramApplication::whereIn('id', $made)->update(['current_round_id' => $round2->id, 'round_status' => 'draft']);
    foreach ($made as $id) \App\Models\ApplicationRoundHistory::create(['application_id' => $id, 'round_id' => $round2->id, 'round_number' => 2, 'entered_at' => now()]);

    $response = $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/generate-applications', ['round_id' => $round2->id, 'num_applications' => 5]);
    $response->assertStatus(201)->assertJsonPath('data.waiting_for_submission', 2)->assertJsonPath('data.applications_generated', 2);

    expect(ProgramApplication::whereIn('id', $made)->pluck('round_status')->unique()->all())->toBe(['submitted'])
        ->and(ApplicationRoundResponse::where('question_id', $plan->id)->count())->toBe(2)
        ->and(ApplicationRoundResponse::where('question_id', $budget->id)->whereNotNull('file_path')->count())->toBe(2);

    // Nothing waits any more
    $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/generate-applications', ['round_id' => $round2->id, 'num_applications' => 5])->assertStatus(422);
});

it('builds a PDF whose offsets are valid, with the text in it', function () {
    $pdf = RealisticAnswers::textPdf(['Hello world', 'Second (line)']);
    expect($pdf)->toStartWith('%PDF-1.4')->toContain('(Hello world) Tj')->toContain('Second \\(line\\)')->toEndWith('%%EOF');
    preg_match('/startxref\n(\d+)\n/', $pdf, $m);
    expect(substr($pdf, (int) $m[1], 4))->toBe('xref');
});

it('builds multi-page test documents with valid offsets', function () {
    $pdf = \App\Service\TestMode\TestDocuments::multiPagePdf([['Page one', 'Revenue (KES) 1,000'], ['Page two']]);
    expect($pdf)->toStartWith('%PDF-1.4')->toContain('/Count 2')->toContain('Revenue \\(KES\\) 1,000')->toEndWith('%%EOF');
    preg_match('/startxref\n(\d+)\n/', $pdf, $m);
    expect(substr($pdf, (int) $m[1], 4))->toBe('xref');
});

it('truncates generated short answers without relying on mb_strimwidth', function () {
    $question = new RoundCustomQuestion(['question_text' => 'Describe your experience', 'question_type' => 'short_answer']);
    $answer = (new RealisticAnswers())->forQuestion($question, 'Sample Business', 'Taylor Example');

    expect(mb_strlen((string) $answer['response'], 'UTF-8'))->toBeLessThanOrEqual(160);
});

// A real applicant below the minimum is still refused: MatchScoreTest ("below this program's minimum")
it('submits test applications below the program\'s minimum match score', function () {
    generatorQuestions($this);
    $this->program->update(['use_match_score' => true, 'match_score_limit' => 60]);
    // Every application scores 40%, as the generated ones did on a program with strict question rules
    $scores = Mockery::mock(\App\Service\Program\RoundMatchScore::class)->makePartial();
    $scores->shouldReceive('recalculateApplication')->andReturn(['match_score' => 40.0]);
    app()->instance(\App\Service\Program\RoundMatchScore::class, $scores);

    $this->actingAsOrgOwner()->postJson('/api/v1/programs/test-data/generate-applications', [
        'round_id' => $this->round->id, 'num_applications' => 2, 'email' => 'qa@flow.test', 'size' => 'small',
    ])->assertStatus(201)->assertJsonPath('data.applications_generated', 2);
    expect(TestModeApplication::count())->toBe(2)
        ->and(\App\Service\TestMode\TestApplicationGenerator::$submitting)->toBeFalse(); // only while the generator submits
});
