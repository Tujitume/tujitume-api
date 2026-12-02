<?php

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\ProgramRegistrationInvite;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\Proposal;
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

it('creates a contract before the customer has an account, then links the organization and launches', function () {
    $id = $this->postJson("{$this->api}/contracts", ['proposal_id' => $this->proposal->id, 'start_date' => '2026-12-01'])->assertCreated()->json('data.id');
    $this->getJson("{$this->api}/contracts/{$id}")->assertOk()->assertJsonPath('data.customer.organization', null);
    $this->postJson("{$this->api}/contracts/{$id}/launch")->assertStatus(422);
    $this->postJson("{$this->api}/contracts/{$id}/credits/adjust", ["source" => "goodwill", "credits" => "5", "reason" => "x"])->assertStatus(422)->assertJsonPath("errors.code", "organization_not_linked");

    $this->postJson("{$this->api}/leads/{$this->lead->id}/invite")->assertOk()->assertJsonPath('data.invite.state', 'open');
    expect(ProgramRegistrationInvite::where('email', 'jo@neworg.org')->count())->toBe(1);

    $org = cmRegister();
    $this->getJson("{$this->api}/contracts/{$id}")->assertJsonPath('data.customer.organization.id', $org->id);
    $this->getJson("{$this->api}/organizations?q=jo@neworg")->assertOk()->assertJsonPath('data.0.id', $org->id);
    $this->patchJson("{$this->api}/contracts/{$id}", ['organization_id' => $org->id])->assertOk();
    $this->postJson("{$this->api}/contracts/{$id}/launch")->assertOk()->assertJsonPath('data.status.value', 'active');
    $this->getJson("{$this->api}/contracts/{$id}")->assertOk();
    expect(\App\Modules\Commercial\Models\Balance::where('contract_id', $id)->value('organization_id'))->toBe($org->id);

    $this->patchJson("{$this->api}/contracts/{$id}", ['organization_id' => $this->organization->id])->assertStatus(422)->assertJsonPath('errors.code', 'organization_locked');
    $this->postJson("{$this->api}/leads/{$this->lead->id}/invite")->assertStatus(409)->assertJsonPath('errors.code', 'customer_registered');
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

    $sent('PROP-C-2', str_repeat('a', 40));
    $accept(str_repeat('a', 40));
    expect(ProgramRegistrationInvite::where('email', 'jo@neworg.org')->whereNull('created_by_admin_id')->count())->toBe(1);

    cmRegister(); // already registered: accepted, no second link
    $sent('PROP-C-3', str_repeat('b', 40));
    $accept(str_repeat('b', 40));
    expect(ProgramRegistrationInvite::count())->toBe(1);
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
