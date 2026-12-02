<?php

use App\Modules\Commercial\Billing\InvoiceBuilder;
use App\Modules\Commercial\Models\Lead;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

beforeEach(function () {
    $this->staffRates();
    $this->activePolicy();
    $this->activeRateCard();
    $this->lead = Lead::create(['reference' => 'LEAD-S-1', 'source' => 'start_pilot', 'org_name' => 'Smoke', 'contact_name' => 'A', 'contact_email' => 'a@smoke.org', 'status' => 'costing']);
    $this->admin = $this->staff(['manage', 'approve', 'finance']);
});

/** What the console's calculator form sends (blank fields arrive as null or empty). */
function cmConsolePayload(array $o = []): array
{
    return array_replace([
        'lead_id' => test()->lead->id, 'currency' => 'USD', 'billing_period' => 'monthly', 'pilot_start' => '2026-12-01', 'pilot_end' => '2027-06-01',
        'implementation' => ['hours' => [['role' => 'implementation', 'hours' => '30']]], 'implementation_fee_minor' => 250000,
        'subscription' => ['proposed_minor' => 150000, 'pilot_minor' => 100000, 'discount_expiry_date' => '2027-03-01', 'pilot_start' => '2026-12-01', 'included_credits' => '200',
            'support_hours_per_month' => [['role' => 'support', 'hours' => '4']], 'drivers' => ['applications' => 800, 'documents' => 2400, 'users' => 10, 'programs' => 1]],
        'bundles' => [['name' => '200 credits', 'credits' => '200', 'factor' => '2.00', 'validity_days' => 90]], 'control_mode' => 'admin_approval', 'monthly_cap_minor' => null,
        'credit_terms' => ['usage_period' => 'monthly', 'validity_days' => 30, 'rollover' => false],
        'ai' => ['scenarios' => ['normal' => ['application_review' => 100], 'high' => ['application_review' => 200], 'exceptional' => ['application_review' => 400]]],
        'custom_development' => [], 'integrations' => [], 'content' => ['pilot_scope' => 'x'], 'commitment' => null,
        'concessions' => [['violation_code' => 'pilot_discount', 'reason' => 'Lighthouse', 'expires_at' => '2027-03-01', 'strategic_reason' => null]],
    ], $o);
}

it('opens every admin GET endpoint without a server error', function () {
    $this->actingAsStaff($this->admin);
    $id = $this->postJson('/api/v1/commercial/admin/proposals', cmConsolePayload())->assertCreated()->json('data.id');
    $contract = $this->activeContract(['proposal_id' => $id, 'lead_id' => $this->lead->id]);
    $invoice = app(InvoiceBuilder::class)->first($contract);
    $ids = ['lead' => $this->lead->id, 'proposal' => $id, 'contract' => $contract->id, 'invoice' => $invoice->id];
    $n = 0;
    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/commercial/admin') || ! in_array('GET', $route->methods(), true)) continue;
        $kinds = str_contains($route->uri(), '{kind}') ? ['cost-items', 'staff-rates', 'ai-cost-rates', 'allocation-rules', 'action-types'] : [null];
        foreach ($kinds as $kind) {
            $uri = preg_replace_callback('/\{(\w+)\}/', fn ($m) => $m[1] === 'kind' ? $kind : $ids[$m[1]], $route->uri());
            expect($this->getJson('/'.$uri)->status())->toBe(200, $uri);
            $n++;
        }
    }
    expect($n)->toBeGreaterThan(25);
    $this->postJson("/api/v1/commercial/admin/contracts/{$contract->id}/renewal-draft")->assertCreated();
    $this->postJson('/api/v1/commercial/admin/credits/reconcile')->assertOk();
    foreach (['leads', 'reports/margin', 'reports/usage-classes', 'reports/evidence'] as $csv) $this->get("/api/v1/commercial/admin/{$csv}?export=csv")->assertOk();
});

it('calculates with what the form sends: full, half filled, decimals', function (array $override) {
    $this->actingAsStaff($this->admin)->postJson('/api/v1/commercial/admin/calculator/run', cmConsolePayload($override))->assertOk()->assertJsonStructure(['data' => ['factors', 'violations']]);
})->with([
    'full' => [[]],
    'half filled' => [['implementation_fee_minor' => null, 'subscription' => ['proposed_minor' => null, 'pilot_minor' => null, 'included_credits' => '0', 'drivers' => []], 'implementation' => ['hours' => []], 'bundles' => [], 'control_mode' => null, 'ai' => ['scenarios' => []], 'concessions' => [], 'pilot_start' => null, 'pilot_end' => null]],
    'decimal numbers' => [['ai' => ['scenarios' => ['normal' => ['application_review' => 10.5]]], 'subscription' => ['proposed_minor' => 150000, 'included_credits' => '200.5', 'drivers' => ['applications' => 1.5]]]],
]);

it('answers 422, not a server error, when the input is not a number', function (array $override) {
    $this->actingAsStaff($this->admin)->postJson('/api/v1/commercial/admin/calculator/run', cmConsolePayload($override))->assertStatus(422);
})->with([
    'hours' => [['implementation' => ['hours' => [['role' => 'implementation', 'hours' => 'abc']]]]],
    'support hours' => [['subscription' => ['proposed_minor' => 1, 'support_hours_per_month' => [['role' => 'support', 'hours' => 'abc']]]]],
    'cost components' => [['cost_components' => ['direct_provider' => 'abc']]],
]);
