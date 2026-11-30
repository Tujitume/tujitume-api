<?php

use App\Modules\Commercial\Credits\CreditLedger;
use App\Modules\Commercial\Metering\UsageMeter;
use App\Modules\Commercial\Models\AiCostRate;
use App\Modules\Commercial\Models\AlertSent;
use App\Modules\Commercial\Models\AllocationRule;
use App\Modules\Commercial\Models\MeteringFailure;
use App\Modules\Commercial\Models\OrgFlag;
use App\Modules\Commercial\Models\UsageEvent;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

beforeEach(function () {
    $this->activePolicy();
    $this->activeRateCard(); // 2 credits per review
    $this->meter = app(UsageMeter::class);
});

function cmReview(array $e = []): array
{
    static $n = 0;
    $n++;

    return array_merge(['idempotency_key' => 'test:'.$n.':'.uniqid(), 'organization_id' => test()->organization->id, 'program_id' => test()->program->id,
        'action_type' => 'application_review', 'units' => 1, 'status' => 'success', 'provider' => 'paidco', 'model' => 'm1', 'tokens_in' => 1000000, 'tokens_out' => 500000], $e);
}

it('records a successful customer review with itemized loaded cost and charges credits', function () {
    AiCostRate::create(['version' => 2, 'provider' => 'paidco', 'model' => '*', 'unit' => 'input_token', 'unit_cost_micros_per_million' => 600000, 'status' => 'active', 'effective_from' => '2026-01-01']);
    AiCostRate::create(['version' => 2, 'provider' => 'paidco', 'model' => '*', 'unit' => 'output_token', 'unit_cost_micros_per_million' => 1200000, 'status' => 'active', 'effective_from' => '2026-01-01']);
    AllocationRule::create(['version' => 1, 'component' => 'retries_storage_monitoring', 'method' => 'pct_of_direct', 'value' => '10', 'status' => 'active', 'effective_from' => '2026-01-01']);
    AllocationRule::create(['version' => 1, 'component' => 'billing_support', 'method' => 'pct_of_direct', 'value' => '25', 'status' => 'active', 'effective_from' => '2026-01-01']);
    $c = $this->activeContract();

    $e = $this->meter->record(cmReview());

    // direct = 1M × 0.60/M + 0.5M × 1.20/M = 1.20; +10% +25%
    expect($e->usage_class)->toBe('customer')->and($e->direct_cost_micros)->toBe(1200000)
        ->and($e->cost_components)->toBe(['direct_provider' => 1200000, 'ocr_document_tools' => 0, 'retries_storage_monitoring' => 120000, 'billing_support' => 300000])
        ->and($e->loaded_cost_micros)->toBe(1620000)->and($e->credits_charged)->toBe('2.0000')->and($e->charge_basis)->toBe('included')
        ->and($e->cost_rate_version)->toBe(2)->and($e->rate_card_version)->toBe(1)->and($e->policy_version)->toBeGreaterThan(0)
        ->and(app(CreditLedger::class)->balance($c)->available)->toBe('198.0000');
});

it('charges a duplicated usage event once', function () {
    $c = $this->activeContract();
    $e = cmReview(['idempotency_key' => 'dup:1']);
    $this->meter->record($e);
    $this->meter->record($e);

    expect(UsageEvent::where('idempotency_key', 'dup:1')->count())->toBe(1)->and(app(CreditLedger::class)->balance($c)->available)->toBe('198.0000');
});

it('records retries, failures, internal tests and system usage with cost but charges 0 credits', function (array $e, string $class) {
    $c = $this->activeContract();
    if ($class === 'internal_test') OrgFlag::create(['organization_id' => $this->organization->id, 'is_internal' => true]);
    $event = $this->meter->record(cmReview($e));

    expect($event->usage_class)->toBe($class)->and($event->credits_charged)->toBe('0.0000')
        ->and(app(CreditLedger::class)->balance($c)->available)->toBe('200.0000');
})->with([
    'retry' => [['already_delivered' => true], 'retry'],
    'failure' => [['status' => 'failed'], 'failure'],
    'internal test' => [[], 'internal_test'],
    'system' => [['system' => true], 'system'],
]);

it('records free-tier cost as 0 with the free_tier flag while the rate card (reference cost) still charges', function () {
    $this->activeContract();
    $e = $this->meter->record(cmReview(['provider' => 'groq', 'model' => 'openai/gpt-oss-120b']));

    expect($e->direct_cost_micros)->toBe(0)->and($e->free_tier)->toBeTrue()->and($e->credits_charged)->toBe('2.0000');
});

it('estimates tokens from text length when the provider returns none', function () {
    $this->activeContract();
    $e = $this->meter->record(cmReview(['tokens_in' => 0, 'tokens_out' => 0, 'text_chars' => 4000, 'output_chars' => 400]));

    expect($e->tokens_in)->toBe(1000)->and($e->tokens_out)->toBe(100)->and($e->cost_estimated)->toBeTrue();
});

it('never rewrites history when rates change (version snapshots)', function () {
    AiCostRate::create(['version' => 2, 'provider' => 'paidco', 'model' => '*', 'unit' => 'input_token', 'unit_cost_micros_per_million' => 600000, 'status' => 'active', 'effective_from' => '2026-01-01']);
    $this->activeContract();
    $old = $this->meter->record(cmReview(['tokens_out' => 0]));
    AiCostRate::query()->where('provider', 'paidco')->update(['status' => 'retired', 'effective_to' => '2026-12-01']);
    AiCostRate::create(['version' => 3, 'provider' => 'paidco', 'model' => '*', 'unit' => 'input_token', 'unit_cost_micros_per_million' => 900000, 'status' => 'active', 'effective_from' => '2026-12-02']);
    $this->travel(2)->days();
    $new = $this->meter->record(cmReview(['tokens_out' => 0]));

    expect($old->fresh()->direct_cost_micros)->toBe(600000)->and($old->fresh()->cost_rate_version)->toBe(2)
        ->and($new->direct_cost_micros)->toBe(900000)->and($new->cost_rate_version)->toBe(3);
});

it('never fails the caller when metering breaks: the failure is stored for retry and shown on the health page', function () {
    $bad = cmReview(['idempotency_key' => '']); // invalid → internal error
    expect($this->meter->record($bad))->toBeNull()->and(MeteringFailure::count())->toBe(1);

    $staff = $this->staff(['manage']);
    $this->actingAsStaff($staff)->getJson('/api/v1/commercial/admin/health')->assertOk()->assertJsonPath('data.open_failures', 1);
});

it('records usage in shadow mode without blocking (enforcement off) and still updates the balance', function () {
    $c = $this->activeContract();
    $e = $this->meter->record(cmReview());
    expect($e->shadow)->toBeTrue()->and(app(CreditLedger::class)->balance($c)->available)->toBe('198.0000');
});

it('fires 70 / 85 / 100 % alerts exactly once each per period', function () {
    $this->activeContract(['credit_terms' => ['included_credits_per_period' => '10', 'usage_period' => 'monthly', 'rollover' => false, 'validity_days' => 31]]);
    for ($i = 0; $i < 4; $i++) $this->meter->record(cmReview()); // 8 of 10 credits = 80%
    expect(AlertSent::pluck('alert')->all())->toBe(['threshold_70']);
    $this->meter->record(cmReview()); // 100%
    $this->artisan('commercial:task thresholds')->assertSuccessful(); // daily check: no duplicates

    expect(AlertSent::where('alert', 'like', 'threshold_%')->pluck('alert')->sort()->values()->all())->toBe(['threshold_100', 'threshold_70', 'threshold_85'])
        ->and(collect(CommercialNotifier::$sent)->where('event', 'commercial.credit_alert')->count())->toBe(3);
});

it('does nothing while the module is disabled', function () {
    config(['commercial.enabled' => false]);
    expect($this->meter->record(cmReview()))->toBeNull()->and(UsageEvent::count())->toBe(0);
});
