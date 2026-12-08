<?php

use App\Modules\Commercial\Models\Allotment;
use App\Modules\Commercial\Models\Concession;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\Policy;
use App\Modules\Commercial\Models\Proposal;
use App\Modules\Commercial\Pricing\PricingCalculator;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

beforeEach(function () {
    $this->staffRates();
    $this->activePolicy();
    $this->activeRateCard();
    $this->preparer = $this->staff(['manage']);
    $this->approver = $this->staff(['manage', 'approve']);
    $this->lead = Lead::create(['reference' => 'LEAD-T-1', 'source' => 'start_pilot', 'org_name' => 'Acme Foundation', 'contact_name' => 'Jo', 'contact_email' => 'jo@acme.org', 'status' => 'costing']);
});

function cmProposalInput(array $o = []): array
{
    return array_replace_recursive([
        'lead_id' => test()->lead->id, 'currency' => 'USD', 'billing_period' => 'monthly',
        'implementation_fee_minor' => 250000, 'implementation' => ['hours' => [['role' => 'implementation', 'hours' => '20']]],
        'subscription' => ['proposed_minor' => 150000, 'included_credits' => '200', 'support_hours_per_month' => [['role' => 'support', 'hours' => '2']]],
        'bundles' => [['name' => '200 credits', 'credits' => '200', 'factor' => '2.00', 'validity_days' => 90]],
        'control_mode' => 'admin_approval', 'credit_terms' => ['usage_period' => 'monthly', 'rollover' => false, 'validity_days' => 31],
        'pilot_start' => '2026-12-01', 'pilot_end' => '2027-05-31',
        'content' => ['pilot_scope' => 'One accelerator program, two review rounds.'],
    ], $o);
}

it('calculator/run stores nothing and returns recommendations, scenarios and violations', function () {
    $res = $this->actingAsStaff($this->preparer)->postJson('/api/v1/commercial/admin/calculator/run', cmProposalInput(['ai' => ['scenarios' => ['normal' => ['application_review' => 80], 'high' => ['application_review' => 150]]]]))
        ->assertOk();
    expect(Proposal::count())->toBe(0)
        ->and($res->json('data.implementation.recommended_minor'))->toBe(183400) // 20 h × 50 = 1,000 × 1.10 / (1 − 0.40) = 1,833.33 → up to 1,834.00
        ->and($res->json('data.scenarios.high.overage_credits'))->toBe('100.0000');
});

it('flags violations with the right severity codes', function (array $override, string $code, string $severity) {
    $out = app(PricingCalculator::class)->run(cmProposalInput($override));
    $v = collect($out['violations'])->firstWhere('code', $code);
    expect($v)->not->toBeNull()->and($v['severity'])->toBe($severity);
})->with([
    'no control' => [['control_mode' => null], 'control_not_selected', 'block'],
    'uncapped payg' => [['control_mode' => 'capped_payg'], 'unlimited_payg', 'block'],
    'prepaid below standard' => [['prepaid_factor' => '1.90'], 'prepaid_factor_below_standard', 'needs_approval'],
    'payg below standard' => [['payg_factor' => '2.10'], 'payg_factor_below_standard', 'needs_approval'],
    'volume factor too low' => [['bundles' => [['name' => 'x', 'credits' => '100', 'factor' => '1.50']]], 'volume_factor_out_of_range', 'block'],
    'volume without commitment' => [['bundles' => [['name' => 'x', 'credits' => '100', 'factor' => '1.80']]], 'volume_pricing_without_commitment', 'block'],
    'subscription below minimum' => [['subscription' => ['proposed_minor' => 50000]], 'subscription_below_minimum', 'needs_approval'],
    'margin below floor' => [['subscription' => ['proposed_minor' => 100000, 'included_credits' => '1500']], 'margin_below_floor', 'needs_approval'],
    'discount without expiry' => [['subscription' => ['pilot_minor' => 100000]], 'pilot_discount_without_expiry', 'block'],
    'discount over max months' => [['subscription' => ['pilot_minor' => 100000, 'discount_expiry_date' => '2027-08-31', 'pilot_start' => '2026-12-01']], 'pilot_discount_over_max_months', 'needs_approval'],
    'lifetime discount' => [['subscription' => ['pilot_minor' => 100000, 'discount_expiry_date' => '2028-01-31', 'pilot_start' => '2026-12-01']], 'lifetime_discount', 'block'],
    'custom dev bundled' => [['scope_custom_items' => [['description' => 'SSO connector', 'separately_priced' => true]]], 'custom_dev_bundled_in_subscription', 'block'],
    'concession without reason' => [['concessions' => [['violation_code' => 'pilot_discount', 'reason' => '', 'expires_at' => '2027-03-01']]], 'concession_without_reason', 'block'],
]);

it('points to the list a line without a price is in', function () {
    $line = [['description' => 'x', 'price_minor' => 0]];
    $out = app(PricingCalculator::class)->run(cmProposalInput(['custom_development' => $line, 'integrations' => $line, 'support_addons' => $line]));
    expect(collect($out['violations'])->where('code', 'line_without_price')->pluck('field')->all())->toBe(['custom_development', 'integrations', 'support_addons']);
});

it('blocks approval until required policy values exist', function () {
    Policy::query()->update(['status' => 'retired']);
    Policy::create(['version' => 99, 'status' => 'active', 'min_gross_margin_pct' => null, 'alert_thresholds' => [70, 85, 100]]);
    $id = $this->actingAsStaff($this->preparer)->postJson('/api/v1/commercial/admin/proposals', cmProposalInput())->assertCreated()->json('data.id');
    $this->actingAsStaff($this->preparer)->postJson("/api/v1/commercial/admin/proposals/{$id}/submit-for-approval")->assertOk();

    $this->actingAsStaff($this->approver)->postJson("/api/v1/commercial/admin/proposals/{$id}/approve")
        ->assertStatus(422)->assertJsonPath('errors.code', 'policy_values_missing');
});

it('runs the full flow: draft → submit → four-eyes approval → send → accept by link → contract → launch → first invoice', function () {
    $s = $this->actingAsStaff($this->preparer);
    $id = $s->postJson('/api/v1/commercial/admin/proposals', cmProposalInput())->assertCreated()->json('data.id');
    $s->postJson("/api/v1/commercial/admin/proposals/{$id}/submit-for-approval")->assertOk()->assertJsonPath('data.status.value', 'pending_approval');

    // four-eyes: the preparer cannot approve even with the permission
    \App\Modules\Commercial\Support\StaffAccess::assign($this->preparer->id, 'approve');
    $this->actingAsStaff($this->preparer)->postJson("/api/v1/commercial/admin/proposals/{$id}/approve")->assertStatus(403)->assertJsonPath('errors.code', 'four_eyes');
    $this->actingAsStaff($this->approver)->postJson("/api/v1/commercial/admin/proposals/{$id}/approve", ['comment' => 'ok'])->assertOk()->assertJsonPath('data.status.value', 'approved');

    // immutable once approved
    expect(fn () => Proposal::find($id)->update(['control_mode' => 'hard_stop']))->toThrow(LogicException::class);

    $sent = $this->actingAsStaff($this->preparer)->postJson("/api/v1/commercial/admin/proposals/{$id}/send")->assertOk();
    $token = Proposal::find($id)->share_token;

    // customer web view: whitelisted, no internal data, prices with KES
    $view = $this->getJson("/api/v1/public/commercial/proposals/{$token}")->assertOk();
    $this->assertNoInternalData($view->json());
    expect(collect($view->json('data.sections'))->pluck('key')->all())->toBe(['pilot_scope', 'implementation', 'subscription', 'included_ai_allowance', 'additional_ai_usage', 'controls', 'pilot_terms'])
        ->and($view->json('data.sections.1.lines.0.normal_price.display'))->toBe('USD 2,500.00')
        ->and($view->json('data.sections.1.lines.0.normal_price.kes_display'))->toBe('KES 322,500.00');

    $this->postJson("/api/v1/public/commercial/proposals/{$token}/accept", ['name' => 'Jo Doe', 'email' => 'jo@acme.org', 'agree' => true])->assertOk()->assertJsonPath('data.status.value', 'accepted');
    expect(Proposal::find($id)->acceptance_meta['ip'])->not->toBeNull();

    // the contract is prepared by itself with the accepted terms
    $contractId = Contract::where('proposal_id', $id)->value('id');
    expect(Contract::find($contractId)->start_date->toDateString())->toBe('2026-12-01')->and(Lead::find($this->lead->id)->status)->toBe('contracted');
    $this->actingAsStaff($this->preparer)->postJson('/api/v1/commercial/admin/contracts', ['proposal_id' => $id])->assertStatus(409)->assertJsonPath('errors.code', 'contract_exists');
    $this->actingAsStaff($this->preparer)->patchJson("/api/v1/commercial/admin/contracts/{$contractId}", ['organization_id' => $this->organization->id])->assertOk();
    $this->actingAsStaff($this->preparer)->postJson("/api/v1/commercial/admin/contracts/{$contractId}/launch")->assertOk()->assertJsonPath('data.status.value', 'active');

    $first = Invoice::where('contract_id', $contractId)->where('kind', 'first')->first();
    expect($first->total_minor)->toBe(400000) // 2,500 + 1,500
        ->and($first->number)->toStartWith('INV-2026-')->and($first->fx_rate_snapshot)->toBe('129.00000000')
        ->and(Allotment::where('contract_id', $contractId)->where('source', 'included')->value('credits_total'))->toBe('50.0000') // a quarter until the first invoice is paid
        ->and($first->due_date->toDateString())->toBe(now()->addDays(7)->toDateString())
        ->and(Lead::find($this->lead->id)->status)->toBe('launched');
    app(\App\Modules\Commercial\Billing\PaymentRecorder::class)->recordManual($first, 400000, 'bank', 'TX', 1);
    expect(app(\App\Modules\Commercial\Credits\CreditLedger::class)->balance(Contract::find($contractId))->available)->toBe('200.0000');
});

it('requires a recorded, time-limited concession for needs_approval items and stores it immutably on approval', function () {
    $input = cmProposalInput(['subscription' => ['pilot_minor' => 100000, 'discount_expiry_date' => '2027-02-28', 'pilot_start' => '2026-12-01']]);
    $s = $this->actingAsStaff($this->preparer);
    $id = $s->postJson('/api/v1/commercial/admin/proposals', $input)->json('data.id');
    $s->postJson("/api/v1/commercial/admin/proposals/{$id}/submit-for-approval")->assertStatus(422)->assertJsonPath('errors.code', 'concession_required');

    $input['concessions'] = [['violation_code' => 'pilot_discount', 'reason' => 'Lighthouse pilot', 'expires_at' => '2027-02-28', 'standard_value' => '1500.00', 'agreed_value' => '1000.00']];
    $s->patchJson("/api/v1/commercial/admin/proposals/{$id}", $input)->assertOk();
    $s->postJson("/api/v1/commercial/admin/proposals/{$id}/submit-for-approval")->assertOk();
    $this->actingAsStaff($this->approver)->postJson("/api/v1/commercial/admin/proposals/{$id}/approve")->assertOk();

    $c = Concession::where('subject_id', $id)->first();
    expect($c->status)->toBe('approved')->and($c->approved_by)->toBe($this->approver->id)
        ->and(fn () => $c->update(['reason' => 'changed']))->toThrow(LogicException::class);
    $this->actingAsStaff($this->preparer)->getJson('/api/v1/commercial/admin/concessions')->assertOk()->assertJsonPath('data.pagination.total', 1);
});

it('creates a new version when an approved proposal is edited, superseding the old one', function () {
    $s = $this->actingAsStaff($this->preparer);
    $id = $s->postJson('/api/v1/commercial/admin/proposals', cmProposalInput())->json('data.id');
    $s->postJson("/api/v1/commercial/admin/proposals/{$id}/submit-for-approval");
    $this->actingAsStaff($this->approver)->postJson("/api/v1/commercial/admin/proposals/{$id}/approve");

    $new = $this->actingAsStaff($this->preparer)->patchJson("/api/v1/commercial/admin/proposals/{$id}", cmProposalInput(['subscription' => ['proposed_minor' => 160000]]))->assertOk();
    expect($new->json('data.version'))->toBe(2)->and($new->json('data.id'))->not->toBe($id)
        ->and(Proposal::find($id)->status)->toBe('superseded')->and($new->json('data.number'))->toBe(Proposal::find($id)->number);
});

it('reverts the pilot price to normal on the discount expiry date and never extends it automatically', function () {
    $c = $this->activeContract(['pilot_subscription_minor' => 100000, 'discount_expiry_date' => '2027-02-28']);
    expect($c->subscriptionMinorOn(\Carbon\Carbon::parse('2027-02-28')))->toBe(100000)
        ->and($c->subscriptionMinorOn(\Carbon\Carbon::parse('2027-03-01')))->toBe(150000);

    $this->travelTo('2027-03-01 06:00:00');
    \App\Modules\Commercial\Models\Contract::whereKey($c->id)->update(['next_invoice_date' => '2027-03-01']);
    $this->artisan('commercial:task discount-reminders')->assertSuccessful();
    $this->artisan('commercial:task invoices')->assertSuccessful();
    $inv = Invoice::where('contract_id', $c->id)->whereDate('period_start', '2027-03-01')->first();
    expect($inv->total_minor)->toBe(150000)->and(Contract::find($c->id)->discount_expiry_date->toDateString())->toBe('2027-02-28');
});

it('bills a paid bundle and PAYG usage per the golden example (4,200 and 4,225)', function () {
    $c = $this->activeContract();
    $first = app(\App\Modules\Commercial\Billing\InvoiceBuilder::class)->first($c);
    $bundle = app(\App\Modules\Commercial\Billing\InvoiceBuilder::class)->bundle($c, $this->bundleOption($c), 'golden');
    expect($first->total_minor + $bundle->total_minor)->toBe(420000);

    // same extra usage as PAYG: 200 credits × 1.125 = 225.00 on the next period invoice
    app(\App\Modules\Commercial\Credits\CreditLedger::class)->consume($c, \App\Modules\Commercial\Money\Credits::of('400'), 'payg-golden', null, true);
    $next = app(\App\Modules\Commercial\Billing\InvoiceBuilder::class)->period($c, now()->addMonth());
    $paygLine = $next->lines->firstWhere('kind', 'payg_usage');
    expect($paygLine->amount_minor)->toBe(22500)->and($first->total_minor + $paygLine->amount_minor)->toBe(422500);
});

it('numbers invoices sequentially without gaps', function () {
    $c = $this->activeContract();
    $b = app(\App\Modules\Commercial\Billing\InvoiceBuilder::class);
    $n = collect(range(1, 3))->map(fn ($i) => $b->bundle($c, $this->bundleOption($c), "seq{$i}")->number)->all();
    expect($n)->toBe(['INV-2026-000001', 'INV-2026-000002', 'INV-2026-000003']);
});

it('charges the AI review cost set for this customer: USD 0.70 a review is 1.4 credits on their contract', function () {
    // standard is USD 1.00 a review = 2 credits; this customer sends few documents, so the admin sets USD 0.70
    $input = cmProposalInput(['ai' => ['reference_costs_micros' => ['application_review' => 700000], 'scenarios' => ['normal' => ['application_review' => 100]]]]);
    $run = $this->actingAsStaff($this->preparer)->postJson('/api/v1/commercial/admin/calculator/run', $input)->assertOk();
    expect(collect($run->json('data.credits.rate_lines'))->firstWhere('action_type', 'application_review')['credits_per_unit'])->toBe('1.4000')
        ->and($run->json('data.scenarios.normal.credits_needed'))->toBe('140.0000');

    $id = $this->actingAsStaff($this->preparer)->postJson('/api/v1/commercial/admin/proposals', $input)->assertCreated()->json('data.id');
    expect(Proposal::find($id)->credit_terms['credits_per_unit'])->toBe(['application_review' => '1.4000'])
        ->and(json_encode(app(\App\Modules\Commercial\Pricing\ProposalBuilder::class)->sections(Proposal::with('lines')->find($id))))->toContain('One AI application review')->toContain('1.4 credits');

    Proposal::whereKey($id)->update(['status' => 'accepted']);
    $contract = app(\App\Modules\Commercial\Pricing\ContractService::class)->createFromProposal(Proposal::with('lines', 'lead')->find($id), [], $this->preparer->id);
    $cards = app(\App\Modules\Commercial\Pricing\RateCards::class);
    expect($cards->credits($contract->fresh(), 'application_review', 2)->value)->toBe('2.8000')
        ->and($cards->credits(null, 'application_review', 2)->value)->toBe('4.0000');

    // blank = the standard cost from Pricing settings, nothing kept on the proposal
    $plain = $this->actingAsStaff($this->preparer)->postJson('/api/v1/commercial/admin/proposals', cmProposalInput(['ai' => ['reference_costs_micros' => []]]))->assertCreated()->json('data.id');
    expect(Proposal::find($plain)->credit_terms)->not->toHaveKey('credits_per_unit');
    $this->actingAsStaff($this->preparer)->postJson('/api/v1/commercial/admin/calculator/run', cmProposalInput(['ai' => ['reference_costs_micros' => ['application_review' => 0]]]))->assertStatus(422);
});

it('lets the customer choose, when accepting, to pay the first invoice first instead of the trial', function () {
    $id = $this->actingAsStaff($this->preparer)->postJson('/api/v1/commercial/admin/proposals', cmProposalInput())->assertCreated()->json('data.id');
    $this->actingAsStaff($this->preparer)->postJson("/api/v1/commercial/admin/proposals/{$id}/submit-for-approval")->assertOk();
    $this->actingAsStaff($this->approver)->postJson("/api/v1/commercial/admin/proposals/{$id}/approve")->assertOk();
    $this->actingAsStaff($this->preparer)->postJson("/api/v1/commercial/admin/proposals/{$id}/send")->assertOk();
    $token = Proposal::find($id)->share_token;

    $view = $this->getJson("/api/v1/public/commercial/proposals/{$token}")->assertOk();
    $this->assertNoInternalData($view->json());
    expect($view->json('data.start_options'))->toBe(['trial' => ['days' => 7, 'share_pct' => 25, 'credits' => '50'], 'pay_now' => ['credits' => '200']])
        ->and($view->json('data.first_payment'))->toBeNull();
    $this->postJson("/api/v1/public/commercial/proposals/{$token}/accept", ['name' => 'Jo', 'email' => 'jo@acme.org', 'agree' => true, 'first_payment' => 'soon'])->assertStatus(422);
    $this->postJson("/api/v1/public/commercial/proposals/{$token}/accept", ['name' => 'Jo', 'email' => 'jo@acme.org', 'agree' => true, 'first_payment' => 'pay_now'])
        ->assertOk()->assertJsonPath('data.first_payment', 'pay_now');
    expect(Contract::where('proposal_id', $id)->first()->startsWithTrial())->toBeFalse();
});
