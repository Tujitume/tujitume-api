<?php

use App\Modules\Commercial\Credits\ContinuationService;
use App\Modules\Commercial\Credits\CreditGate;
use App\Modules\Commercial\Credits\CreditLedger;
use App\Modules\Commercial\Models\ContinuationRequest;
use App\Modules\Commercial\Models\OrgFlag;
use App\Modules\Commercial\Money\Credits;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

beforeEach(function () {
    $this->activePolicy();
    $this->activeRateCard(); // 2 credits per review
    $this->gate = app(CreditGate::class);
    $this->org = $this->organization->id;
});

function cmDrain($test, $contract): void
{
    app(CreditLedger::class)->consume($contract, Credits::of(app(CreditLedger::class)->balance($contract)->available), 'drain:'.uniqid());
}

it('has enforcement off by default: always allows and reserves nothing (shadow)', function () {
    config(['commercial.enforcement' => env('COMMERCIAL_ENFORCEMENT', 'off')]);
    expect(config('commercial.enforcement'))->toBe('off');
    $c = $this->activeContract();
    cmDrain($this, $c);

    $d = $this->gate->authorize($this->org, 'application_review', 1, ['reference_key' => 'k1']);
    expect($d->allowed())->toBeTrue()->and($d->shadow)->toBeTrue()->and($d->reservationId)->toBeNull();
});

it('lets organizations without a contract through and meters in shadow (Q-UNCONTRACTED)', function () {
    config(['commercial.enforcement' => 'enforce']);
    $d = $this->gate->authorize($this->org, 'application_review', 1);
    expect($d->allowed())->toBeTrue()->and($d->shadow)->toBeTrue();
});

it('reserves prepaid credits when available under enforcement', function () {
    config(['commercial.enforcement' => 'enforce']);
    $c = $this->activeContract();
    $d = $this->gate->authorize($this->org, 'application_review', 1, ['reference_key' => 'k2']);

    expect($d->allowed())->toBeTrue()->and($d->chargeBasis)->toBe('prepaid')
        ->and(app(CreditLedger::class)->balance($c)->reserved)->toBe('2.0000');
});

it('hard_stop pauses when credits run out', function () {
    config(['commercial.enforcement' => 'enforce']);
    $c = $this->activeContract(['control_mode' => 'hard_stop']);
    cmDrain($this, $c);

    $d = $this->gate->authorize($this->org, 'application_review', 1);
    expect($d->decision)->toBe('pause')->and($d->reason)->toBe('credits_exhausted');
});

it('admin_approval opens exactly one continuation request and waits; a PAYG continuation then allows usage up to the approved amount', function () {
    config(['commercial.enforcement' => 'enforce']);
    $c = $this->activeContract(['control_mode' => 'admin_approval']);
    cmDrain($this, $c);

    expect($this->gate->authorize($this->org, 'application_review', 1)->decision)->toBe('pending_approval');
    expect($this->gate->authorize($this->org, 'application_review', 1)->decision)->toBe('pending_approval');
    expect(ContinuationRequest::where('contract_id', $c->id)->where('status', 'open')->count())->toBe(1);

    $req = ContinuationRequest::where('contract_id', $c->id)->first();
    // approve PAYG up to USD 4.50 = 4 credits at 1.125
    app(ContinuationService::class)->approve($req, $this->orgUser, 'payg_continuation', null, 450, 7);
    $first = $this->gate->authorize($this->org, 'application_review', 1, ['reference_key' => 'p1']);
    expect($first->allowed())->toBeTrue()->and($first->chargeBasis)->toBe('payg');
    app(CreditLedger::class)->consume($c, Credits::of('2'), 'p1:use', 'p1');
    app(ContinuationService::class)->recordPaygUse($c, Credits::of('2'));
    app(CreditLedger::class)->consume($c, Credits::of('2'), 'p2:use', null, true);
    app(ContinuationService::class)->recordPaygUse($c, Credits::of('2'));

    // 4 credits used = USD 4.50; one more review (2 credits) would exceed the approved amount
    expect($this->gate->authorize($this->org, 'application_review', 1)->allowed())->toBeFalse();
});

it('capped_payg continues at the PAYG rate until the monthly cap, then pauses', function () {
    config(['commercial.enforcement' => 'enforce']);
    $c = $this->activeContract(['control_mode' => 'capped_payg', 'monthly_cap_minor' => 500]); // USD 5.00 cap
    cmDrain($this, $c);

    $ok = $this->gate->authorize($this->org, 'application_review', 1, ['reference_key' => 'c1']);
    expect($ok->chargeBasis)->toBe('payg');
    app(CreditLedger::class)->consume($c, Credits::of('4'), 'c1:use', 'c1'); // 4 × 1.125 = 4.50
    $paused = $this->gate->authorize($this->org, 'application_review', 1);
    expect($paused->decision)->toBe('pause')->and($paused->reason)->toBe('monthly_cap_reached');
});

it('warn mode never pauses', function () {
    config(['commercial.enforcement' => 'warn']);
    $c = $this->activeContract(['control_mode' => 'hard_stop']);
    cmDrain($this, $c);
    $d = $this->gate->authorize($this->org, 'application_review', 1);

    expect($d->allowed())->toBeTrue()->and($d->warning)->toBe('credits_exhausted');
});

it('enforces per organization through an override flag only', function () {
    $c = $this->activeContract(['control_mode' => 'hard_stop']);
    cmDrain($this, $c);
    expect($this->gate->authorize($this->org, 'application_review', 1)->allowed())->toBeTrue();

    OrgFlag::create(['organization_id' => $this->org, 'enforcement' => 'enforce']);
    expect($this->gate->authorize($this->org, 'application_review', 1)->allowed())->toBeFalse();
});

it('pauses a suspended contract under enforcement', function () {
    config(['commercial.enforcement' => 'enforce']);
    $this->activeContract(['status' => 'suspended']);
    expect($this->gate->authorize($this->org, 'application_review', 1)->reason)->toBe('contract_suspended');
});

it('pauses AI while an invoice is overdue and continues once it is paid; bundles and enforcement off never pause', function () {
    config(['commercial.enforcement' => 'enforce']);
    $c = $this->activeContract(['control_mode' => 'hard_stop']);
    $builder = app(\App\Modules\Commercial\Billing\InvoiceBuilder::class);
    $invoice = $builder->manual($c, [['description' => 'Subscription', 'unit_price_minor' => 20000]], null);
    $try = fn (string $k) => $this->gate->authorize($this->org, 'application_review', 1, ['reference_key' => $k]);

    $invoice->update(['due_date' => now()->toDateString()]);
    expect($try('o1')->allowed())->toBeTrue(); // still payable today
    $invoice->update(['due_date' => now()->subDay()->toDateString()]);
    expect($try('o2')->reason)->toBe('invoice_overdue')->and($this->gate->pauseState($this->org)['reason'])->toBe('invoice_overdue');

    config(['commercial.enforcement' => 'warn']);
    expect($try('o3')->allowed())->toBeTrue()->and($try('o4')->warning)->toBe('invoice_overdue');
    config(['commercial.enforcement' => 'off']);
    expect($try('o5')->allowed())->toBeTrue();

    config(['commercial.enforcement' => 'enforce']);
    app(\App\Modules\Commercial\Billing\PaymentRecorder::class)->recordManual($invoice->fresh(), 20000, 'bank', 'TX', 1);
    expect($try('o6')->allowed())->toBeTrue()->and($this->gate->pauseState($this->org)['paused'])->toBeFalse();
    \Illuminate\Support\Facades\DB::table('commercial_invoices')->where('id', $invoice->id)->update(['kind' => 'bundle', 'status' => 'overdue', 'amount_paid_minor' => 0]);
    expect($try('o7')->allowed())->toBeTrue();
});

it('gives a quarter of the credits for 7 days until the first invoice is paid, then the rest; unpaid, AI stops', function () {
    config(['commercial.enforcement' => 'enforce']);
    $c = $this->activeContract(['control_mode' => 'capped_payg', 'monthly_cap_minor' => 50000], false);
    $invoice = app(\App\Modules\Commercial\Billing\InvoiceBuilder::class)->first($c);
    $allotments = app(\App\Modules\Commercial\Credits\AllotmentService::class);
    $starter = $allotments->allotIncluded($c);
    $ledger = app(CreditLedger::class);
    expect($starter->credits_total)->toBe('50.0000')->and($starter->expires_at->toDateString())->toBe(now()->addDays(7)->toDateString())
        ->and($invoice->due_date->toDateString())->toBe(now()->addDays(7)->toDateString())
        ->and($allotments->allotIncluded($c)->id)->toBe($starter->id)->and($ledger->balance($c)->available)->toBe('50.0000');

    // used up before paying: paused, even with pay as you go
    $ledger->consume($c, Credits::of('30'), 'taste');
    cmDrain($this, $c);
    expect($this->gate->authorize($this->org, 'application_review', 1)->reason)->toBe('credits_exhausted')
        ->and($this->gate->pauseState($this->org)['paused'])->toBeTrue();

    // paid: the period's 200 less the 50 used
    app(\App\Modules\Commercial\Billing\PaymentRecorder::class)->recordManual($invoice->fresh(), (int) $invoice->total_minor, 'bank', 'TX', 1);
    expect($ledger->balance($c)->available)->toBe('150.0000')->and($starter->fresh()->expired_at)->not->toBeNull()
        ->and($this->gate->authorize($this->org, 'application_review', 1)->allowed())->toBeTrue()
        ->and($allotments->allotIncluded($c)->wasRecentlyCreated)->toBeFalse()->and($ledger->reconcile())->toBe([]);
});

it('stops AI when the first invoice is not paid within 7 days', function () {
    config(['commercial.enforcement' => 'enforce']);
    $c = $this->activeContract(['control_mode' => 'hard_stop'], false);
    app(\App\Modules\Commercial\Billing\InvoiceBuilder::class)->first($c);
    app(\App\Modules\Commercial\Credits\AllotmentService::class)->allotIncluded($c);
    $this->travel(7)->days();
    expect($this->gate->authorize($this->org, 'application_review', 1, ['reference_key' => 'd7'])->allowed())->toBeTrue();
    $this->travel(1)->days();
    expect($this->gate->authorize($this->org, 'application_review', 1, ['reference_key' => 'd8'])->reason)->toBe('invoice_overdue');
});

it('gives no credits until the first invoice is paid when the customer chose to pay first, then all of them', function () {
    config(['commercial.enforcement' => 'enforce']);
    $c = $this->activeContract(['control_mode' => 'capped_payg', 'monthly_cap_minor' => 50000, 'signed_meta' => ['first_payment' => 'pay_now']], false);
    $invoice = app(\App\Modules\Commercial\Billing\InvoiceBuilder::class)->first($c);
    $allotments = app(\App\Modules\Commercial\Credits\AllotmentService::class);
    $ledger = app(CreditLedger::class);
    expect($c->startsWithTrial())->toBeFalse()->and($allotments->allotIncluded($c))->toBeNull()->and($ledger->balance($c)->available)->toBe('0.0000');

    // nothing to use yet, even with pay as you go; the customer is told to pay, not that credits ran out
    expect($this->gate->authorize($this->org, 'application_review', 1)->reason)->toBe('credits_exhausted')
        ->and($this->gate->pauseState($this->org)['message'])->toBe(CreditGate::PAY_FIRST)
        ->and($this->gate->aiChoiceBlocked($this->org))->toContain('first invoice is paid');

    // paid: the whole period's credits
    app(\App\Modules\Commercial\Billing\PaymentRecorder::class)->recordManual($invoice->fresh(), (int) $invoice->total_minor, 'bank', 'TX', 1);
    expect($ledger->balance($c)->available)->toBe('200.0000')
        ->and($this->gate->authorize($this->org, 'application_review', 1)->allowed())->toBeTrue()
        ->and($this->gate->aiChoiceBlocked($this->org))->toBeNull()->and($ledger->reconcile())->toBe([]);
});
