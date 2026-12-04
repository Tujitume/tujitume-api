<?php

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Commercial\Billing\InvoiceBuilder;
use App\Modules\Commercial\Credits\CreditLedger;
use App\Modules\Commercial\Credits\CreditGate;
use App\Modules\Commercial\Metering\UsageMeter;
use App\Modules\Commercial\Models\ContinuationRequest;
use App\Modules\Commercial\Money\Credits;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

beforeEach(function () {
    $this->activePolicy();
    $this->activeRateCard();
    $this->contract = $this->activeContract(['pilot_subscription_minor' => 100000, 'discount_expiry_date' => '2027-02-28']);
    $this->bundle = $this->bundleOption($this->contract);
    $this->invoice = app(InvoiceBuilder::class)->first($this->contract);
    app(UsageMeter::class)->record(['idempotency_key' => 'u1', 'organization_id' => $this->organization->id, 'program_id' => $this->program->id,
        'action_type' => 'application_review', 'units' => 1, 'status' => 'success', 'provider' => 'groq', 'model' => 'openai/gpt-oss-120b', 'tokens_in' => 900, 'tokens_out' => 100]);
});

function cmMember(int $roleId, $org): User
{
    if (! \Illuminate\Support\Facades\DB::table('roles')->where('id', $roleId)->exists()) (new \Database\Seeders\RoleSeeder())->run();
    $u = User::factory()->create(['user_type_id' => 4, 'organization_id' => $org->id]);
    OrganizationUserRole::create(['organization_id' => $org->id, 'user_id' => $u->id, 'role_id' => $roleId, 'status' => 'active']);

    return $u;
}

it('shows the plan summary with USD prices and KES below, pilot price and its exact expiry, and no internal data', function () {
    $res = $this->actingAsOrgOwner()->getJson('/api/v1/commercial/org/billing/overview')->assertOk();
    $res->assertJsonPath('data.contract.subscription.normal.display', 'USD 1,500.00')
        ->assertJsonPath('data.contract.subscription.normal.kes_display', 'KES 193,500.00')
        ->assertJsonPath('data.contract.subscription.current.display', 'USD 1,000.00')
        ->assertJsonPath('data.contract.subscription.discount_expiry_date', '2027-02-28')
        ->assertJsonPath('data.contract.control_mode.value', 'admin_approval')
        ->assertJsonPath('data.metering_only', true)->assertJsonPath('data.can_manage', true);
    $this->assertNoInternalData($res->json());
});

it('never exposes internal fields on any customer endpoint', function () {
    $u = $this->actingAsOrgOwner();
    foreach (['billing/overview', 'credits', 'usage', 'ai-status', 'bundle-options', 'continuation-requests', 'invoices', "invoices/{$this->invoice->id}", 'payments'] as $path) {
        $this->assertNoInternalData($u->getJson("/api/v1/commercial/org/{$path}")->assertOk()->json());
    }
});

it('lists credits by source with expiry and usage by program and action (credits only)', function () {
    $credits = $this->actingAsOrgOwner()->getJson('/api/v1/commercial/org/credits')->assertOk();
    $credits->assertJsonPath('data.totals.available', '198.0000')->assertJsonPath('data.by_source.0.source.value', 'included')
        ->assertJsonPath('data.payg.price_per_credit.display', 'USD 1.125');
    $usage = $this->actingAsOrgOwner()->getJson('/api/v1/commercial/org/usage')->assertOk();
    $usage->assertJsonPath('data.total_credits', '2.0000')->assertJsonPath('data.by_action.0.action_type', 'application_review')
        ->assertJsonPath('data.by_program.0.program_id', $this->program->id);
});

it('isolates tenants: another organization sees none of this billing data', function () {
    $otherOwner = User::factory()->create(['user_type_id' => 4]);
    $other = Organization::factory()->create(['owner_user_id' => $otherOwner->id]);
    $otherOwner->update(['organization_id' => $other->id]);

    $this->actingAs($otherOwner, 'sanctum')->getJson('/api/v1/commercial/org/billing/overview')->assertOk()->assertJsonPath('data.has_contract', false);
    $this->actingAs($otherOwner, 'sanctum')->getJson("/api/v1/commercial/org/invoices/{$this->invoice->id}")->assertNotFound();
    $this->actingAs($otherOwner, 'sanctum')->getJson('/api/v1/commercial/org/invoices')->assertJsonPath('data.pagination.total', 0);
    $this->actingAs($this->applicantUser, 'sanctum')->getJson('/api/v1/commercial/org/billing/overview')->assertForbidden();
});

it('lets only the account administrator change controls; a viewer is refused', function () {
    $viewer = cmMember(10003, $this->organization);
    $this->actingAs($viewer, 'sanctum')->getJson('/api/v1/commercial/org/billing/overview')->assertOk()->assertJsonPath('data.can_manage', false);
    $this->actingAs($viewer, 'sanctum')->patchJson('/api/v1/commercial/org/controls', ['control_mode' => 'hard_stop'])->assertForbidden()->assertJsonPath('errors.code', 'not_account_admin');

    $admin = cmMember(10001, $this->organization);
    $this->actingAs($admin, 'sanctum')->patchJson('/api/v1/commercial/org/controls', ['control_mode' => 'capped_payg'])->assertStatus(422)->assertJsonPath('errors.code', 'cap_required');
    $this->actingAs($admin, 'sanctum')->patchJson('/api/v1/commercial/org/controls', ['control_mode' => 'auto_recharge'])->assertStatus(422)->assertJsonPath('errors.code', 'auto_recharge_unavailable');
    $this->actingAs($admin, 'sanctum')->patchJson('/api/v1/commercial/org/controls', ['control_mode' => 'capped_payg', 'monthly_cap_minor' => 50000])
        ->assertOk()->assertJsonPath('data.contract.control_mode.value', 'capped_payg')->assertJsonPath('data.contract.monthly_cap.display', 'USD 500.00');
    expect(\App\Modules\Commercial\Models\AuditLog::where('action', 'contract.controls_changed')->where('actor_id', $admin->id)->exists())->toBeTrue();
});

it('buys a bundle: an issued invoice; credits arrive only when it is paid', function () {
    $res = $this->actingAsOrgOwner()->postJson("/api/v1/commercial/org/bundle-options/{$this->bundle->id}/purchase")->assertCreated();
    $res->assertJsonPath('data.invoice.status.value', 'issued')->assertJsonPath('data.invoice.total.display', 'USD 200.00');
    expect(app(CreditLedger::class)->balance($this->contract)->available)->toBe('198.0000');

    $invoice = \App\Modules\Commercial\Models\Invoice::find($res->json('data.invoice.id'));
    $finance = $this->staff(['finance']);
    $this->actingAsStaff($finance)->postJson("/api/v1/commercial/admin/invoices/{$invoice->id}/payments", ['amount_minor' => 20000, 'method' => 'bank', 'reference' => 'BANK-1'])->assertCreated();
    expect($invoice->fresh()->status)->toBe('paid')->and(app(CreditLedger::class)->balance($this->contract)->available)->toBe('398.0000');
});

it('approves a continuation request with a bundle or limited PAYG; non-admins cannot', function () {
    config(['commercial.enforcement' => 'enforce']);
    $this->invoice->update(['status' => 'paid', 'amount_paid_minor' => $this->invoice->total_minor]); // before, only the starter credits
    app(CreditLedger::class)->consume($this->contract, Credits::of('198'), 'drain');
    app(CreditGate::class)->authorize($this->organization->id, 'application_review', 1);
    $req = ContinuationRequest::where('contract_id', $this->contract->id)->where('status', 'open')->firstOrFail();

    $viewer = cmMember(10003, $this->organization);
    $this->actingAs($viewer, 'sanctum')->postJson("/api/v1/commercial/org/continuation-requests/{$req->id}/approve", ['type' => 'payg_continuation', 'approved_up_to_minor' => 1000])->assertForbidden();

    $this->actingAsOrgOwner()->getJson('/api/v1/commercial/org/ai-status')->assertJsonPath('data.paused', true)->assertJsonPath('data.open_continuation_request_id', $req->id);
    $this->actingAsOrgOwner()->postJson("/api/v1/commercial/org/continuation-requests/{$req->id}/approve", ['type' => 'payg_continuation', 'approved_up_to_minor' => 1000, 'valid_days' => 5])
        ->assertOk()->assertJsonPath('data.request.status.value', 'approved');
    $this->actingAsOrgOwner()->postJson("/api/v1/commercial/org/continuation-requests/{$req->id}/approve", ['type' => 'payg_continuation', 'approved_up_to_minor' => 1000])
        ->assertStatus(409)->assertJsonPath('errors.code', 'request_not_open');
    $this->actingAsOrgOwner()->getJson('/api/v1/commercial/org/ai-status')->assertJsonPath('data.paused', false);
});

it('returns a temporary signed PDF link for an invoice and refuses unsigned downloads', function () {
    $url = $this->actingAsOrgOwner()->getJson("/api/v1/commercial/org/invoices/{$this->invoice->id}/pdf")->assertOk()->json('data.url');
    $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get("/api/v1/public/commercial/files/invoice/{$this->invoice->id}")->assertForbidden();
});
