<?php

use App\Models\Admin;
use App\Models\Auth\User;
use App\Modules\Commercial\Credits\CreditLedger;
use App\Modules\Commercial\Models\Approval;
use App\Modules\Commercial\Models\Balance;
use App\Modules\Commercial\Models\Concession;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\FxRate;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\Policy;
use App\Modules\Commercial\Models\Proposal;
use App\Modules\Commercial\Models\RateCard;
use App\Modules\Commercial\Models\StaffRate;
use App\Modules\Commercial\Models\TimeEntry;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

/*
 * One admin does everything (the default): no permission rows, no second approver, one settings form, a calculator that
 * opens filled in, and three actions per customer (save and send, launch, record the payment).
 */

beforeEach(function () {
    config(['commercial.single_admin' => true]);
    $this->admin = Admin::create(['name' => 'Only admin', 'email' => 'only@tujitume.test', 'password' => Hash::make('secret')]);
    $this->api = '/api/v1/commercial/admin';
});

function cmSettings(array $o = []): array
{
    return array_replace(['min_subscription' => '500', 'min_gross_margin_pct' => '50', 'impl_target_margin_pct' => '40', 'contingency_pct' => '10', 'max_pilot_discount_months' => 6, 'default_credit_validity_days' => 30,
        'default_control' => 'admin_approval', 'implementation_hourly_cost' => '50', 'support_hourly_cost' => '30', 'ai_costs' => ['application_review' => '0.50'], 'fx_rate' => '130'], $o);
}

function cmSubmittedLead(string $type, array $answers): Lead
{
    test()->actingAsOrgOwner()->postJson("/api/v1/commercial/org/requests/{$type}", ['answers' => $answers, 'acknowledged' => true])->assertCreated();

    return Lead::latest('id')->first();
}

function cmPilot(array $o = []): array
{
    return array_replace(['org' => 'Green Fund', 'orgType' => 'foundation', 'country' => 'Kenya', 'contact' => 'Amina Otieno', 'email' => 'amina@greenfund.org', 'programType' => 'accelerator', 'activePrograms' => 1,
        'objectives' => 'Scale 50 agri SMEs', 'start' => '2027-01-15', 'durationMonths' => 3, 'applications' => 240, 'reviewers' => 6, 'users' => 10, 'documents' => 3, 'workflows' => ['eligibility', 'scoring'],
        'rounds' => 2, 'technology' => ['sso', 'payment_rails'], 'aiFeatures' => ['ai_reviews'], 'support' => ['training']], $o);
}

it('lets any platform admin do everything without permission records', function () {
    $this->actingAsStaff($this->admin)->getJson("{$this->api}/me")->assertOk()->assertJsonPath('data.flags.single_admin', true)->assertJsonPath('data.permissions', ['manage', 'approve', 'finance']);
    foreach (['leads', 'proposals', 'contracts', 'invoices', 'pricing-settings', 'reports/margin', 'health'] as $path) $this->getJson("{$this->api}/{$path}")->assertOk();
});

it('sets every price rule in one form, in use at once, as versions and only when something changed', function () {
    $s = $this->actingAsStaff($this->admin);
    $before = $s->getJson("{$this->api}/pricing-settings")->assertOk();
    expect($before->json('data.missing'))->toContain('lowest margin on a subscription')->toContain('one hour of setup work')->and(Policy::where('status', 'active')->exists())->toBeFalse();

    $s->putJson("{$this->api}/pricing-settings", cmSettings(['min_gross_margin_pct' => '100']))->assertStatus(422)->assertJsonValidationErrors('min_gross_margin_pct');
    $s->putJson("{$this->api}/pricing-settings", cmSettings(['support_hourly_cost' => 'abc']))->assertStatus(422);

    $res = $s->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk()->assertJsonPath('data.policy.status', 'active')->assertJsonPath('data.values.min_subscription', '500.00')->assertJsonPath('data.values.fx_rate', '130');
    $policy = Policy::where('status', 'active')->sole();
    $card = RateCard::where('status', 'active')->sole();
    expect($policy->min_subscription_minor)->toBe(['USD' => 50000])->and($policy->approved_by)->toBe($this->admin->id)
        ->and($card->lines->firstWhere('action_type', 'application_review')->credits_per_unit)->toBe('1.0000')   // 0.50 × 2.00
        ->and(StaffRate::where('role', 'implementation')->value('hourly_cost_micros'))->toBe(50000000)->and(FxRate::latest('id')->value('rate'))->toBe('130.00000000');
    expect(collect($res->json('data.ai_costs'))->firstWhere('key', 'application_review')['cost'])->toBe('0.5');

    // a role staff named themselves is updated, not added a second time
    expect(StaffRate::pluck('hourly_cost_micros', 'role')->all())->toBe(['implementation' => 50000000, 'support' => 30000000]);
    StaffRate::where('role', 'support')->update(['role' => 'Support engineer']);
    $s->putJson("{$this->api}/pricing-settings", cmSettings(['support_hourly_cost' => '35']))->assertOk()->assertJsonPath('data.values.support_hourly_cost', '35.00');
    expect(StaffRate::pluck('hourly_cost_micros', 'role')->all())->toBe(['implementation' => 50000000, 'Support engineer' => 35000000]);
    $s->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk();

    // nothing changed: no new versions
    $counts = fn () => [Policy::count(), RateCard::count(), StaffRate::count(), FxRate::count(), Approval::count()];
    $was = $counts();
    $s->putJson("{$this->api}/pricing-settings", cmSettings(['min_subscription' => 500, 'support_hourly_cost' => 30.0]))->assertOk();
    expect($counts())->toBe($was);

    // one value changed: one new policy version, the old one kept; a new AI cost: a new rate card
    $s->putJson("{$this->api}/pricing-settings", cmSettings(['contingency_pct' => '12.5']))->assertOk()->assertJsonPath('data.values.contingency_pct', '12.5');
    expect(Policy::where('status', 'active')->sole()->version)->toBe($policy->version + 1)->and($policy->fresh()->status)->toBe('retired');
    $s->putJson("{$this->api}/pricing-settings", cmSettings(['contingency_pct' => '12.5', 'ai_costs' => ['application_review' => '0.75']]))->assertOk();
    $new = RateCard::where('status', 'active')->sole();
    expect($new->version)->toBeGreaterThan($card->version)->and($new->lines->firstWhere('action_type', 'application_review')->credits_per_unit)->toBe('1.5000');
});

it('says what to set before prices can be recommended, and still opens the calculator', function () {
    $lead = cmSubmittedLead('pilot', cmPilot());
    $res = $this->actingAsStaff($this->admin)->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->assertOk();
    expect(collect($res->json('data.missing'))->pluck('code')->all())->toContain('policy_values_missing')->toContain('staff_rate_missing')->toContain('reference_cost_missing')
        ->and($res->json('data.input.implementation_fee_minor'))->toBeNull();
    $id = $this->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $res->json('data.input'))->assertCreated()->json('data.id');
    $this->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertStatus(422);
    expect(Proposal::find($id)->status)->not->toBe('sent');
});

it('leaves a draft as it was when it cannot be approved, and sends it once the settings are filled in', function () {
    $lead = cmSubmittedLead('pilot', cmPilot(['technology' => []]));
    $s = $this->actingAsStaff($this->admin);
    $input = $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->json('data.input');
    // prices typed before Pricing settings are filled in
    $input = array_replace_recursive($input, ['implementation_fee_minor' => 100000, 'subscription' => ['proposed_minor' => 60000]]);
    $input['auto'] = [];
    $id = $s->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $input)->assertCreated()->json('data.id');
    CommercialNotifier::$sent = [];
    $s->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertStatus(422)->assertJsonPath('errors.code', 'policy_values_missing')->assertJsonPath('message', 'Fill in Pricing settings first, then send the proposal.');
    $p = Proposal::find($id);
    expect($p->status)->toBe('draft')->and($p->share_token)->toBeNull()->and(Approval::where('subject_type', 'proposal')->exists())->toBeFalse()
        ->and($lead->fresh()->status)->toBe('proposal_draft')->and(CommercialNotifier::$sent)->toBe([]);

    // still the same draft; after the settings it goes out
    $s->patchJson("{$this->api}/proposals/{$id}", $input)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.version', 1);
    $s->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk()->assertJsonPath('message', 'Saved. These settings are used from now on.');
    $s->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertOk()->assertJsonPath('data.status.value', 'sent');
    expect(Proposal::find($id)->pdf_path)->not->toBeNull()->and(collect(CommercialNotifier::$sent)->pluck('event')->all())->toBe(['commercial.proposal_ready']);
});

it('lets the only admin change a proposal that was left waiting for a second approver', function () {
    $s = $this->actingAsStaff($this->admin);
    $s->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk();
    $lead = cmSubmittedLead('pilot', cmPilot());
    $s = $this->actingAsStaff($this->admin);
    $url = "{$this->api}/leads/{$lead->id}/calculator-defaults";
    $input = $s->getJson($url)->json('data.input');
    $id = $s->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $input)->json('data.id');
    config(['commercial.single_admin' => false]);
    $this->actingAsStaff($this->staff(['manage']))->postJson("{$this->api}/proposals/{$id}/submit-for-approval")->assertOk();
    $this->patchJson("{$this->api}/proposals/{$id}", $input)->assertStatus(409)->assertJsonPath('errors.code', 'proposal_pending_approval');

    config(['commercial.single_admin' => true]);
    $s = $this->actingAsStaff($this->admin);
    $s->getJson($url)->assertJsonPath('data.proposal.id', $id)->assertJsonPath('data.proposal.new_version', false);
    $s->patchJson("{$this->api}/proposals/{$id}", $input)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.status.value', 'draft');
    expect(Approval::where('subject_type', 'proposal')->sole()->decision)->toBe('changes_requested');
    $s->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertOk()->assertJsonPath('data.status.value', 'sent');
});

it('opens the calculator filled in from the request: hours, capacity, credits, dates and recommended prices', function () {
    $this->actingAsStaff($this->admin)->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk();
    $lead = cmSubmittedLead('pilot', cmPilot());
    $res = $this->actingAsStaff($this->admin)->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->assertOk()->assertJsonPath('data.missing', [])->assertJsonPath('data.proposal', null);
    $in = $res->json('data.input');

    // 16 base + 4 (1 program) + 2×2 workflows + 2 (second round) + 4 training = 30 h; support 2 h a month
    expect($in['implementation']['hours'])->toBe([['role' => 'implementation', 'hours' => '30']])->and($in['subscription']['support_hours_per_month'])->toBe([['role' => 'support', 'hours' => '2']])
        ->and($in['implementation_fee_minor'])->toBe(275000)                          // 30 × 50 × 1.10 / 0.60
        ->and($in['subscription']['drivers'])->toBe(['applications' => 240, 'documents' => 720, 'users' => 16, 'programs' => 1])
        ->and([$in['pilot_start'], $in['pilot_end']])->toBe(['2027-01-15', '2027-04-14'])
        ->and($in['ai']['scenarios']['normal'])->toBe(['application_review' => 80])   // 240 in 3 months
        ->and($in['subscription']['included_credits'])->toBe('80')                    // 1 credit each
        ->and($in['subscription']['proposed_minor'])->toBe(50000)                     // the policy minimum
        ->and($in['control_mode'])->toBe('admin_approval')->and($in['bundles'][0]['credits'])->toBe('50')
        ->and(collect($in['integrations'])->pluck('description')->all())->toBe(['Single sign-on (SSO)'])->and($in['integrations'][0]['price_minor'])->toBe(220000) // 24 h
        ->and($res->json('data.assumptions'))->not->toBeEmpty()->and(collect($res->json('data.output.violations'))->where('severity', 'block')->all())->toBe([]);

    expect($lead->latestScope()->summary)->toContain('over 3 months.')->and(app(\App\Modules\Commercial\Intake\AutoScope::class)->build(tap($lead->fresh(), fn ($l) => $l->qualification = ['answers' => ['durationMonths' => 1] + $l->qualification['answers']] + $l->qualification))['summary'])->toContain('over 1 month.');

    // what staff change is kept: the draft opens again as it was saved
    $in['implementation_fee_minor'] = 260000;
    $this->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $in)->assertCreated();
    $again = $this->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->assertOk();
    expect($again->json('data.input.implementation_fee_minor'))->toBe(260000)->and($again->json('data.proposal.status'))->toBe('draft');
    $this->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults?fresh=1")->assertOk()->assertJsonPath('data.input.implementation_fee_minor', 275000);
});

it('runs a customer from the website form to a paid invoice with three admin actions', function () {
    $this->seed(\Database\Seeders\ProgramIndustrySeeder::class);
    $this->actingAsStaff($this->admin)->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk();

    // customer: basic form → link → password → private form (already filled) → send
    $this->postJson('/api/v1/contact/request-demo', ['name' => 'Jo Doe', 'org' => 'Acme Trust', 'email' => 'jo@acme.org', 'request_type' => 'proposal', 'notes' => 'Less paper'])->assertCreated()->assertJsonPath('link_sent', true);
    $lead = Lead::sole();
    $user = User::findOrFail($lead->account_user_id);
    \App\Models\Auth\OrganizationUserRole::where('user_id', $user->id)->update(['invitation_token_hash' => hash('sha256', str_repeat('t', 64))]);
    $this->postJson('/api/v1/organization-invitations/accept', ['token' => str_repeat('t', 64), 'password' => 'Secret123', 'password_confirmation' => 'Secret123', 'accept_terms' => true])->assertOk();
    // No dashboard until the first invoice is paid: the customer works through the request-only key (owner, 2026-12-08)
    $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/commercial/org/requests/proposal')->assertForbidden()->assertJsonPath('code', 'request_only');
    $this->app['auth']->forgetGuards();
    $key = \App\Modules\Commercial\Intake\ExpiredDemoAccess::issue($user->fresh());
    $req = fn () => $this->withToken($key)->getJson('/api/v1/public/commercial/expired-demo/requests/proposal')->assertOk();
    $filled = $req()->json('data.answers');
    $this->withToken($key)->postJson('/api/v1/public/commercial/expired-demo/requests/proposal', ['acknowledged' => true, 'answers' => $filled + ['orgType' => 'ngo', 'country' => 'Kenya', 'role' => 'Director', 'period' => '12m', 'basis' => 'typical',
        'programs' => 2, 'applications' => 1200, 'workflows' => ['intake', 'scoring'], 'reviewMode' => 'assisted', 'readiness' => 'pilot', 'initialScope' => 'one', 'initialApps' => 300, 'initialMonths' => 3, 'success' => 'Faster']])->assertCreated();
    expect(collect(CommercialNotifier::$sent)->where('event', 'commercial.new_lead')->count())->toBe(1);

    // admin 1: check the price and send
    $s = $this->actingAsStaff($this->admin);
    $s->getJson("{$this->api}/leads/{$lead->id}")->assertJsonPath('data.next_step.key', 'price');
    $input = $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->assertJsonPath('data.missing', [])->json('data.input');
    $id = $s->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $input)->assertCreated()->json('data.id');
    $s->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertOk()->assertJsonPath('data.status.value', 'sent');
    $p = Proposal::find($id);
    expect($p->approved_by)->toBe($this->admin->id)->and(Approval::where('subject_type', 'proposal')->where('subject_id', $id)->sole()->decision)->toBe('approved');
    expect(collect(CommercialNotifier::$sent)->pluck('event')->all())->toContain('commercial.proposal_ready')->not->toContain('commercial.proposal_pending_approval')->not->toContain('commercial.proposal_decided');
    $this->app['auth']->forgetGuards();
    $req()->assertJsonPath('data.state', 'proposal_sent')->assertJsonPath('data.proposal.number', $p->number);
    $this->withHeaders(['Authorization' => '']);

    // customer accepts: the contract is prepared and linked to their account
    $this->postJson("/api/v1/public/commercial/proposals/{$p->share_token}/accept", ['name' => 'Jo Doe', 'email' => 'jo@acme.org', 'agree' => true])->assertOk();
    $contract = Contract::where('proposal_id', $id)->sole();
    expect($contract->organization_id)->toBe($user->fresh()->organization_id)->and($contract->billing_email)->toBe('jo@acme.org')->and($contract->status)->toBe('pending');
    $this->app['auth']->forgetGuards();
    $req()->assertJsonPath('data.state', 'accepted')->assertJsonPath('data.proposal.status', 'accepted');
    $this->withHeaders(['Authorization' => '']);
    $notice = collect(CommercialNotifier::$sent)->where('event', 'commercial.proposal_accepted')->first();
    expect(implode(' ', $notice['lines']))->toContain('press Launch')->toContain('already use their Tujitume account');

    // admin 2: launch
    $s = $this->actingAsStaff($this->admin);
    $s->getJson("{$this->api}/leads/{$lead->id}")->assertJsonPath('data.next_step.key', 'launch')->assertJsonPath('data.next_step.contract_id', $contract->id);
    expect(collect($s->getJson("{$this->api}/contracts/{$contract->id}")->json('data.checklist'))->where('ok', false)->all())->toBe([]);
    $s->postJson("{$this->api}/contracts/{$contract->id}/launch")->assertOk();
    $invoice = Invoice::where('contract_id', $contract->id)->sole();
    expect($invoice->total_minor)->toBe($input['implementation_fee_minor'] + $input['subscription']['proposed_minor'])->and($invoice->status)->toBe('issued');
    // They chose the 7-day trial: the account works during it (owner, 2026-12-15), and its request page shows the
    // first invoice to pay; the request-only key is not needed any more
    $this->app['auth']->forgetGuards();
    $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/commercial/org/requests/proposal')->assertOk()
        ->assertJsonPath('data.state', 'active')->assertJsonPath('data.first_invoice.paid', false)->assertJsonPath('data.first_invoice.opens', 'dashboard');
    expect($invoice->fresh()->pay_token)->not->toBeNull();
    $this->app['auth']->forgetGuards();
    $this->withHeaders(['Authorization' => '']);
    $s = $this->actingAsStaff($this->admin);

    // admin 3: the payment
    $s->postJson("{$this->api}/invoices/{$invoice->id}/payments", ['method' => 'bank', 'amount_minor' => $invoice->total_minor, 'currency' => 'USD', 'reference' => 'BANK-1', 'paid_at' => '2026-12-02'])->assertCreated();
    expect($invoice->fresh()->status)->toBe('paid');
    $s->getJson("{$this->api}/leads/{$lead->id}")->assertJsonPath('data.next_step.key', 'running')->assertJsonPath('data.proposals_count', 1);
    // Paid: the dashboard opens
    $this->app['auth']->forgetGuards();
    $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/commercial/org/requests/proposal')->assertOk()->assertJsonPath('data.state', 'active')->assertJsonPath('data.can_start_new', true);
    $this->getJson('/api/v1/commercial/org/billing/overview')->assertOk();
});

it('records what needs a reason by itself, with an end date, and keeps hard limits', function () {
    $s = $this->actingAsStaff($this->admin);
    $s->putJson("{$this->api}/pricing-settings", cmSettings(['min_subscription' => '1000']))->assertOk();
    $lead = cmSubmittedLead('pilot', cmPilot(['technology' => []]));
    $s = $this->actingAsStaff($this->admin);
    $input = $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->json('data.input');

    // a pilot price below the minimum: no concession to fill in
    $input['subscription']['pilot_minor'] = 60000;
    $input['subscription']['discount_expiry_date'] = '2027-04-14';
    $input['concession_reason'] = 'First customer in the region';
    $id = $s->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $input)->assertCreated()->json('data.id');
    $s->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertOk();
    $c = Concession::where('subject_id', $id)->get();
    expect($c)->not->toBeEmpty()->and($c->pluck('status')->unique()->all())->toBe(['approved'])->and($c->pluck('reason')->unique()->all())->toBe(['First customer in the region'])
        ->and($c->first()->expires_at->toDateString())->toBe('2027-04-14')->and($c->pluck('approved_by')->unique()->all())->toBe([$this->admin->id]);

    // saving again does not pile them up
    $s->patchJson("{$this->api}/proposals/{$id}", $input)->assertOk();
    $next = Proposal::latest('id')->first();
    expect($next->version)->toBe(2)->and(Concession::where('subject_id', $next->id)->count())->toBe($c->count());

    // a discount without an end is still refused and the draft stays
    $input['subscription']['discount_expiry_date'] = null;
    $s->patchJson("{$this->api}/proposals/{$next->id}", $input)->assertOk();
    $s->postJson("{$this->api}/proposals/{$next->id}/approve-and-send")->assertStatus(422)->assertJsonPath('errors.code', 'proposal_blocked')->assertJsonPath('errors.violations.0.code', 'pilot_discount_without_expiry');
    expect($next->fresh()->status)->toBe('draft');
});

it('sends a corrected proposal again as a new version with the same steps', function () {
    $s = $this->actingAsStaff($this->admin);
    $s->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk();
    $lead = cmSubmittedLead('pilot', cmPilot());
    $s = $this->actingAsStaff($this->admin);
    $input = $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->json('data.input');
    $id = $s->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $input)->json('data.id');
    $s->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertOk();
    $old = Proposal::find($id);

    $input['subscription']['proposed_minor'] = 70000;
    $next = $s->patchJson("{$this->api}/proposals/{$id}", $input)->assertOk()->json('data.id');
    $link = "/api/v1/public/commercial/proposals/{$old->share_token}";
    $who = ['name' => 'Jo', 'email' => 'jo@acme.org', 'agree' => true];
    // while it is being corrected, the customer's link shows it closed
    $this->getJson($link)->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.can_accept', false)->assertJsonPath('data.status.label', 'Being updated');
    $this->postJson("{$link}/accept", $who + ['version' => 1])->assertStatus(409);

    $this->actingAsStaff($this->admin)->postJson("{$this->api}/proposals/{$next}/approve-and-send")->assertOk();
    expect($old->fresh()->status)->toBe('superseded')->and(Proposal::find($next)->number)->toBe($old->number)->and(Proposal::find($next)->status)->toBe('sent');
    // the old one is closed for changes: no third version out of it
    $this->patchJson("{$this->api}/proposals/{$id}", $input)->assertStatus(409)->assertJsonPath('errors.code', 'proposal_superseded')->assertJsonPath('message', 'There is a newer version of this proposal. Change that one instead.');
    expect(Proposal::where('number', $old->number)->count())->toBe(2);
    // then the earlier link opens the new version, and only what was read can be accepted
    $this->getJson($link)->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.can_accept', true);
    $this->postJson("{$link}/accept", $who)->assertStatus(409)->assertJsonPath('errors.code', 'proposal_replaced');
    $this->postJson("{$link}/accept", $who + ['version' => 2])->assertOk()->assertJsonPath('data.status.value', 'accepted');
    expect(Proposal::find($next)->status)->toBe('accepted')->and($old->fresh()->status)->toBe('superseded');
});

it('gives goodwill credits and approves policy records at once, still on record', function () {
    $this->activePolicy();
    $this->activeRateCard();
    $c = $this->activeContract();
    $s = $this->actingAsStaff($this->admin);
    $s->postJson("{$this->api}/contracts/{$c->id}/credits/adjust", ['source' => 'goodwill', 'credits' => '50', 'reason' => 'Delay'])->assertCreated()->assertJsonPath('data.decision', 'approved');
    expect(app(\App\Modules\Commercial\Credits\CreditLedger::class)->balance($c)->available)->toBe('250.0000')->and(Approval::whereNull('decision')->count())->toBe(0);

    $rate = $s->postJson("{$this->api}/costing/ai-cost-rates", ['provider' => 'paidco', 'model' => '*', 'unit' => 'input_token', 'unit_cost_per_million' => '0.60', 'effective_from' => '2026-12-01'])->assertCreated();
    expect(\App\Modules\Commercial\Models\AiCostRate::find($rate->json('data.id'))->status)->toBe('active');
});

it('keeps the second approver when one-admin mode is off', function () {
    $this->staffRates();
    $this->activePolicy();
    $this->activeRateCard();
    $lead = Lead::create(['reference' => 'LEAD-F', 'source' => 'start_pilot', 'org_name' => 'F', 'contact_name' => 'F', 'contact_email' => 'f@f.org', 'status' => 'costing']);
    config(['commercial.single_admin' => false]);
    $s = $this->actingAsStaff($this->staff(['manage', 'approve']));
    $id = $s->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->json('data.input'))->assertCreated()->json('data.id');
    $s->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertForbidden()->assertJsonPath('errors.code', 'four_eyes');
    $this->actingAsStaff($this->admin)->getJson("{$this->api}/leads")->assertForbidden();
});

it('lets staff correct the contact and close a request, with the reason', function () {
    $lead = cmSubmittedLead('pilot', cmPilot());
    $s = $this->actingAsStaff($this->admin);
    $s->patchJson("{$this->api}/leads/{$lead->id}", ['contact_email' => 'New@GreenFund.org', 'org_name' => 'Green Fund Ltd'])->assertOk()->assertJsonPath('data.contact_email', 'new@greenfund.org');
    $s->patchJson("{$this->api}/leads/{$lead->id}", ['status' => 'lost'])->assertStatus(422)->assertJsonPath('errors.code', 'lost_reason_required')->assertJsonPath('message', 'Say why the request is closed.');
    $s->patchJson("{$this->api}/leads/{$lead->id}", ['status' => 'lost', 'lost_reason' => 'No budget'])->assertOk()->assertJsonPath('data.next_step.key', 'closed');
    $s->patchJson("{$this->api}/leads/{$lead->id}", ['org_name' => ''])->assertStatus(422);
});

// ── What the console shows and fills in ─────────────────────────────────────

/** A lead in the console's lists, by what has to happen next. */
function cmLeadAt(string $step, string $org, array $o = []): Lead
{
    static $n = 0;
    $lead = Lead::create(array_merge(['reference' => 'LEAD-V-'.(++$n), 'source' => 'start_pilot', 'org_name' => $org, 'contact_name' => 'A', 'contact_email' => "a{$n}@view.org", 'status' => 'new',
        'form_submitted_at' => $step === 'wait_form' ? null : now()], $o));
    if (in_array($step, ['draft', 'sent', 'expired', 'accepted'], true)) {
        Proposal::create(['lead_id' => $lead->id, 'number' => 'PRP-V-'.$n, 'version' => 1, 'status' => $step, 'currency' => 'USD', 'billing_period' => 'monthly', 'valid_until' => '2026-12-31']);
    }

    return $lead;
}

it('lists requests by who has to act, with counts that the menu badge repeats', function () {
    $this->activePolicy();
    $this->activeRateCard();
    cmLeadAt('price', 'Priced Next');
    cmLeadAt('draft', 'Has A Draft');
    cmLeadAt('expired', 'Offer Expired');
    cmLeadAt('wait_form', 'Form Not Sent');
    cmLeadAt('sent', 'Offer Sent');
    $running = cmLeadAt('accepted', 'Is Running');
    $this->activeContract(['lead_id' => $running->id, 'proposal_id' => Proposal::where('lead_id', $running->id)->value('id')]);
    $over = cmLeadAt('accepted', 'Has Ended');
    $this->activeContract(['lead_id' => $over->id, 'proposal_id' => Proposal::where('lead_id', $over->id)->value('id'), 'status' => 'ended'], false);
    cmLeadAt('lost', 'Closed One', ['status' => 'lost', 'lost_reason' => 'No budget']);
    $s = $this->actingAsStaff($this->admin);

    $names = fn (string $view) => collect($s->getJson("{$this->api}/leads?view={$view}")->assertOk()->assertJsonPath('data.counts', ['todo' => 3, 'waiting' => 2, 'running' => 1, 'closed' => 2])->json('data.items'))->pluck('org_name')->sort()->values()->all();
    expect($names('todo'))->toBe(['Has A Draft', 'Offer Expired', 'Priced Next'])->and($names('waiting'))->toBe(['Form Not Sent', 'Offer Sent'])
        ->and($names('running'))->toBe(['Is Running'])->and($names('closed'))->toBe(['Closed One', 'Has Ended']);
    expect($s->getJson("{$this->api}/leads")->assertOk()->assertJsonMissingPath('data.counts')->json('data.pagination.total'))->toBe(8);
    $s->getJson("{$this->api}/leads?view=todo&q=Expired")->assertJsonPath('data.pagination.total', 1)->assertJsonPath('data.items.0.next_step.key', 'price')->assertJsonPath('data.items.0.next_step.label', 'The proposal expired: price it again');

    // the menu badge of every admin page; with a second approver it counts the open approvals instead
    expect(app(\App\Modules\Commercial\Support\Hooks::TODO_COUNT)())->toBe(3);
    $s->get('/admin/commercial')->assertOk()->assertSeeInOrder(['Commercial', '3']);
    config(['commercial.single_admin' => false]);
    expect(app(\App\Modules\Commercial\Support\Hooks::TODO_COUNT)())->toBe(0);
});

it('renders the console with the tabs one admin uses and every part of its script', function () {
    $html = $this->actingAsStaff($this->admin)->get('/admin/commercial')->assertOk()->getContent();
    foreach (['requests', 'proposals', 'contracts', 'billing', 'settings', 'reports', 'health'] as $tab) expect($html)->toContain("routes.{$tab} =")->toContain("data-tab=\"{$tab}\"");
    // approvals and concessions stay hidden until the API says there is a second approver
    expect(substr_count($html, 'd-none" data-four-eyes'))->toBe(2)->and($html)->toContain('routes.calculator =')->not->toContain('@verbatim')->not->toContain('@include');
});

it('calculates again with what staff changed, and lets the rest follow', function () {
    $this->actingAsStaff($this->admin)->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk();
    $lead = cmSubmittedLead('pilot', cmPilot());
    $s = $this->actingAsStaff($this->admin);
    $in = $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->json('data.input');
    expect($in['auto'])->toBe(['implementation_fee', 'subscription', 'included_credits', 'bundle', 'cap']);

    // more hours and more AI: prices and credits follow
    $in['implementation']['hours'][0]['hours'] = '60';
    $in['ai']['scenarios']['normal']['application_review'] = '200';
    $next = $s->postJson("{$this->api}/calculator/run", $in)->assertOk()->json('data');
    expect($next['input']['implementation_fee_minor'])->toBe(550000)->and($next['implementation']['proposed_minor'])->toBe(550000)
        ->and($next['input']['subscription']['included_credits'])->toBe('200')->and($next['subscription']['recommended_floor_minor'])->toBe($next['input']['subscription']['proposed_minor']);

    // what staff set themselves stays as it is
    $own = $next['input'];
    $own['subscription']['proposed_minor'] = 40000;
    $own['implementation']['hours'][0]['hours'] = '10';
    $own['auto'] = array_values(array_diff($own['auto'], ['subscription']));
    $kept = $s->postJson("{$this->api}/calculator/run", $own)->assertOk()->json('data');
    expect($kept['input']['subscription']['proposed_minor'])->toBe(40000)->and($kept['input']['implementation_fee_minor'])->toBe(91700)
        ->and(collect($kept['violations'])->firstWhere('code', 'subscription_below_minimum')['message'])->toBe('The subscription (USD 400.00) is below the lowest price of USD 500.00 per month.');

    // nothing follows without "auto"; unknown names are refused
    $own['auto'] = [];
    $own['implementation']['hours'][0]['hours'] = '100';
    expect($s->postJson("{$this->api}/calculator/run", $own)->assertOk()->json('data.input.implementation_fee_minor'))->toBe($own['implementation_fee_minor']);
    $s->postJson("{$this->api}/calculator/run", ['auto' => ['margin']] + $own)->assertStatus(422)->assertJsonValidationErrors('auto.0');

    // pay as you go: the cap follows a busiest month, and goes away with another choice
    $capped = ['control_mode' => 'capped_payg', 'auto' => $next['input']['auto']] + $next['input'];
    expect($s->postJson("{$this->api}/calculator/run", $capped)->assertOk()->json('data.input.monthly_cap_minor'))->toBeGreaterThan(0);
    expect($s->postJson("{$this->api}/calculator/run", ['control_mode' => 'hard_stop', 'monthly_cap_minor' => 100000] + $capped)->assertOk()->json('data.input.monthly_cap_minor'))->toBeNull();
});

it('opens a sent proposal again as its next version, with the saved values and dates that are still ahead', function () {
    $this->actingAsStaff($this->admin)->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk();
    $lead = cmSubmittedLead('pilot', cmPilot());
    $s = $this->actingAsStaff($this->admin);
    $url = "{$this->api}/leads/{$lead->id}/calculator-defaults";
    $in = $s->getJson($url)->json('data.input');
    $in['subscription']['proposed_minor'] = 64000;
    $id = $s->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $in)->assertCreated()->json('data.id');
    $s->getJson($url)->assertJsonPath('data.proposal.id', $id)->assertJsonPath('data.proposal.new_version', false);
    $s->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertOk();

    $s->getJson($url)->assertJsonPath('data.proposal.id', $id)->assertJsonPath('data.proposal.new_version', true)->assertJsonPath('data.input.subscription.proposed_minor', 64000);
    $s->getJson("{$url}?fresh=1")->assertJsonPath('data.proposal.id', $id)->assertJsonPath('data.input.subscription.proposed_minor', 50000);

    // after the dates have passed they are planned again; the price stays
    $this->travelTo('2027-02-10 09:00:00');
    $later = $s->getJson("{$url}?proposal={$id}")->assertOk()->json('data.input');
    expect($later['valid_until'])->toBeGreaterThan('2027-02-10')->and($later['pilot_start'])->toBe('2027-02-24')->and($later['subscription']['pilot_start'])->toBe('2027-02-24')->and($later['subscription']['proposed_minor'])->toBe(64000);
    $v2 = $s->patchJson("{$this->api}/proposals/{$id}", $later)->assertOk()->json('data.id');
    expect(Proposal::find($v2)->version)->toBe(2)->and(Proposal::find($id)->status)->toBe('superseded')->and(Proposal::count())->toBe(2);
    $s->postJson("{$this->api}/proposals/{$v2}/approve-and-send")->assertOk();
    $s->postJson("{$this->api}/proposals/{$v2}/accept", ['name' => 'Amina'])->assertOk();
    $s->getJson($url)->assertJsonPath('data.proposal', null); // the next one is a new proposal
});

it('prices custom development from its hours, and says what is still missing in plain words', function () {
    $lead = cmSubmittedLead('pilot', cmPilot(['technology' => []]));
    $s = $this->actingAsStaff($this->admin);
    $scope = ['summary' => 'Pilot', 'inclusions' => ['Scoring'], 'custom_development_items' => [['description' => 'Board dashboard', 'hours' => '10'], ['description' => 'To be estimated']]];
    $s->postJson("{$this->api}/leads/{$lead->id}/scopes", $scope)->assertCreated();
    $s->postJson("{$this->api}/leads/{$lead->id}/scopes", ['custom_development_items' => [['description' => 'x', 'hours' => 'many']]] + $scope)->assertStatus(422);

    $empty = $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->json('data.missing');
    $words = implode(' | ', array_column($empty, 'message'));
    expect($words)->toContain('Lowest margin on a subscription')->toContain('What one hour of setup work and one hour of support costs')->toContain('What one application review costs')->not->toContain('_pct')->not->toContain('_minor');

    $s->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk();
    $d = $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->json('data');
    expect($d['input']['custom_development'])->toBe([['description' => 'Board dashboard', 'price_minor' => 91700], ['description' => 'To be estimated', 'price_minor' => 0]]) // 10 × 50 × 1.10 / 0.60
        ->and(collect($d['output']['violations'])->where('code', 'line_without_price')->pluck('severity')->all())->toBe(['warn'])->and($d['missing'])->toBe([]);
});

it('speaks of a pilot only to customers who asked for one, and shows the first invoice before the launch', function () {
    $this->actingAsStaff($this->admin)->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk();
    $titles = function (Lead $lead) {
        $s = $this->actingAsStaff($this->admin);
        $id = $s->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->json('data.input'))->assertCreated()->json('data.id');
        $s->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertOk();

        return [$id, $s->getJson("{$this->api}/proposals/{$id}")->json('data.customer_preview')];
    };
    [, $pilot] = $titles(cmSubmittedLead('pilot', cmPilot()));
    expect(collect($pilot)->pluck('title')->all())->toContain('Pilot scope')->toContain('Pilot terms')->and(json_encode($pilot))->toContain('15 Jan 2027');

    $answers = ['org' => 'Acme', 'orgType' => 'ngo', 'country' => 'Kenya', 'contact' => 'Jo', 'email' => 'jo@acme.org', 'role' => 'Director', 'problem' => 'Paper', 'period' => '12m', 'basis' => 'typical', 'programs' => 2, 'applications' => 1200,
        'workflows' => ['intake'], 'reviewMode' => 'human', 'readiness' => 'broad', 'initialScope' => 'full', 'success' => 'Faster', 'integrations' => ['accounting']];
    [$id, $full] = $titles(cmSubmittedLead('proposal', $answers));
    expect(collect($full)->pluck('title')->all())->toBe(['Scope', 'Implementation', 'Subscription', 'Included AI allowance', 'Additional AI usage', 'Controls', 'Terms'])        ->and(strtolower(json_encode(collect($full)->map(fn ($x) => [$x['body'] ?? '', $x['items'] ?? [], array_column($x['lines'] ?? [], 'description')]))))->not->toContain('pilot');

    $s = $this->actingAsStaff($this->admin);
    $s->postJson("{$this->api}/proposals/{$id}/accept", ['name' => 'Jo'])->assertOk();
    $contract = Contract::where('proposal_id', $id)->sole();
    $total = $s->getJson("{$this->api}/contracts/{$contract->id}")->assertOk()->json('data.first_invoice_minor');
    $s->postJson("{$this->api}/contracts/{$contract->id}/launch")->assertOk();
    expect(Invoice::where('contract_id', $contract->id)->sole()->total_minor)->toBe($total)->and($total)->toBeGreaterThan(0);
    $s->getJson("{$this->api}/contracts/{$contract->id}")->assertJsonPath('data.first_invoice_minor', null);
});

it('fills in a renewal without charging the setup again, and launching it ends the contract that is over', function () {
    $this->actingAsStaff($this->admin)->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk();
    $lead = cmSubmittedLead('pilot', cmPilot());
    $s = $this->actingAsStaff($this->admin);
    $sendAndAccept = function (int $id) use ($s) {
        $s->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertOk();
        $s->postJson("{$this->api}/proposals/{$id}/accept", ['name' => 'Amina'])->assertOk();

        return Contract::where('proposal_id', $id)->sole();
    };
    $s->postJson("{$this->api}/leads/{$lead->id}/scopes", ['summary' => 'Pilot', 'custom_development_items' => [['description' => 'Board dashboard', 'hours' => '10']]])->assertCreated();
    $first = $sendAndAccept($s->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->json('data.input'))->json('data.id'));
    $s->postJson("{$this->api}/contracts/{$first->id}/launch")->assertOk();
    $paid = Invoice::where('contract_id', $first->id)->sole();
    app(\App\Modules\Commercial\Billing\PaymentRecorder::class)->recordManual($paid, (int) $paid->total_minor, 'bank', 'TX', 1); // the full credits

    $id = $s->postJson("{$this->api}/contracts/{$first->id}/renewal-draft")->assertCreated()->json('data.proposal_id');
    $d = $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults?proposal={$id}")->assertOk()->json('data');
    expect([$d['input']['pilot_start'], $d['input']['pilot_end']])->toBe(['2027-04-15', '2027-07-14'])->and($d['input']['implementation_fee_minor'])->toBe(0)
        ->and($d['input']['integrations'])->toBe([])->and($d['input']['custom_development'])->toBe([])->and($d['suggestions'])->not->toBeEmpty()
        ->and(collect($d['output']['violations'])->where('severity', 'block')->all())->toBe([])
        ->and($d['output']['invoices']['first_minor'])->toBe($d['input']['subscription']['proposed_minor']);
    $preview = $s->getJson("{$this->api}/proposals/{$id}")->json('data.customer_preview');
    expect(collect($preview)->pluck('key')->all())->not->toContain('implementation')->and(collect($preview)->pluck('title')->all())->toContain('Terms');

    // before the first contract is over it cannot start; after that the launch ends the first one
    $next = $sendAndAccept($id);
    $s->postJson("{$this->api}/contracts/{$next->id}/launch")->assertStatus(422)->assertJsonPath('errors.code', 'launch_checklist_incomplete')
        ->assertJsonPath('errors.violations.0.message', 'Their current contract runs until 14 Apr 2027: launch after that day, or end it first');
    // pay as you go after the last period invoice: invoiced when the launch ends the contract
    app(CreditLedger::class)->consume($first->fresh(), Credits::of('100'), 'last-weeks', null, true); // 80 included + 20
    $this->travelTo('2027-04-15 08:00:00');
    $s->postJson("{$this->api}/contracts/{$next->id}/launch")->assertOk();
    $usage = Invoice::where('contract_id', $first->id)->where('kind', 'usage')->sole();
    expect($usage->total_minor)->toBe(2250)->and($usage->status)->toBe('issued')->and(collect(CommercialNotifier::$sent)->where('event', 'commercial.invoice_issued')->count())->toBe(3);
    expect($first->fresh()->status)->toBe('ended')->and($next->fresh()->status)->toBe('active')
        ->and(Invoice::where('contract_id', $next->id)->sole()->total_minor)->toBe($d['input']['subscription']['proposed_minor']);
});

it('ends the contract that is running and launches the next one in one step, when staff ask for it', function () {
    $this->actingAsStaff($this->admin)->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk();
    $accepted = function (): Contract {
        $lead = cmSubmittedLead('pilot', cmPilot(['technology' => []]));
        $s = $this->actingAsStaff($this->admin);
        $id = $s->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->json('data.input'))->assertCreated()->json('data.id');
        $s->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertOk();
        $s->postJson("{$this->api}/proposals/{$id}/accept", ['name' => 'Amina'])->assertOk();

        return Contract::where('proposal_id', $id)->sole();
    };
    $pilot = $accepted();
    $this->postJson("{$this->api}/contracts/{$pilot->id}/launch")->assertOk();
    $next = $accepted();
    $url = "{$this->api}/contracts/{$next->id}";
    expect(collect($this->getJson($url)->json('data.checklist'))->firstWhere('key', 'no_other_active_contract'))->toMatchArray(['ok' => false, 'contract_id' => $pilot->id]);
    $this->postJson("{$url}/launch")->assertStatus(422)->assertJsonPath('errors.code', 'launch_checklist_incomplete');

    // anything else that is missing still stops it, and then nothing is ended
    $next->update(['billing_email' => null, 'billing_contact_user_id' => null]);
    $this->postJson("{$url}/launch", ['end_current' => true])->assertStatus(422)->assertJsonPath('errors.violations.0.code', 'billing_contact');
    expect($pilot->fresh()->status)->toBe('active');

    $next->update(['billing_email' => 'amina@greenfund.org']);
    $this->postJson("{$url}/launch", ['end_current' => true])->assertOk()->assertJsonPath('data.status.value', 'active');
    expect($pilot->fresh()->status)->toBe('ended')->and($next->fresh()->status)->toBe('active')->and(Invoice::where('contract_id', $next->id)->count())->toBe(1)
        ->and(collect($this->getJson($url)->json('data.checklist'))->firstWhere('key', 'no_other_active_contract')['contract_id'])->toBeNull();
});

it('bills monthly add-ons with every period and one-time lines once, as the calculator and the proposal said', function () {
    $this->actingAsStaff($this->admin)->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk();
    $lead = cmSubmittedLead('pilot', cmPilot(['technology' => []]));
    $s = $this->actingAsStaff($this->admin);
    $in = array_merge($s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->json('data.input'), [
        'auto' => [], 'billing_period' => 'quarterly', 'pilot_start' => '2027-01-15', 'pilot_end' => '2027-07-14', 'implementation_fee_minor' => 300000,
        'integrations' => [['description' => 'Single sign-on', 'price_minor' => 50000]], 'custom_development' => [['description' => 'Dashboard', 'price_minor' => 70000]],
        'support_addons' => [['description' => 'Weekend cover', 'price_minor' => 20000], ['description' => 'Launch day on site', 'price_minor' => 15000, 'is_recurring' => false]],
    ]);
    $in['subscription'] = array_merge($in['subscription'], ['proposed_minor' => 100000, 'pilot_minor' => 80000, 'discount_expiry_date' => '2027-02-20', 'pilot_start' => '2027-01-15']);

    // 3,000 + 500 + 700 + 150, the quarter at 800 + 800 + 1,000, and 3 months of weekend cover at 200
    $out = $s->postJson("{$this->api}/calculator/run", $in)->assertOk()->json('data');
    $bundle = $out['bundles'][0];
    expect($out['invoices']['first_minor'])->toBe(755000)->and($out['invoices']['first_with_one_bundle_minor'])->toBe(755000 + $bundle['price_minor'])
        ->and($out['invoices']['first_with_equivalent_payg_minor'])->toBe(755000 + (int) round($bundle['credits'] * 112.5));

    $id = $s->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $in)->assertCreated()->json('data.id');
    $s->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertOk();
    $preview = collect($s->getJson("{$this->api}/proposals/{$id}")->json('data.customer_preview'))->firstWhere('key', 'subscription');
    expect(array_column($preview['lines'], 'description'))->toContain('Weekend cover (per month)')->toContain('Launch day on site (one time)');

    $s->postJson("{$this->api}/proposals/{$id}/accept", ['name' => 'Amina'])->assertOk();
    $contract = Contract::where('proposal_id', $id)->sole();
    $s->getJson("{$this->api}/contracts/{$contract->id}")->assertJsonPath('data.first_invoice_minor', 755000);
    $s->postJson("{$this->api}/contracts/{$contract->id}/launch")->assertOk();
    $first = Invoice::where('contract_id', $contract->id)->sole();
    $addon = $first->lines->firstWhere('description', 'Weekend cover (per month) 15 Jan 2027 – 14 Apr 2027');
    expect($first->total_minor)->toBe(755000)->and([$addon->kind, $addon->quantity, $addon->unit_price_minor, $addon->amount_minor])->toBe(['support_addon', '3.0000', 20000, 60000]);

    $this->travelTo('2027-04-15 08:00:00');
    $this->artisan('commercial:task invoices')->assertSuccessful();
    $period = Invoice::where('contract_id', $contract->id)->where('kind', 'period')->sole();
    expect($period->lines->pluck('amount_minor', 'kind')->all())->toBe(['subscription' => 300000, 'support_addon' => 60000])->and($period->total_minor)->toBe(360000);
});

it('invoices the pay-as-you-go that is left once a contract is over, at most once a month', function () {
    $this->activePolicy();
    $this->activeRateCard();
    $c = $this->activeContract(['end_date' => '2026-12-31', 'next_invoice_date' => '2027-01-01']);
    $use = fn (string $credits, string $key) => app(CreditLedger::class)->consume($c->fresh(), Credits::of($credits), $key, null, true);
    $run = function () use ($c) {
        $this->artisan('commercial:task invoices')->assertSuccessful();

        return Invoice::where('contract_id', $c->id)->orderBy('id')->pluck('total_minor')->all();
    };
    $use('300', 'december'); // 200 included + 100 at 1.125
    expect($run())->toBe([]);

    // still active after its end date: no subscription, only what was used
    $this->travelTo('2027-01-01 08:00:00');
    expect($run())->toBe([11250])->and($run())->toBe([11250]);
    $invoice = Invoice::where('contract_id', $c->id)->sole();
    expect($invoice->kind)->toBe('usage')->and($invoice->status)->toBe('issued')->and($invoice->lines->pluck('kind')->all())->toBe(['payg_usage']);
    $use('40', 'january');
    expect($run())->toBe([11250]);
    $this->travelTo('2027-02-01 08:00:00');
    expect($run())->toBe([11250, 4500]);

    // ended by staff: the rest at once
    $use('10', 'february');
    $this->actingAsStaff($this->admin)->postJson("{$this->api}/contracts/{$c->id}/end")->assertOk();
    expect($run())->toBe([11250, 4500, 1125])->and(Balance::where('contract_id', $c->id)->value('payg_uninvoiced_credits'))->toBe('0.0000')
        ->and($c->fresh()->next_invoice_date->toDateString())->toBe('2027-01-01'); // a later end date would pick up from there
});

it('saves a contract only when everything about it is right', function () {
    $this->activePolicy();
    $this->activeRateCard();
    $c = $this->activeContract();
    $s = $this->actingAsStaff($this->admin);
    foreach ([['capped_payg', 'cap_required'], ['auto_recharge', 'auto_recharge_unavailable']] as [$mode, $code]) {
        $s->patchJson("{$this->api}/contracts/{$c->id}", ['billing_email' => 'new@example.org', 'end_date' => '2027-12-31', 'control_mode' => $mode])->assertStatus(422)->assertJsonPath('errors.code', $code);
    }
    expect($c->fresh()->billing_email)->toBe('billing@example.org')->and($c->fresh()->end_date->toDateString())->toBe('2027-06-01');
    $s->patchJson("{$this->api}/contracts/{$c->id}", ['billing_email' => 'new@example.org', 'control_mode' => 'capped_payg', 'monthly_cap_minor' => 50000])->assertOk();
    expect($c->fresh()->only(['billing_email', 'control_mode', 'monthly_cap_minor']))->toBe(['billing_email' => 'new@example.org', 'control_mode' => 'capped_payg', 'monthly_cap_minor' => 50000]);
});

it('prices a renewal with the role that has a rate, and recurring work as one monthly line', function () {
    $this->actingAsStaff($this->admin)->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk();
    StaffRate::where('role', 'support')->update(['role' => 'Support engineer']);
    $lead = cmSubmittedLead('pilot', cmPilot(['technology' => []]));
    $s = $this->actingAsStaff($this->admin);
    $launched = function (int $id) use ($s) {
        $s->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertOk();
        $s->postJson("{$this->api}/proposals/{$id}/accept", ['name' => 'Amina'])->assertOk();
        $contract = Contract::where('proposal_id', $id)->sole();
        $s->postJson("{$this->api}/contracts/{$contract->id}/launch")->assertOk();

        return $contract->fresh();
    };
    $in = $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->json('data.input');
    $in['support_addons'] = [['description' => 'Launch day on site', 'price_minor' => 15000, 'is_recurring' => false]];
    $first = $launched($s->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $in)->json('data.id'));
    foreach ([['support', 'Support engineer', 40, false], ['custom_work', 'implementation', 6, true]] as [$type, $role, $hours, $recurring]) {
        TimeEntry::create(['contract_id' => $first->id, 'organization_id' => $first->organization_id, 'admin_id' => $this->admin->id, 'type' => $type, 'role' => $role, 'hours' => $hours, 'entry_date' => '2027-01-20', 'is_recurring_custom' => $recurring]);
    }
    $this->travelTo('2027-04-15 08:00:00');
    $renewal = function (Contract $c) use ($s, $lead) {
        $id = $s->postJson("{$this->api}/contracts/{$c->id}/renewal-draft")->assertCreated()->json('data.proposal_id');

        return [$id, $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults?proposal={$id}")->assertOk()->json('data')];
    };
    [$id, $d] = $renewal($first);
    $addons = $d['input']['support_addons'];
    expect(array_column($d['input']['subscription']['support_hours_per_month'], 'role'))->toBe(['Support engineer'])
        ->and(collect($d['output']['violations'])->pluck('code')->all())->not->toContain('staff_rate_missing')
        ->and(array_column($addons, 'description'))->toBe(['Recurring custom work'])->and($addons[0]['price_minor'])->toBeGreaterThan(0)
        ->and($d['output']['invoices']['first_minor'])->toBe($d['input']['subscription']['proposed_minor'] + $addons[0]['price_minor']);

    // the next renewal prices the same work again: one line, not two
    [, $again] = $renewal($launched($id));
    expect(array_column($again['input']['support_addons'], 'description'))->toBe(['Recurring custom work']);
});

it('starts the 7-day trial by itself when a customer with an account accepts it, and tells them when to pay', function () {
    $this->actingAsStaff($this->admin)->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk();
    $lead = cmSubmittedLead('pilot', cmPilot());
    $s = $this->actingAsStaff($this->admin);
    $input = $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->json('data.input');
    $id = $s->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $input)->assertCreated()->json('data.id');
    $s->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertOk();
    $p = Proposal::find($id);
    $this->app['auth']->forgetGuards();
    CommercialNotifier::$sent = [];

    $this->postJson("/api/v1/public/commercial/proposals/{$p->share_token}/accept", ['name' => 'Jo Doe', 'email' => 'jo@acme.org', 'agree' => true, 'first_payment' => 'trial'])->assertOk();

    $contract = Contract::where('proposal_id', $id)->sole();
    expect($contract->status)->toBe('active')->and($contract->launched_by)->toBeNull();
    $invoice = Invoice::where('contract_id', $contract->id)->sole();
    expect($invoice->due_date->toDateString())->toBe(now()->addDays(7)->toDateString());

    $sent = collect(CommercialNotifier::$sent);
    $admin = implode(' ', $sent->firstWhere('event', 'commercial.proposal_accepted')['lines']);
    expect($admin)->toContain('launched by itself')->not->toContain('press Launch');
    $customer = $sent->firstWhere('event', 'commercial.invoice_issued');
    expect($customer['subject'])->toBe('Your 7-day Tujitume trial has started')->and(implode(' ', $customer['lines']))->toContain('After the trial')->toContain($invoice->number);
    expect($sent->where('event', 'commercial.proposal_accepted_customer')->count())->toBe(0);

    // Billing and the dashboard banner show the days left and the invoice to pay
    $plan = $this->actingAsOrgOwner()->getJson('/api/v1/commercial/org/billing/overview')->assertOk()->json('data.plan');
    expect($plan['state'])->toBe('trial')->and($plan['days_left'])->toBe(7)->and($plan['invoice']['id'])->toBe($invoice->id)->and($plan['invoice']['can_pay'])->toBeTrue();
    $this->getJson('/api/v1/commercial/org/ai-status')->assertOk()->assertJsonPath('data.plan.state', 'trial');

    // Paid: the plan runs until the next invoice
    $invoice->update(['amount_paid_minor' => $invoice->total_minor, 'status' => 'paid', 'paid_at' => now()]);
    $plan = $this->getJson('/api/v1/commercial/org/billing/overview')->json('data.plan');
    expect($plan['state'])->toBe('active')->and($plan['ends_on'])->toBe($contract->fresh()->next_invoice_date->toDateString())->and($plan['invoice'])->toBeNull();
});

it('links staff emails to the admin panel on the API host, never the website', function () {
    config(['app.url' => 'https://tujitume.com', 'app.admin_url' => 'https://api.tujitume.com/']);
    expect(\App\Support\AdminUrl::to('/admin/commercial'))->toBe('https://api.tujitume.com/admin/commercial');
    app(CommercialNotifier::class)->internal('commercial.proposal_accepted', ['number' => 'PRP-1', 'name' => 'Jo', 'org_name' => 'Acme', 'id' => 1, 'contract_id' => 5]);
    $html = collect(CommercialNotifier::$sent)->last();
    expect($html['event'])->toBe('commercial.proposal_accepted');
});

it('lets a request account use Tujitume during its 7-day trial and locks it when the trial ends unpaid, until it pays', function () {
    $this->seed(\Database\Seeders\ProgramIndustrySeeder::class);
    $this->actingAsStaff($this->admin)->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk();
    // Request a Proposal opens a request-only account (owner, 2026-12-08)
    $this->postJson('/api/v1/contact/request-demo', ['name' => 'Jo Doe', 'org' => 'Acme Trust', 'email' => 'jo@acme.org', 'request_type' => 'proposal', 'notes' => 'Less paper'])->assertCreated();
    $lead = Lead::sole();
    $user = User::findOrFail($lead->account_user_id);
    \App\Models\Auth\OrganizationUserRole::where('user_id', $user->id)->update(['invitation_token_hash' => hash('sha256', str_repeat('t', 64))]);
    $this->postJson('/api/v1/organization-invitations/accept', ['token' => str_repeat('t', 64), 'password' => 'Secret123', 'password_confirmation' => 'Secret123', 'accept_terms' => true])->assertOk();
    $this->app['auth']->forgetGuards();
    $key = \App\Modules\Commercial\Intake\ExpiredDemoAccess::issue($user->fresh());
    $filled = $this->withToken($key)->getJson('/api/v1/public/commercial/expired-demo/requests/proposal')->assertOk()->json('data.answers');
    $this->withToken($key)->postJson('/api/v1/public/commercial/expired-demo/requests/proposal', ['acknowledged' => true, 'answers' => $filled + ['orgType' => 'ngo', 'country' => 'Kenya', 'role' => 'Director', 'period' => '12m', 'basis' => 'typical',
        'programs' => 2, 'applications' => 1200, 'workflows' => ['intake', 'scoring'], 'reviewMode' => 'assisted', 'readiness' => 'pilot', 'initialScope' => 'one', 'initialApps' => 300, 'initialMonths' => 3, 'success' => 'Faster']])->assertCreated();
    $this->withHeaders(['Authorization' => '']);
    $s = $this->actingAsStaff($this->admin);
    $input = $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->json('data.input');
    $id = $s->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $input)->assertCreated()->json('data.id');
    $s->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertOk();
    $this->app['auth']->forgetGuards();
    // They choose the 7-day trial when signing; staff launch the contract
    $this->postJson('/api/v1/public/commercial/proposals/'.Proposal::find($id)->share_token.'/accept', ['name' => 'Jo Doe', 'email' => 'jo@acme.org', 'agree' => true, 'first_payment' => 'trial'])->assertOk();
    $contract = Contract::where('proposal_id', $id)->sole();
    CommercialNotifier::$sent = [];
    $this->actingAsStaff($this->admin)->postJson("{$this->api}/contracts/{$contract->id}/launch")->assertOk();
    $invoice = Invoice::where('contract_id', $contract->id)->sole();

    // The trial email says the account is locked if the trial ends unpaid, with a link that pays without signing in
    $mail = collect(CommercialNotifier::$sent)->firstWhere('event', 'commercial.invoice_issued');
    expect($mail['subject'])->toBe('Your 7-day Tujitume trial has started')
        ->and(implode(' ', $mail['lines']))->toContain('your account is locked')->toContain('without signing in');

    // During the trial, up to and including its last day, the account works
    $this->app['auth']->forgetGuards();
    $this->withHeaders(['Authorization' => '']);
    $as = fn () => $this->actingAs($user->fresh(), 'sanctum');
    $as()->getJson('/api/v1/commercial/org/billing/overview')->assertOk()->assertJsonPath('data.plan.state', 'trial')->assertJsonPath('data.plan.locks_after_trial', true);
    $this->travelTo($invoice->due_date->copy()->setTime(18, 0));
    $this->app['auth']->forgetGuards();
    $as()->getJson('/api/v1/commercial/org/billing/overview')->assertOk()->assertJsonPath('data.plan.state', 'trial');

    // The trial ended unpaid: locked, with the reason and a key to its request page (where the emailed link pays)
    $this->travelTo($invoice->due_date->copy()->addDay()->setTime(9, 0));
    $this->app['auth']->forgetGuards();
    $locked = $as()->getJson('/api/v1/commercial/org/billing/overview')->assertForbidden()
        ->assertJsonPath('code', 'request_only')->assertJsonPath('message', \App\Modules\Commercial\Intake\RequestOnly::TRIAL_ENDED_MESSAGE);
    expect($locked->json('proposal_access_token'))->not->toBeEmpty();
    $this->app['auth']->forgetGuards();
    $this->app['auth']->shouldUse('web');
    $this->withHeaders(['Authorization' => '']);
    $this->postJson('/api/v1/login', ['email' => 'jo@acme.org', 'password' => 'Secret123', 'browserLoginCheck' => true])
        ->assertJson(['code' => 'request_only', 'auth' => false, 'message' => \App\Modules\Commercial\Intake\RequestOnly::TRIAL_ENDED_MESSAGE]);
    $this->withToken($locked->json('proposal_access_token'))->getJson('/api/v1/public/commercial/expired-demo/requests/proposal')->assertOk();
    $this->withHeaders(['Authorization' => '']);

    // Paid: open again
    $this->actingAsStaff($this->admin)->postJson("{$this->api}/invoices/{$invoice->id}/payments", ['method' => 'bank', 'amount_minor' => $invoice->total_minor, 'currency' => 'USD', 'reference' => 'BANK-2', 'paid_at' => now()->toDateString()])->assertCreated();
    expect($invoice->fresh()->status)->toBe('paid');
    $this->app['auth']->forgetGuards();
    $as()->getJson('/api/v1/commercial/org/billing/overview')->assertOk()->assertJsonPath('data.plan.state', 'active');
});

it('does not lock a customer that was not opened by a request when its trial ends unpaid', function () {
    $this->actingAsStaff($this->admin)->putJson("{$this->api}/pricing-settings", cmSettings())->assertOk();
    $lead = cmSubmittedLead('pilot', cmPilot());
    $s = $this->actingAsStaff($this->admin);
    $input = $s->getJson("{$this->api}/leads/{$lead->id}/calculator-defaults")->json('data.input');
    $id = $s->postJson("{$this->api}/proposals", ['lead_id' => $lead->id] + $input)->assertCreated()->json('data.id');
    $s->postJson("{$this->api}/proposals/{$id}/approve-and-send")->assertOk();
    $this->app['auth']->forgetGuards();
    $this->postJson('/api/v1/public/commercial/proposals/'.Proposal::find($id)->share_token.'/accept', ['name' => 'Jo Doe', 'email' => 'jo@acme.org', 'agree' => true, 'first_payment' => 'trial'])->assertOk();
    $invoice = Invoice::where('contract_id', Contract::where('proposal_id', $id)->sole()->id)->sole();
    expect(collect(CommercialNotifier::$sent)->firstWhere('event', 'commercial.invoice_issued')['lines'])->not->toContain(fn ($line) => str_contains($line, 'locked'));

    $this->travelTo($invoice->due_date->copy()->addDays(2));
    $this->actingAsOrgOwner()->getJson('/api/v1/commercial/org/billing/overview')->assertOk()
        ->assertJsonPath('data.plan.state', 'trial_ended')->assertJsonPath('data.plan.locks_after_trial', false);
});
