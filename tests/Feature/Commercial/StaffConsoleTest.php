<?php

use App\Modules\Commercial\Models\ActionType;
use App\Modules\Commercial\Models\AiCostRate;
use App\Modules\Commercial\Models\Approval;
use App\Modules\Commercial\Models\Policy;
use App\Modules\Commercial\Models\RateCard;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

it('renders the staff console page for platform staff and protects the API by permission', function () {
    $this->getJson('/api/v1/commercial/admin/leads')->assertUnauthorized();
    $manager = $this->staff(['manage']);
    $this->actingAsStaff($manager)->get('/admin/commercial')->assertOk()->assertSee('Commercial')->assertSee('/api/v1/commercial/admin', false);
    $this->actingAsStaff($manager)->getJson('/api/v1/commercial/admin/me')->assertOk()->assertJsonPath('data.permissions', ['manage']);

    // finance-only actions
    $this->actingAsStaff($manager)->postJson('/api/v1/commercial/admin/policies', [])->assertForbidden();
    $nobody = \App\Models\Admin::create(['name' => 'x', 'email' => 'x@t.test', 'password' => 'x']);
    $this->actingAsStaff($nobody)->getJson('/api/v1/commercial/admin/leads')->assertForbidden();
});

it('takes a policy from the seeded draft (values missing) through four-eyes approval to active', function () {
    $finance = $this->staff(['finance']);
    $approver = $this->staff(['manage', 'approve']);
    $seed = Policy::where('version', 1)->first();
    expect($seed->status)->toBe('draft')->and($seed->min_gross_margin_pct)->toBeNull();

    $s = $this->actingAsStaff($finance);
    $s->postJson("/api/v1/commercial/admin/policies/{$seed->id}/request-approval")->assertStatus(422)->assertJsonPath('errors.code', 'policy_values_missing_for_activation');
    $s->patchJson("/api/v1/commercial/admin/policies/{$seed->id}", ['min_gross_margin_pct' => '50', 'impl_target_margin_pct' => '40', 'contingency_pct' => '10',
        'min_subscription_minor' => ['USD' => 100000], 'default_credit_validity_days' => 30])->assertOk()->assertJsonPath('data.missing', []);
    $approvalId = $s->postJson("/api/v1/commercial/admin/policies/{$seed->id}/request-approval")->assertCreated()->json('data.id');

    \App\Modules\Commercial\Support\StaffAccess::assign($finance->id, 'approve');
    $this->actingAsStaff($finance)->postJson("/api/v1/commercial/admin/approvals/{$approvalId}/decide", ['decision' => 'approved'])->assertStatus(403)->assertJsonPath('errors.code', 'four_eyes');
    $this->actingAsStaff($approver)->postJson("/api/v1/commercial/admin/approvals/{$approvalId}/decide", ['decision' => 'approved'])->assertOk();
    expect($seed->fresh()->status)->toBe('active')->and($seed->fresh()->approved_by)->toBe($approver->id);

    // an approved policy is never edited in place
    $this->actingAsStaff($finance)->patchJson("/api/v1/commercial/admin/policies/{$seed->id}", ['contingency_pct' => '5'])->assertStatus(409);
});

it('says which settings wait for the second approver, only when something does', function () {
    $this->activePolicy();
    $this->activeRateCard();
    $save = fn (array $o = []) => $this->actingAsStaff($this->staff(['manage', 'finance']))->putJson('/api/v1/commercial/admin/pricing-settings', $o + ['min_subscription' => '1000', 'min_gross_margin_pct' => '50',
        'impl_target_margin_pct' => '40', 'contingency_pct' => '10', 'max_pilot_discount_months' => 6, 'default_credit_validity_days' => 30, 'default_control' => 'admin_approval',
        'implementation_hourly_cost' => '55', 'support_hourly_cost' => '35', 'ai_costs' => ['application_review' => '1'], 'fx_rate' => '131'])->assertOk()->json('message');
    expect($save())->toBe('Saved. These settings are used from now on.')->and(Approval::count())->toBe(0)
        ->and($save(['contingency_pct' => '12']))->toBe('Saved. Waiting for approval: the price rules. The rest is used from now on.')
        ->and($save(['ai_costs' => ['application_review' => '2']]))->toBe('Saved. Waiting for approval: the AI credit rates. The rest is used from now on.');
});

it('derives a rate card from reference costs and activates it on approval', function () {
    $this->activePolicy();
    $finance = $this->staff(['finance']);
    $approver = $this->staff(['approve']);
    $this->actingAsStaff($finance)->postJson('/api/v1/commercial/admin/rate-cards/derive')->assertStatus(422)->assertJsonPath('errors.code', 'reference_costs_missing');

    $id = ActionType::where('key', 'application_review')->value('id');
    $this->actingAsStaff($finance)->patchJson("/api/v1/commercial/admin/costing/action-types/{$id}", ['reference_loaded_cost' => '0.75'])->assertOk()->assertJsonPath('data.reference_loaded_cost', '0.750000');
    $card = $this->actingAsStaff($finance)->postJson('/api/v1/commercial/admin/rate-cards/derive')->assertCreated();
    expect($card->json('data.lines.0.credits_per_unit'))->toBe('1.5000'); // 0.75 × 2.00 / 1.00

    $approval = $this->actingAsStaff($finance)->postJson('/api/v1/commercial/admin/rate-cards/'.$card->json('data.id').'/request-approval')->assertCreated()->json('data.id');
    $this->actingAsStaff($approver)->postJson("/api/v1/commercial/admin/approvals/{$approval}/decide", ['decision' => 'approved'])->assertOk();
    expect(RateCard::find($card->json('data.id'))->status)->toBe('active');
});

it('versions AI cost rates: approved rates are immutable and effective-dated', function () {
    $finance = $this->staff(['finance']);
    $r = $this->actingAsStaff($finance)->postJson('/api/v1/commercial/admin/costing/ai-cost-rates', ['provider' => 'paidco', 'model' => '*', 'unit' => 'input_token', 'unit_cost_per_million' => '0.60', 'effective_from' => '2026-12-01'])
        ->assertCreated()->assertJsonPath('data.status', 'draft');
    $rate = AiCostRate::find($r->json('data.id'));
    expect($rate->unit_cost_micros_per_million)->toBe(600000);
    $approval = $this->actingAsStaff($finance)->postJson("/api/v1/commercial/admin/costing/ai-cost-rates/{$rate->id}/request-approval")->json('data.id');
    $this->actingAsStaff($this->staff(['approve']))->postJson("/api/v1/commercial/admin/approvals/{$approval}/decide", ['decision' => 'approved'])->assertOk();
    $this->actingAsStaff($finance)->patchJson("/api/v1/commercial/admin/costing/ai-cost-rates/{$rate->id}", ['unit_cost_per_million' => '0.10'])->assertStatus(409);
});

it('requires a second approver for manual credit adjustments', function () {
    $this->activePolicy();
    $this->activeRateCard();
    $c = $this->activeContract();
    $manager = $this->staff(['manage', 'approve']);
    $approval = $this->actingAsStaff($manager)->postJson("/api/v1/commercial/admin/contracts/{$c->id}/credits/adjust", ['source' => 'goodwill', 'credits' => '50', 'reason' => 'Onboarding delay'])->assertCreated()->json('data.id');
    $this->actingAsStaff($manager)->postJson("/api/v1/commercial/admin/approvals/{$approval}/decide", ['decision' => 'approved'])->assertStatus(403);
    $this->actingAsStaff($this->staff(['approve']))->postJson("/api/v1/commercial/admin/approvals/{$approval}/decide", ['decision' => 'approved'])->assertOk();

    expect(app(\App\Modules\Commercial\Credits\CreditLedger::class)->balance($c)->available)->toBe('250.0000')
        ->and(Approval::find($approval)->decision)->toBe('approved');
});

it('writes every pricing change to the append-only audit log', function () {
    $finance = $this->staff(['finance']);
    $this->actingAsStaff($finance)->postJson('/api/v1/commercial/admin/costing/staff-rates', ['role' => 'support', 'hourly_cost' => '30', 'effective_from' => '2026-12-01'])->assertCreated();
    $log = \App\Modules\Commercial\Models\AuditLog::where('action', 'staff_rates.created')->first();
    expect($log->actor_type)->toBe('admin')->and($log->actor_id)->toBe($finance->id)
        ->and(fn () => $log->update(['action' => 'x']))->toThrow(LogicException::class);
});
