<?php

use App\Models\Programs\Ai\ApplicationAiReview;
use App\Modules\Commercial\Credits\CreditLedger;
use App\Modules\Commercial\Credits\PausedWork;
use App\Modules\Commercial\Models\UsageEvent;
use App\Modules\Commercial\Money\Credits;
use App\Service\AiReview\AiReviewDispatcher;
use Tests\Feature\Commercial\CommercialFixtures;
use Tests\Feature\Programs\AiReview\AiReviewTestCase;

uses(AiReviewTestCase::class, CommercialFixtures::class);

beforeEach(function () {
    $this->travelTo(\Carbon\Carbon::parse('2026-12-01 09:00:00'));
    $this->enableCommercial();
    $this->activePolicy();
    $this->activeRateCard(); // 2 credits per review
    $this->aiRound();
    $this->llm->default = $this->report();
});

function cmLatestReview(): ApplicationAiReview
{
    return ApplicationAiReview::latest('id')->first();
}

it('meters an AI review (one event per run) and charges credits from the included allotment', function () {
    $c = $this->activeContract();
    app(AiReviewDispatcher::class)->dispatchFor($this->application);

    $review = cmLatestReview();
    $event = UsageEvent::where('reference_type', 'ai_review')->where('reference_id', (string) $review->id)->first();
    expect($review->status)->toBe('ready')
        ->and($event->usage_class)->toBe('customer')->and($event->credits_charged)->toBe('2.0000')
        ->and($event->tokens_in)->toBeGreaterThan(0)->and($event->meta['calls'])->toBe(count($this->llm->requests))
        ->and(app(CreditLedger::class)->balance($c)->available)->toBe('198.0000');
});

it('behaves exactly the same with metering on and no contract (shadow, no charge)', function () {
    app(AiReviewDispatcher::class)->dispatchFor($this->application);
    expect(cmLatestReview()->status)->toBe('ready')->and(UsageEvent::where('action_type', 'application_review')->value('credits_charged'))->toBe('0.0000');
});

it('pauses instead of failing when credits are exhausted, then resumes automatically when credits arrive', function () {
    config(['commercial.enforcement' => 'enforce']);
    $c = $this->activeContract(['control_mode' => 'hard_stop']);
    app(CreditLedger::class)->consume($c, Credits::of('200'), 'drain');

    app(AiReviewDispatcher::class)->dispatchFor($this->application);
    $review = cmLatestReview();
    expect($review->status)->toBe(PausedWork::STATUS)->and($review->status)->not->toBe('failed')
        ->and($review->attempts)->toBe(0)->and($this->llm->requests)->toBe([]);

    $this->getJson('/api/v1/commercial/org/ai-status')->assertUnauthorized();
    $this->actingAsOrgOwner()->getJson('/api/v1/commercial/org/ai-status')->assertOk()
        ->assertJsonPath('data.paused', true)->assertJsonPath('data.reason', 'credits_exhausted');

    // Credits arrive (goodwill) → paused work resumes
    app(CreditLedger::class)->allot($c, 'goodwill', Credits::of('10'), now(), now()->addDays(10), 'goodwill:resume');
    expect(app(PausedWork::class)->resume($this->organization->id))->toBe(1);
    expect(cmLatestReview()->fresh()->status)->toBe('ready');
});

it('notifies the program owner at once when an AI-only round is paused', function () {
    config(['commercial.enforcement' => 'enforce']);
    $this->aiRound('ai_only');
    $c = $this->activeContract(['control_mode' => 'hard_stop']);
    app(CreditLedger::class)->consume($c, Credits::of('200'), 'drain');
    app(AiReviewDispatcher::class)->dispatchFor($this->application);

    expect(collect(\App\Modules\Commercial\Notifications\CommercialNotifier::$sent)->where('event', 'commercial.ai_paused_deadline')->count())->toBeGreaterThan(0);
});

it('leaves the AI pipeline untouched when the module is disabled', function () {
    config(['commercial.enabled' => false, 'commercial.enforcement' => 'enforce']);
    $c = $this->activeContract(['control_mode' => 'hard_stop']);
    app(CreditLedger::class)->consume($c, Credits::of('200'), 'drain');
    app(AiReviewDispatcher::class)->dispatchFor($this->application);

    expect(cmLatestReview()->status)->toBe('ready')->and(UsageEvent::count())->toBe(0);
});
