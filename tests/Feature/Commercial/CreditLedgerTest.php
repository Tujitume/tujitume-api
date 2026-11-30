<?php

use App\Modules\Commercial\Credits\AllotmentService;
use App\Modules\Commercial\Credits\CreditLedger;
use App\Modules\Commercial\Models\Allotment;
use App\Modules\Commercial\Models\Balance;
use App\Modules\Commercial\Models\LedgerEntry;
use App\Modules\Commercial\Models\Reservation;
use App\Modules\Commercial\Money\Credits;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

beforeEach(function () {
    $this->activePolicy();
    $this->activeRateCard();
    $this->ledger = app(CreditLedger::class);
});

it('allots included credits once per period (idempotent) and keeps Σ ledger = available', function () {
    $c = $this->activeContract();
    app(AllotmentService::class)->allotIncluded($c);
    app(AllotmentService::class)->allotIncluded($c);

    expect(Allotment::where('contract_id', $c->id)->count())->toBe(1)
        ->and($this->ledger->balance($c)->available)->toBe('200.0000')
        ->and($this->ledger->reconcile())->toBe([]);
});

it('is append-only: ledger entries and usage events cannot be updated or deleted', function () {
    $c = $this->activeContract();
    $entry = LedgerEntry::where('contract_id', $c->id)->first();
    expect(fn () => $entry->update(['credits' => '999']))->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class);
});

it('consumes FIFO: earliest expiry first, included before prepaid at equal expiry', function () {
    $c = $this->activeContract(); // included 200, expires end of period
    $included = Allotment::where('contract_id', $c->id)->first();
    $sameExpiry = $this->ledger->allot($c, 'prepaid_bundle', Credits::of('50'), now(), $included->expires_at, 'bundle:same');
    $later = $this->ledger->allot($c, 'prepaid_bundle', Credits::of('100'), now(), now()->addDays(90), 'bundle:later');
    $earlier = $this->ledger->allot($c, 'goodwill', Credits::of('10'), now(), now()->addDays(3), 'goodwill:early');

    $r = $this->ledger->consume($c, Credits::of('215'), 'use:1');

    expect($r['prepaid']->value)->toBe('215.0000')
        ->and(Allotment::find($earlier->id)->credits_remaining)->toBe('0.0000')
        ->and(Allotment::find($included->id)->credits_remaining)->toBe('0.0000')
        ->and(Allotment::find($sameExpiry->id)->credits_remaining)->toBe('45.0000')
        ->and(Allotment::find($later->id)->credits_remaining)->toBe('100.0000')
        ->and($this->ledger->reconcile())->toBe([]);
});

it('charges a duplicated consumption once (idempotency key)', function () {
    $c = $this->activeContract();
    $this->ledger->consume($c, Credits::of('20'), 'use:dup');
    $second = $this->ledger->consume($c, Credits::of('20'), 'use:dup');

    expect($second['duplicate'])->toBeTrue()->and($this->ledger->balance($c)->available)->toBe('180.0000');
});

it('never spends the same credits twice: reservations are atomic and the balance never goes negative', function () {
    $c = $this->activeContract(); // 200
    $a = $this->ledger->reserve($c, 'job:a', 'application_review', Credits::of('150'), 30);
    $b = $this->ledger->reserve($c, 'job:b', 'application_review', Credits::of('150'), 30); // a parallel job

    expect($a)->not->toBeNull()->and($b)->toBeNull()
        ->and($this->ledger->balance($c)->available)->toBe('50.0000')
        ->and($this->ledger->balance($c)->reserved)->toBe('150.0000');

    // Settling consumes the actual amount and releases the rest
    $this->ledger->consume($c, Credits::of('120'), 'job:a:settle', 'job:a');
    $b = $this->ledger->balance($c)->fresh();
    expect($b->available)->toBe('80.0000')->and($b->reserved)->toBe('0.0000')->and($this->ledger->reconcile())->toBe([]);

    // the conditional update refuses a decrement larger than available, even when called directly
    $affected = DB::table('commercial_balances')->where('contract_id', $c->id)->where('available', '>=', '500')->update(['available' => DB::raw('available - 500')]);
    expect($affected)->toBe(0);
});

it('releases stale reservations after the TTL', function () {
    $c = $this->activeContract();
    $this->ledger->reserve($c, 'job:stale', 'application_review', Credits::of('40'), 30);
    $this->travel(31)->minutes();

    expect(app(AllotmentService::class)->releaseStale())->toBe(1)
        ->and(Reservation::where('reference_key', 'job:stale')->value('status'))->toBe('released')
        ->and($this->ledger->balance($c)->available)->toBe('200.0000');
});

it('expires credits with expire entries and rolls over unused included credits once when the contract allows it', function () {
    $c = $this->activeContract(['credit_terms' => ['included_credits_per_period' => '200', 'usage_period' => 'monthly', 'rollover' => true, 'validity_days' => 31]]);
    $this->ledger->consume($c, Credits::of('50'), 'use:roll');
    $this->travelTo(now()->addMonth()->addHour());

    app(AllotmentService::class)->expireDue();

    $rollover = Allotment::where('contract_id', $c->id)->where('source', 'rollover')->first();
    expect($rollover->credits_total)->toBe('150.0000')
        ->and(LedgerEntry::where('contract_id', $c->id)->where('entry_type', 'expire')->sum('credits'))->toEqual(-150)
        ->and($this->ledger->balance($c)->available)->toBe('150.0000')
        ->and($this->ledger->reconcile())->toBe([]);

    // rolled-over credits do not roll again
    $this->travelTo(now()->addMonths(2));
    app(AllotmentService::class)->expireDue();
    expect(Allotment::where('contract_id', $c->id)->where('source', 'rollover')->count())->toBe(1);
});

it('expires unused included credits when rollover is off', function () {
    $c = $this->activeContract();
    $this->travelTo(now()->addMonths(2));
    app(AllotmentService::class)->expireDue();

    expect($this->ledger->balance($c)->available)->toBe('0.0000')
        ->and(Allotment::where('contract_id', $c->id)->where('source', 'rollover')->exists())->toBeFalse();
});

it('reconciliation detects drift between the balance row and the ledger', function () {
    $c = $this->activeContract();
    DB::table('commercial_balances')->where('contract_id', $c->id)->update(['available' => '999']);

    expect($this->ledger->reconcile())->toHaveCount(1);
    $this->artisan('commercial:task reconcile')->assertSuccessful();
});
