<?php

use App\Models\Auth\User;
use App\Models\DemoRequest;
use App\Models\Organizations\Organization;
use App\Models\ProgramRegistrationInvite;
use App\Modules\Commercial\Billing\PaymentRecorder;
use App\Modules\Commercial\Models\Allotment;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\Payment;
use App\Modules\Commercial\Models\Proposal;
use App\Modules\Commercial\Pricing\ContractService;
use App\Modules\Commercial\Pricing\CustomerAccount;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

// A demo customer accepts a proposal, pays the first invoice from the emailed link without signing in, and only then
// gets the link to open the full account, which takes over the contract (owner, 2026-12-08: no account until payment).
beforeEach(function () {
    Mail::fake();
    $this->staffRates();
    $this->activePolicy();
    $this->activeRateCard();
    $this->demoUser = User::factory()->create(['user_type_id' => 4, 'email' => 'owner@siti.test']);
    $this->demoOrg = Organization::factory()->create(['name' => 'Siti', 'owner_user_id' => $this->demoUser->id, 'is_trial' => true]);
    $this->demoUser->forceFill(['organization_id' => $this->demoOrg->id])->save();
    $this->demo = DemoRequest::create(['name' => 'Siti Owner', 'org' => 'Siti', 'email' => 'owner@siti.test', 'status' => DemoRequest::STATUS_TRIAL_ACTIVE,
        'trial_user_id' => $this->demoUser->id, 'trial_organization_id' => $this->demoOrg->id, 'trial_started_at' => now()->subDays(2), 'trial_expires_at' => now()->addDays(5)]);
    $this->lead = Lead::create(['reference' => 'LEAD-PF-1', 'source' => 'start_pilot', 'org_name' => 'Siti', 'contact_name' => 'Siti Owner', 'contact_email' => 'owner@siti.test', 'status' => 'accepted']);
    $this->proposal = Proposal::create(['lead_id' => $this->lead->id, 'number' => 'PROP-PF-1', 'version' => 1, 'status' => 'accepted', 'currency' => 'USD', 'billing_period' => 'monthly',
        'control_mode' => 'admin_approval', 'credit_terms' => ['usage_period' => 'monthly', 'rollover' => false, 'validity_days' => 31], 'accepted_at' => now(), 'review_after_days' => 60]);
    $this->api = '/api/v1/commercial/admin';
    $this->actingAsStaff($this->staff(['manage']));
});

it('sends no sign-up link on acceptance and refuses one before the first invoice is paid', function () {
    expect(app(CustomerAccount::class)->inviteOnAcceptance($this->lead))->toContain('first invoice is paid');
    expect(ProgramRegistrationInvite::count())->toBe(0);
    expect(fn () => app(CustomerAccount::class)->invite($this->lead))->toThrow(DomainException::class);
});

it('launches without an account, is paid from the link, then opens the account and moves the contract to it', function () {
    $id = $this->postJson("{$this->api}/contracts", ['proposal_id' => $this->proposal->id, 'start_date' => now()->toDateString()])->assertCreated()->json('data.id');
    Contract::whereKey($id)->update(['billing_email' => 'owner@siti.test']);
    $contract = Contract::find($id);

    $item = collect(app(ContractService::class)->checklist($contract))->firstWhere('key', 'organization_linked');
    expect($item['ok'])->toBeTrue()->and($item['pay_first'] ?? false)->toBeTrue();

    $this->postJson("{$this->api}/contracts/{$id}/launch")->assertOk();
    $invoice = Invoice::where('contract_id', $id)->where('kind', 'first')->firstOrFail();
    expect($invoice->organization_id)->toBeNull()->and($invoice->pay_token)->not->toBeNull();
    expect(Allotment::where('contract_id', $id)->exists())->toBeFalse(); // credits wait for the account

    // Their request page (outside the dashboard) shows the invoice to pay
    $shown = app(\App\Modules\Commercial\Intake\CustomerRequests::class);
    $this->lead->update(['account_user_id' => $this->demoUser->id, 'status' => 'launched']);
    $row = (new ReflectionMethod($shown, 'row'))->invoke($shown, 'pilot', $this->lead->fresh());
    expect($row['first_invoice']['paid'])->toBeFalse()->and($row['first_invoice']['url'])->toContain('/invoice/'.$invoice->pay_token);

    // The customer opens the emailed link: no sign-in
    auth()->logout();
    $this->getJson("/api/v1/public/commercial/invoices/{$invoice->pay_token}")->assertOk()
        ->assertJsonPath('data.opens_account', true)->assertJsonPath('data.invoice.number', $invoice->number);
    $this->getJson('/api/v1/public/commercial/invoices/'.str_repeat('x', 48))->assertNotFound();

    // Paid (the M-Pesa callback ends here)
    $payment = Payment::create(['invoice_id' => $invoice->id, 'organization_id' => null, 'method' => 'mpesa', 'status' => 'pending',
        'amount_minor' => $invoice->total_minor, 'currency' => $invoice->currency, 'reference' => 'PF-1']);
    app(PaymentRecorder::class)->succeed($payment);
    expect($invoice->fresh()->status)->toBe('paid');
    $invite = ProgramRegistrationInvite::whereRaw('LOWER(email) = ?', ['owner@siti.test'])->whereNull('revoked_at')->latest('id')->first();
    expect($invite)->not->toBeNull();

    // Signs up (the demo is replaced): the contract, invoice and payment move to the new organization; credits start
    $this->demoUser->forceFill(['email' => 'gone@siti.test'])->save(); // the demo gives up the address
    $user = User::factory()->create(['user_type_id' => 4, 'email' => 'owner@siti.test']);
    $full = Organization::factory()->create(['name' => 'Siti', 'owner_user_id' => $user->id]);
    $user->forceFill(['organization_id' => $full->id])->save();
    $invite->update(['used_at' => now(), 'registered_user_id' => $user->id]);
    app(ContractService::class)->linkAfterSignUp($user->fresh());

    expect(Contract::find($id)->organization_id)->toBe($full->id)
        ->and($invoice->fresh()->organization_id)->toBe($full->id)
        ->and($payment->fresh()->organization_id)->toBe($full->id)
        ->and($this->lead->fresh()->organization_id)->toBe($full->id);
});

it('pays from the link as real money even while the demo user is signed in on that browser', function () {
    $id = $this->postJson("{$this->api}/contracts", ['proposal_id' => $this->proposal->id, 'start_date' => now()->toDateString()])->assertCreated()->json('data.id');
    Contract::whereKey($id)->update(['billing_email' => 'owner@siti.test']);
    $this->postJson("{$this->api}/contracts/{$id}/launch")->assertOk();
    $invoice = Invoice::where('contract_id', $id)->where('kind', 'first')->firstOrFail();
    Invoice::query()->toBase()->where('id', $invoice->id)->update(['total_minor' => 30000]);

    $token = $this->demoUser->createToken('main')->plainTextToken;
    $this->app['auth']->forgetGuards();
    $response = $this->withToken($token)->postJson("/api/v1/public/commercial/invoices/{$invoice->pay_token}/mpesa", ['phone' => '0712345678']);
    // M-Pesa is not set up in tests; what matters is that it is never refused as demo test money
    expect((string) $response->json('message'))->not->toContain('demo account');
});

it('closes the demo once paid, keeps the sign-up link on the invoice page and fills the form from what is known', function () {
    $this->demoOrg->forceFill(['phone' => '+254711000111', 'website' => 'https://siti.test', 'country' => 'KE', 'city' => 'Mombasa', 'organization_type' => 'cooperative',
        'focus_sectors' => ['Agriculture'], 'description' => 'Jewellery cooperative'])->save();
    $this->demoUser->forceFill(['password' => bcrypt('Secret123'), 'first_name' => 'Siti', 'last_name' => 'Owner'])->save();
    \DB::table('workspaces')->insert(['organization_id' => $this->demoOrg->id, 'name' => 'Other Siti', 'slug' => 'siti', 'subdomain' => 'siti', 'created_at' => now(), 'updated_at' => now()]);
    $this->lead->update(['account_user_id' => $this->demoUser->id, 'country' => 'Kenya']);
    $id = $this->postJson("{$this->api}/contracts", ['proposal_id' => $this->proposal->id, 'start_date' => now()->toDateString()])->assertCreated()->json('data.id');
    Contract::whereKey($id)->update(['billing_email' => 'owner@siti.test']);
    $this->postJson("{$this->api}/contracts/{$id}/launch")->assertOk();
    $invoice = Invoice::where('contract_id', $id)->where('kind', 'first')->firstOrFail();
    auth()->logout();

    // Not paid yet: the demo still works and the page offers no account
    $this->postJson("/api/v1/public/commercial/invoices/{$invoice->pay_token}/account")->assertStatus(409)->assertJsonPath('errors.code', 'not_paid_yet');
    expect(\App\Modules\Commercial\Intake\DemoPaid::invoiceFor($this->demoUser))->toBeNull();

    $payment = Payment::create(['invoice_id' => $invoice->id, 'organization_id' => null, 'method' => 'mpesa', 'status' => 'pending',
        'amount_minor' => $invoice->total_minor, 'currency' => $invoice->currency, 'reference' => 'PF-2']);
    app(PaymentRecorder::class)->succeed($payment);

    // The emailed link lasts until the account is made, and the invoice page gives the same one
    $invite = ProgramRegistrationInvite::whereNull('revoked_at')->latest('id')->firstOrFail();
    expect($invite->expires_at->gt(now()->addDays(300)))->toBeTrue();
    $this->getJson("/api/v1/public/commercial/invoices/{$invoice->pay_token}")->assertOk()->assertJsonPath('data.account', 'create');
    $url = $this->postJson("/api/v1/public/commercial/invoices/{$invoice->pay_token}/account")->assertOk()->json('data.url');
    expect($url)->toBe($invite->url());
    expect(ProgramRegistrationInvite::whereNull('revoked_at')->count())->toBe(1);

    // The demo is closed: signing in (or a session still open) goes to the paid invoice
    $this->app['auth']->shouldUse('web');
    $this->postJson('/api/v1/login', ['email' => 'owner@siti.test', 'password' => 'Secret123', 'browserLoginCheck' => true])
        ->assertJsonPath('code', 'demo_paid')->assertJsonPath('invoice_path', '/invoice/'.$invoice->pay_token);
    $this->app['auth']->forgetGuards();
    $token = $this->demoUser->createToken('main')->plainTextToken;
    $this->withToken($token)->getJson('/api/v1/programs/organization-wallet')->assertStatus(403)->assertJsonPath('code', 'demo_paid');
    $this->app['auth']->forgetGuards();

    // The sign-up form starts from their demo and request
    $plain = \Illuminate\Support\Str::after($url, 'invite=');
    $this->withHeaders(['Authorization' => ''])->getJson("/api/v1/program-invites/{$plain}")->assertOk()
        ->assertJsonPath('data.first_name', 'Siti')->assertJsonPath('data.password_set', true)
        ->assertJsonPath('data.prefill.organizationName', 'Siti')->assertJsonPath('data.prefill.organizationType', 'cooperative')
        ->assertJsonPath('data.prefill.orgPhone', '+254711000111')->assertJsonPath('data.prefill.country', 'KE')
        ->assertJsonPath('data.prefill.city', 'Mombasa')->assertJsonPath('data.prefill.focusSectors', ['Agriculture'])
        ->assertJsonPath('data.prefill.missionStatement', 'Jewellery cooperative')
        ->assertJsonPath('data.prefill.workspaceSlug', 'siti-2'); // "siti" is the other account's address
});
