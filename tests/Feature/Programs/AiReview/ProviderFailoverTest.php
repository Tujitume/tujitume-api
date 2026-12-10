<?php

use App\Models\Programs\Ai\ApplicationAiReview;
use App\Service\AiReview\AiReviewDispatcher;
use App\Service\AiReview\LlmException;
use App\Service\AiReview\PrivacyGate;
use App\Service\AiReview\RateGovernor;
use Tests\Feature\Programs\AiReview\AiReviewTestCase;
use Tests\Feature\Programs\AiReview\FakeLlmClient;

uses(AiReviewTestCase::class);

/** DeepInfra is the main provider; OpenAI and Groq answer when it cannot (no balance, limits, a request it refuses). */
beforeEach(function () {
    $this->aiRound('ai_assisted');
    $this->main = new FakeLlmClient('deepinfra', 'openai/gpt-oss-120b');
    app()->instance('ai_review.client.deepinfra', $this->main);
    config(['ai_review.default_provider' => 'deepinfra', 'ai_review.fallbacks' => ['groq'],
        'ai_review.providers.deepinfra.api_key' => 'k', 'ai_review.providers.deepinfra.allow_applicant_data' => true, 'ai_review.providers.deepinfra.trains_on_data' => false,
        'ai_review.providers.deepinfra.limits' => ['rpm' => 1000, 'tpm' => 1000000, 'rpd' => 100000, 'reset_tz' => 'UTC']]);
    $this->llm->default = $this->report();
});

it('lets DeepInfra pass the privacy gate by its terms (no storage, no training), without each organization accepting', function () {
    $cfg = (require config_path('ai_review.php'))['providers']['deepinfra'];
    expect($cfg['trains_on_data'])->toBeFalse()->and($cfg['allow_applicant_data'])->toBeTrue();

    config(['ai_review.providers.deepinfra.trains_on_data' => $cfg['trains_on_data'], 'ai_review.providers.deepinfra.allow_applicant_data' => $cfg['allow_applicant_data']]);
    $gate = app(PrivacyGate::class);
    $org = $gate->organizationFor($this->program);
    $org?->forceFill(['ai_data_ack_at' => null, 'ai_data_ack_provider' => null])->save();
    expect($gate->satisfied('deepinfra', $org?->fresh()))->toBeTrue();
});

it('reviews with DeepInfra when it can', function () {
    $this->main->default = $this->report();
    $review = app(AiReviewDispatcher::class)->dispatchFor($this->application)->fresh();

    expect($review->status)->toBe('ready')->and($review->provider)->toBe('deepinfra')->and($this->llm->requests)->toBe([]);
});

it('moves to the backup when DeepInfra has no balance (HTTP 402), and rests DeepInfra for a while', function () {
    $this->main->default = new LlmException(LlmException::PAYMENT_REQUIRED, 'You need positive balance', null, 402);

    $review = app(AiReviewDispatcher::class)->dispatchFor($this->application)->fresh();

    expect($review->status)->toBe('ready')->and($review->provider)->toBe('groq')
        ->and($this->main->requests)->toHaveCount(1)
        ->and(app(RateGovernor::class)->cooldownRemaining('deepinfra'))->toBeGreaterThan(800);
});

it('waits instead of failing when no provider can answer because of balance or limits', function () {
    $this->main->default = new LlmException(LlmException::PAYMENT_REQUIRED, 'You need positive balance', null, 402);
    $this->llm->default = new LlmException(LlmException::RATE_LIMITED, 'slow down', 120, 429);

    $review = app(AiReviewDispatcher::class)->dispatchFor($this->application)->fresh();

    expect($review->status)->toBe('queued')->and($review->attempts)->toBe(0);
});

it('tries the backup when DeepInfra refuses the request itself, and fails only when every provider refuses it', function () {
    $this->main->default = new LlmException(LlmException::BAD_REQUEST, 'refused');

    $review = app(AiReviewDispatcher::class)->dispatchFor($this->application)->fresh();
    expect($review->status)->toBe('ready')->and($review->provider)->toBe('groq');

    // Both refuse: nothing to wait for (with no retry left, the review fails)
    config(['ai_review.retries' => 1]);
    $this->llm->default = new LlmException(LlmException::BAD_REQUEST, 'refused');
    $again = app(AiReviewDispatcher::class)->dispatchFor($this->application, null, true)->fresh();
    expect($again->status)->toBe('failed')->and($again->error)->toContain('refused the request');
});
