<?php

use App\Models\Programs\Rounds\RoundRequiredDocument;
use App\Service\AiReview\AiSystemUser;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Programs\AiReview\AiReviewTestCase;

uses(AiReviewTestCase::class);

beforeEach(function () {
    Storage::fake('s3');
    $this->aiRound('ai_assisted');
});

function requiredDoc($t, string $text, string $status = 'pending', string $name = 'plan.txt'): RoundRequiredDocument
{
    Storage::disk('s3')->put("files/test/{$name}", $text);

    return RoundRequiredDocument::create([
        'application_id' => $t->application->id, 'round_id' => $t->round->id, 'document_type' => 'Business plan',
        'file_path' => "files/test/{$name}", 'original_filename' => $name, 'file_size' => strlen($text), 'mime_type' => 'text/plain',
        'verification_status' => $status,
    ]);
}

it('verifies a document the AI recognises, as the AI, with its reason', function () {
    $doc = requiredDoc($this, 'Business plan. Executive summary: we process maize for 200 farmers. Market, team, finances.');
    $this->llm->push(['verdict' => 'verified', 'reason' => 'A complete business plan for a maize processor.']);

    $res = $this->actingAsOrgOwner()->postJson("/api/v1/programs/documents/{$doc->id}/ai-check")->assertOk();

    expect($res->json('data.verification_status'))->toBe('verified')
        ->and($res->json('data.ai_verdict'))->toBe('verified')
        ->and($res->json('data.ai_reason'))->toBe('A complete business plan for a maize processor.')
        ->and($res->json('data.verified_by'))->toBe(AiSystemUser::get()->id);
    // Logged (and so metered) as a document check, not a review
    $this->assertDatabaseHas('ai_usage_logs', ['application_id' => $this->application->id, 'operation' => 'document_check']);
});

it('leaves a doubtful document pending with the reason, and never rejects', function () {
    $doc = requiredDoc($this, 'Shopping list: sugar, flour, tea.');
    $this->llm->push(['verdict' => 'flagged', 'reason' => 'This is a shopping list, not a business plan.']);

    $res = $this->actingAsOrgOwner()->postJson("/api/v1/programs/documents/{$doc->id}/ai-check")->assertOk();

    expect($res->json('data.verification_status'))->toBe('pending')
        ->and($res->json('data.ai_verdict'))->toBe('flagged')
        ->and($res->json('data.ai_reason'))->toContain('shopping list');
});

it('flags a sample or template even when the model says verified', function () {
    $doc = requiredDoc($this, 'Business plan template. [Insert company name]. This is a sample document for demonstration purposes.');
    $this->llm->push(['verdict' => 'verified', 'reason' => 'Looks like a business plan.']);

    $res = $this->actingAsOrgOwner()->postJson("/api/v1/programs/documents/{$doc->id}/ai-check")->assertOk();

    expect($res->json('data.verification_status'))->toBe('pending')->and($res->json('data.ai_verdict'))->toBe('flagged');
});

it('never changes a document a person already rejected', function () {
    $doc = requiredDoc($this, 'Business plan with market and finances.', 'rejected');
    $this->llm->push(['verdict' => 'verified', 'reason' => 'A business plan.']);

    $res = $this->actingAsOrgOwner()->postJson("/api/v1/programs/documents/{$doc->id}/ai-check")->assertOk();

    expect($res->json('data.verification_status'))->toBe('rejected')->and($res->json('data.ai_verdict'))->toBe('verified');
});

it('does not ask the AI again about an unchanged file', function () {
    $doc = requiredDoc($this, 'Business plan with market and finances.');
    $this->llm->push(['verdict' => 'flagged', 'reason' => 'Too short to tell.']);
    $this->actingAsOrgOwner()->postJson("/api/v1/programs/documents/{$doc->id}/ai-check")->assertOk();
    $this->actingAsOrgOwner()->postJson("/api/v1/programs/documents/{$doc->id}/ai-check")->assertOk();

    expect($this->llm->requests)->toHaveCount(1);
});

it('says why when the AI cannot be used, without calling it', function () {
    $doc = requiredDoc($this, 'Business plan with market and finances.');
    config(['ai_review.enabled' => false]);

    $this->actingAsOrgOwner()->postJson("/api/v1/programs/documents/{$doc->id}/ai-check")
        ->assertStatus(422)->assertJsonPath('message', 'AI is switched off on this platform.');
    expect($this->llm->requests)->toHaveCount(0)->and($doc->fresh()->verification_status)->toBe('pending');
});

it('only lets the program owner run it', function () {
    $doc = requiredDoc($this, 'Business plan with market and finances.');

    $this->actingAs($this->otherOrgUser())->postJson("/api/v1/programs/documents/{$doc->id}/ai-check")->assertForbidden();
    expect($this->llm->requests)->toHaveCount(0);
});
