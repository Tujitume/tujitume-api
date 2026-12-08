<?php

use App\Models\Misc\Setting;
use App\Modules\Commercial\Billing\InvoiceBuilder;
use App\Modules\Commercial\Credits\CreditLedger;
use App\Modules\Commercial\Models\Payment;
use App\Service\LiprMpesa\LiprCallback;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

beforeEach(function () {
    $this->activePolicy();
    $this->activeRateCard();
    $this->contract = $this->activeContract();
    $this->invoice = app(InvoiceBuilder::class)->bundle($this->contract, $this->bundleOption($this->contract, '200', 20001), 'mpesa'); // USD 200.01
    Setting::updateOrCreate(['key' => 'platform_lipr_wallet'], ['value' => 'tujitume']);
    config(['services.lipr.base_path' => 'https://lipr.test', 'services.lipr.callback_secret' => 'secret', 'app.api_url' => 'https://api.test/api']);
    Http::fake([
        'lipr.test/partners/v1/auth/token' => Http::response(['data' => ['accessToken' => 'tok']]),
        'lipr.test/partners/v1/payments/mobile-money/stk' => Http::response(['success' => true, 'data' => [['success' => true, 'reference' => 'REF-123']]]),
    ]);
});

function cmMpesaCallback(string $reference, string $status, $amount): \Illuminate\Testing\TestResponse
{
    $path = '/api/lipr-callback/commercial';

    return test()->postJson($path.'?sig='.LiprCallback::signature($path), ['transaction' => ['reference' => $reference, 'id' => 'TX1', 'transactionStatus' => $status, 'amount' => $amount]]);
}

it('pushes an STK for the invoice to Tujitume\'s wallet with a dedicated signed callback, KES rounded up', function () {
    $res = $this->actingAsOrgOwner()->postJson('/api/v1/commercial/org/payments/mpesa/initiate', ['invoice_id' => $this->invoice->id, 'phone' => '0712345678'])->assertCreated();

    // 200.01 USD × 129 = 25,801.29 → 25,802 KES
    $res->assertJsonPath('data.amount_kes', '25802')->assertJsonPath('data.status.value', 'pending');
    Http::assertSent(function ($r) {
        if (! str_ends_with($r->url(), '/partners/v1/payments/mobile-money/stk')) return false;

        return $r['wallet'] === 'tujitume' && $r['recipients'][0] === ['amount' => 25802, 'account' => '254712345678']
            && str_contains($r['resultUrl'], '/lipr-callback/commercial?sig=');
    });
});

it('marks the invoice paid on a successful signed callback, allots the bundle once, and ignores repeats', function () {
    $this->actingAsOrgOwner()->postJson('/api/v1/commercial/org/payments/mpesa/initiate', ['invoice_id' => $this->invoice->id, 'phone' => '254712345678'])->assertCreated();
    cmMpesaCallback('REF-123', 'Successful', 25802)->assertOk();
    cmMpesaCallback('REF-123', 'Successful', 25802)->assertOk();

    expect($this->invoice->fresh()->status)->toBe('paid')->and(Payment::first()->status)->toBe('succeeded')
        ->and(app(CreditLedger::class)->balance($this->contract)->available)->toBe('400.0000');
    $this->actingAsOrgOwner()->getJson('/api/v1/commercial/org/payments/'.Payment::first()->id.'/status')->assertOk()->assertJsonPath('data.status.value', 'succeeded');
});

it('fails the payment when less than the amount due arrives', function () {
    $this->actingAsOrgOwner()->postJson('/api/v1/commercial/org/payments/mpesa/initiate', ['invoice_id' => $this->invoice->id, 'phone' => '0712345678']);
    cmMpesaCallback('REF-123', 'Successful', 100)->assertOk();
    expect(Payment::first()->status)->toBe('failed')->and($this->invoice->fresh()->status)->toBe('issued');
});

it('refuses unsigned callbacks and non-admin payers', function () {
    $this->postJson('/api/lipr-callback/commercial', ['transaction' => ['reference' => 'REF-123', 'transactionStatus' => 'Successful']])->assertForbidden();
    if (! \Illuminate\Support\Facades\DB::table('roles')->where('id', 10003)->exists()) (new \Database\Seeders\RoleSeeder())->run();
    $viewer = \App\Models\Auth\User::factory()->create(['user_type_id' => 4, 'organization_id' => $this->organization->id]);
    \App\Models\Auth\OrganizationUserRole::create(['organization_id' => $this->organization->id, 'user_id' => $viewer->id, 'role_id' => 10003, 'status' => 'active']);
    $this->actingAs($viewer, 'sanctum')->postJson('/api/v1/commercial/org/payments/mpesa/initiate', ['invoice_id' => $this->invoice->id, 'phone' => '0712345678'])->assertForbidden();
});

it('refuses the LIPR sandbox when live payments are required, so nothing is approved without a real prompt', function () {
    config(['services.lipr.base_path' => 'https://api.sandbox.lipr.io', 'commercial.mpesa.allow_sandbox' => false]);
    $this->actingAsOrgOwner()->postJson('/api/v1/commercial/org/payments/mpesa/initiate', ['invoice_id' => $this->invoice->id, 'phone' => '0712345678'])
        ->assertStatus(502)->assertJsonPath('errors.code', 'mpesa_unavailable');
    Http::assertNothingSent();
    expect(Payment::count())->toBe(0);
});

it('waits while the prompt is open, and ends the payment when it times out or is cancelled on the phone', function () {
    $this->actingAsOrgOwner()->postJson('/api/v1/commercial/org/payments/mpesa/initiate', ['invoice_id' => $this->invoice->id, 'phone' => '0712345678'])->assertCreated();
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/mobile-money/stk') && str_contains($r['timeoutUrl'], '/lipr-callback/commercial?sig='));

    cmMpesaCallback('REF-123', 'Pending', 0)->assertOk();
    expect(Payment::first()->status)->toBe('pending');
    cmMpesaCallback('REF-123', 'Timeout', 0)->assertOk();
    expect(Payment::first()->status)->toBe('failed')->and(Payment::first()->failure_reason)->toBe('The M-Pesa prompt was not answered in time.')
        ->and($this->invoice->fresh()->status)->toBe('issued');

    // a new try, cancelled on the phone
    Payment::query()->update(['created_at' => now()->subMinutes(3), 'reference' => 'REF-OLD']);
    $this->actingAsOrgOwner()->postJson('/api/v1/commercial/org/payments/mpesa/initiate', ['invoice_id' => $this->invoice->id, 'phone' => '0712345678'])->assertCreated();
    cmMpesaCallback('REF-123', 'Cancelled', 0)->assertOk();
    expect(Payment::latest('id')->first()->failure_reason)->toBe('The payment was cancelled on the phone.');
});
