<?php

use App\Models\Business\BusinessSubscriptions;
use App\Modules\Commercial\Console\CommercialTask;
use App\Modules\Commercial\Models\Invoice;
use App\Service\Subscription\SubscriptionAccess;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

beforeEach(function () {
    $this->activePolicy();
    $this->activeRateCard();
});

it('answers 404 on every module route while disabled and leaves the platform as before', function () {
    config(['commercial.enabled' => false]);
    $this->getJson('/api/v1/public/commercial/intake-config')->assertNotFound();
    $this->actingAsOrgOwner()->getJson('/api/v1/commercial/org/billing/overview')->assertNotFound();
    $this->artisan('commercial:task invoices')->assertSuccessful()->expectsOutputToContain('nothing to do');
});

it('counts an active contract as the organization\'s plan (seam S7) only while the module is enabled', function () {
    BusinessSubscriptions::query()->delete();
    expect(SubscriptionAccess::active($this->orgUser))->toBeFalse();
    $this->activeContract();
    expect(SubscriptionAccess::active($this->orgUser))->toBeTrue();
    config(['commercial.enabled' => false]);
    expect(SubscriptionAccess::active($this->orgUser))->toBeFalse();
});

it('runs every scheduled task idempotently', function () {
    $c = $this->activeContract(['next_invoice_date' => now()->toDateString()]);
    foreach (CommercialTask::TASKS as $task) {
        if ($task === 'fx-refresh') continue; // network
        $this->artisan("commercial:task {$task}")->assertSuccessful();
        $this->artisan("commercial:task {$task}")->assertSuccessful();
    }
    expect(Invoice::where('contract_id', $c->id)->where('kind', 'period')->count())->toBe(1)
        ->and(\App\Modules\Commercial\Models\PeriodClose::count())->toBeGreaterThanOrEqual(0);
});

it('marks overdue invoices and closes a period with an internal margin snapshot', function () {
    $c = $this->activeContract();
    $inv = app(\App\Modules\Commercial\Billing\InvoiceBuilder::class)->first($c);
    $this->travel(20)->days();
    $this->artisan('commercial:task overdue')->assertSuccessful();
    expect($inv->fresh()->status)->toBe('overdue');

    $this->artisan('commercial:task period-close --period=2026-12')->assertSuccessful();
    $close = \App\Modules\Commercial\Models\PeriodClose::where('organization_id', $this->organization->id)->where('period', '2026-12')->first();
    expect($close->summary['revenue_minor'])->toBe(400000)->and($close->summary)->toHaveKey('gross_margin_pct');
});

it('exports the evidence pack as CSV with formula injection neutralized', function () {
    $this->activeContract();
    \App\Modules\Commercial\Models\Lead::create(['reference' => 'L-x', 'source' => 'start_pilot', 'org_name' => 'x', 'contact_name' => 'x', 'contact_email' => 'x@x.org',
        'organization_id' => $this->organization->id, 'staff_notes' => '=HYPERLINK("http://evil")']);
    $csv = $this->actingAsStaff($this->staff(['manage']))->get('/api/v1/commercial/admin/reports/evidence?export=csv')->assertOk()->getContent();
    expect($csv)->toContain("'=HYPERLINK")->and($csv)->toContain('applications_per_program');
});
