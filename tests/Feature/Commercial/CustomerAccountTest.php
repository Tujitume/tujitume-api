<?php

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\ProgramRegistrationInvite;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\Proposal;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

beforeEach(function () {
    Mail::fake();
    $this->staffRates();
    $this->activePolicy();
    $this->activeRateCard();
    $this->lead = Lead::create(['reference' => 'LEAD-C-1', 'source' => 'start_pilot', 'org_name' => 'New Org', 'contact_name' => 'Jo', 'contact_email' => 'jo@neworg.org', 'status' => 'accepted']);
    $this->proposal = Proposal::create(['lead_id' => $this->lead->id, 'number' => 'PROP-C-1', 'version' => 1, 'status' => 'accepted', 'currency' => 'USD', 'billing_period' => 'monthly',
        'control_mode' => 'admin_approval', 'credit_terms' => ['usage_period' => 'monthly', 'rollover' => false, 'validity_days' => 31], 'accepted_at' => now(), 'review_after_days' => 60]);
    $this->api = '/api/v1/commercial/admin';
    $this->actingAsStaff($this->staff(['manage']));
});

function cmRegister(): Organization
{
    $user = User::factory()->create(['user_type_id' => 4, 'email' => 'jo@neworg.org']);
    $org = Organization::factory()->create(['name' => 'New Org', 'owner_user_id' => $user->id]);
    $user->forceFill(['organization_id' => $org->id])->save();

    return $org;
}

it('opens the account when staff send the link, links its organization to the contract by itself and launches', function () {
    $id = $this->postJson("{$this->api}/contracts", ['proposal_id' => $this->proposal->id, 'start_date' => '2026-12-01'])->assertCreated()->json('data.id');
    $this->getJson("{$this->api}/contracts/{$id}")->assertOk()->assertJsonPath('data.customer.organization', null);
    $this->postJson("{$this->api}/contracts/{$id}/launch")->assertStatus(422);
    $this->postJson("{$this->api}/contracts/{$id}/credits/adjust", ["source" => "goodwill", "credits" => "5", "reason" => "x"])->assertStatus(422)->assertJsonPath("errors.code", "organization_not_linked");

    $this->postJson("{$this->api}/leads/{$this->lead->id}/invite")->assertOk()->assertJsonPath('data.account.email', 'jo@neworg.org')->assertJsonPath('data.account.claimed', false);
    expect(collect(CommercialNotifier::$sent)->pluck('event')->all())->toContain('commercial.account_ready')->and(ProgramRegistrationInvite::count())->toBe(0);
    $org = Organization::where('email', 'jo@neworg.org')->first();
    expect($org->name)->toBe('New Org')->and(User::where('email', 'jo@neworg.org')->value('organization_id'))->toBe($org->id);

    $this->getJson("{$this->api}/contracts/{$id}")->assertJsonPath('data.customer.organization.id', $org->id);
    $this->getJson("{$this->api}/organizations?q=jo@neworg")->assertOk()->assertJsonPath('data.0.id', $org->id);
    $this->postJson("{$this->api}/contracts/{$id}/launch")->assertOk()->assertJsonPath('data.status.value', 'active');
    $this->getJson("{$this->api}/contracts/{$id}")->assertOk();
    expect(\App\Modules\Commercial\Models\Balance::where('contract_id', $id)->value('organization_id'))->toBe($org->id);

    $this->patchJson("{$this->api}/contracts/{$id}", ['organization_id' => $this->organization->id])->assertStatus(422)->assertJsonPath('errors.code', 'organization_locked');
    // sending it again opens no second account
    $this->postJson("{$this->api}/leads/{$this->lead->id}/invite")->assertOk();
    expect(User::where('email', 'jo@neworg.org')->count())->toBe(1)->and(Organization::where('email', 'jo@neworg.org')->count())->toBe(1);
});

it('links the organization by itself when the customer registered first, never a trial one', function () {
    $org = cmRegister();
    $org->forceFill(['is_trial' => true])->save();
    $this->getJson("{$this->api}/leads/{$this->lead->id}")->assertJsonPath('data.customer.organization', null);
    $org->forceFill(['is_trial' => false])->save();
    $id = $this->postJson("{$this->api}/contracts", ['proposal_id' => $this->proposal->id])->assertCreated()->json('data.id');
    expect(Contract::find($id)->organization_id)->toBe($org->id);
});

it('explains when the contact email already belongs to another kind of account', function () {
    User::factory()->create(['user_type_id' => 1, 'email' => 'jo@neworg.org']);
    $this->postJson("{$this->api}/leads/{$this->lead->id}/invite")->assertStatus(409)->assertJsonPath('errors.code', 'email_in_use');
    expect(ProgramRegistrationInvite::count())->toBe(0);
});

it('emails the sign-up link by itself when the customer accepts, and never breaks the acceptance', function () {
    $this->proposal->update(['status' => 'superseded']);
    $sent = fn (string $n, string $token) => Proposal::create(['lead_id' => $this->lead->id, 'number' => $n, 'version' => 1, 'status' => 'sent', 'currency' => 'USD', 'billing_period' => 'monthly', 'share_token' => $token, 'sent_at' => now()]);
    $accept = fn (string $token) => $this->postJson("/api/v1/public/commercial/proposals/{$token}/accept", ['name' => 'Jo', 'email' => 'jo@neworg.org', 'agree' => true])->assertOk()->assertJsonPath('data.status.value', 'accepted');

    $links = fn () => collect(CommercialNotifier::$sent)->where('event', 'commercial.account_ready')->count();

    $sent('PROP-C-2', str_repeat('a', 40));
    $accept(str_repeat('a', 40));
    $org = Organization::where('email', 'jo@neworg.org')->first();
    expect($links())->toBe(1)->and($org)->not->toBeNull()
        ->and(Contract::where('organization_id', $org->id)->where('status', 'pending')->count())->toBe(1); // prepared by itself, linked to the account

    User::where('email', 'jo@neworg.org')->update(['password' => 'x']); // the account is in use: accepted, no second link
    $sent('PROP-C-3', str_repeat('b', 40));
    $accept(str_repeat('b', 40));
    expect($links())->toBe(1);

    User::where('email', 'jo@neworg.org')->update(['user_type_id' => 1]); // the link cannot be sent: still accepted
    $this->lead->update(['account_user_id' => null, 'organization_id' => null]);
    $sent('PROP-C-4', str_repeat('c', 40));
    $accept(str_repeat('c', 40));
    expect($links())->toBe(1);
});

it('gives a demo customer the link to their real organization only once the first invoice is paid', function () {
    $user = User::factory()->create(['user_type_id' => 4, 'email' => 'jo@neworg.org']);
    $demo = Organization::factory()->create(['name' => 'New Org', 'owner_user_id' => $user->id, 'is_trial' => true]);
    $user->forceFill(['organization_id' => $demo->id])->save();
    \App\Models\DemoRequest::create(['name' => 'Jo', 'org' => 'New Org', 'email' => 'jo@neworg.org', 'request_type' => 'demo', 'status' => 'trial_active', 'trial_organization_id' => $demo->id, 'trial_user_id' => $user->id, 'trial_expires_at' => now()->addDays(3)]);

    // Not before payment (owner, 2026-12-08: no account until payment)
    $this->postJson("{$this->api}/leads/{$this->lead->id}/invite")->assertStatus(409);
    expect(ProgramRegistrationInvite::where('email', 'jo@neworg.org')->count())->toBe(0);

    $contract = Contract::create(['lead_id' => $this->lead->id, 'proposal_id' => $this->proposal->id, 'status' => 'active', 'currency' => 'USD', 'billing_period' => 'monthly', 'start_date' => '2026-12-01', 'control_mode' => 'admin_approval', 'subscription_minor' => 100]);
    \App\Modules\Commercial\Models\Invoice::create(['contract_id' => $contract->id, 'kind' => 'first', 'status' => 'paid', 'currency' => 'USD', 'total_minor' => 100, 'amount_paid_minor' => 100]);
    $this->postJson("{$this->api}/leads/{$this->lead->id}/invite")->assertOk();
    expect(ProgramRegistrationInvite::where('email', 'jo@neworg.org')->count())->toBe(1);
});

it('pins the active rate card at launch when the contract was created before one was active', function () {
    cmRegister();
    $card = \App\Modules\Commercial\Models\RateCard::where('status', 'active')->first();
    $card->update(['status' => 'retired']);
    $id = $this->postJson("{$this->api}/contracts", ['proposal_id' => $this->proposal->id, 'start_date' => '2026-12-01'])->assertCreated()->json('data.id');
    $this->postJson("{$this->api}/contracts/{$id}/launch")->assertStatus(422)->assertJsonPath('errors.violations.0.code', 'rate_card_pinned');

    $card->update(['status' => 'active']);
    $this->postJson("{$this->api}/contracts/{$id}/launch")->assertOk();
    expect(Contract::find($id)->rate_card_id)->toBe($card->id);
});

it('refuses an end date before the start, and gives the included credits once a wrong one is corrected', function () {
    cmRegister();
    Proposal::query()->toBase()->where('id', $this->proposal->id)->update(['pilot_end' => '2026-02-04']);
    $this->proposal->lines()->create(['kind' => 'subscription', 'description' => 'Subscription', 'quantity' => 1, 'normal_price_minor' => 50000, 'is_recurring' => true]);
    $id = $this->postJson("{$this->api}/contracts", ['proposal_id' => $this->proposal->id, 'start_date' => '2026-12-01'])->assertCreated()->json('data.id');
    $this->postJson("{$this->api}/contracts/{$id}/launch")->assertStatus(422)->assertJsonPath('errors.violations.0.code', 'dates_valid');
    $this->patchJson("{$this->api}/contracts/{$id}", ['end_date' => '2026-01-01'])->assertStatus(422)->assertJsonPath('errors.code', 'end_before_start');

    // launched before the check existed
    $terms = Contract::find($id)->credit_terms + ['included_credits' => '200', 'included_credits_per_period' => '200'];
    Contract::whereKey($id)->update(['status' => 'active', 'credit_terms' => json_encode($terms)]);
    expect(app(\App\Modules\Commercial\Credits\AllotmentService::class)->allotIncluded(Contract::find($id)))->toBeNull();
    $this->patchJson("{$this->api}/contracts/{$id}", ['end_date' => '2027-03-01'])->assertOk();
    $this->patchJson("{$this->api}/contracts/{$id}", ['end_date' => '2027-04-01'])->assertOk();
    expect(\App\Modules\Commercial\Models\Allotment::where('contract_id', $id)->count())->toBe(1)
        ->and(Contract::find($id)->pilot_end_date->toDateString())->toBe('2027-04-01');
});

it('says when the customer has only a demo account, which a contract cannot use, and offers the sign-up link', function () {
    $user = User::factory()->create(['user_type_id' => 4, 'email' => 'jo@neworg.org']);
    $demo = Organization::factory()->create(['name' => 'New Org', 'owner_user_id' => $user->id, 'is_trial' => true]);
    $user->forceFill(['organization_id' => $demo->id])->save();

    $id = $this->postJson("{$this->api}/contracts", ['proposal_id' => $this->proposal->id, 'start_date' => '2026-12-01'])->assertCreated()->json('data.id');
    $this->getJson("{$this->api}/contracts/{$id}")->assertOk()
        ->assertJsonPath('data.customer.organization', null)
        ->assertJsonPath('data.customer.demo', true);
    // Launching sends the first invoice to pay from a link; the demo itself is never linked
    expect(collect(app(\App\Modules\Commercial\Pricing\ContractService::class)->checklist(Contract::find($id)))->firstWhere('key', 'organization_linked')['pay_first'] ?? false)->toBeTrue();

    // Signing up with the link replaces the demo: the same person, now in a full organization
    $full = Organization::factory()->create(['name' => 'New Org', 'owner_user_id' => $user->id]);
    $user->forceFill(['organization_id' => $full->id])->save();
    $this->getJson("{$this->api}/contracts/{$id}")->assertOk()->assertJsonPath('data.customer.demo', false);
});
