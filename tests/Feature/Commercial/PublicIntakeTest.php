<?php

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\DemoRequest;
use App\Models\Organizations\Organization;
use App\Models\Organizations\Workspace;
use App\Modules\Commercial\Intake\RequestAccounts;
use App\Modules\Commercial\Models\AuditLog;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

/*
 * The basic form on the home page: a pilot or proposal request opens an account (user + organization + workspace) and
 * emails one link; choosing a password on it opens the private form. Other request types stay as they were.
 */

beforeEach(function () {
    RateLimiter::clear('commercial');
    config(['app.app_url' => 'https://tujitume.test', 'app.workspace_url_pattern' => 'https://{slug}.tujitume.test']);
    $this->seed(\Database\Seeders\ProgramIndustrySeeder::class);
    $this->industry = (int) \App\Models\ProgramIndustry::where('url', 'accelerator-incubator-programs')->value('id');
});

function cmWebsite(array $o = [])
{
    return test()->postJson('/api/v1/contact/request-demo', $o + ['name' => 'Amina Otieno', 'org' => 'Green Fund', 'email' => 'Amina@GreenFund.org', 'request_type' => 'proposal',
        'program_industry_id' => test()->industry, 'notes' => 'Reduce screening time', 'timezone' => 'Africa/Nairobi', 'website' => '']);
}

/** The html of the last email to this address. */
function cmMail(string $email): string
{
    $mail = collect(app('mailer')->getSymfonyTransport()->messages()->all())->map(fn ($s) => $s->getOriginalMessage())
        ->filter(fn ($m) => collect($m->getTo())->contains(fn ($a) => strcasecmp($a->getAddress(), $email) === 0))->last();

    return html_entity_decode((string) $mail?->getHtmlBody());
}

function cmLinkToken(string $email): string
{
    expect(preg_match('/organization-invitations\/accept\?token=([A-Za-z0-9]{64})&next=%2Frequest%2F(pilot|proposal)/', cmMail($email), $m))->toBe(1);

    return $m[1];
}

it('exposes the website message and sources without any price', function () {
    $res = $this->getJson('/api/v1/public/commercial/intake-config')->assertOk();
    expect($res->json('data.website_message'))->toStartWith('Request a tailored proposal.')
        ->and(json_encode($res->json()))->not->toMatch('/USD|KES|\$\d/');
    $this->postJson('/api/v1/public/commercial/leads', [])->assertNotFound(); // the public 7-step form is gone
});

it('opens an account with its organization and workspace from the basic form and emails one link to the full form', function () {
    $res = cmWebsite()->assertCreated()->assertJsonPath('link_sent', true);
    expect($res->json('message'))->toContain('amina@greenfund.org')->and(json_encode($res->json()))->not->toMatch('/(USD|KES)\s?\d|\$\s?\d/');

    $lead = Lead::sole();
    $user = User::where('email', 'amina@greenfund.org')->sole();
    $org = Organization::findOrFail($user->organization_id);
    expect($lead->only(['source', 'status', 'org_name', 'contact_email', 'account_user_id', 'organization_id']))->toBe(['source' => 'request_proposal', 'status' => 'new', 'org_name' => 'Green Fund',
        'contact_email' => 'amina@greenfund.org', 'account_user_id' => $user->id, 'organization_id' => $org->id])
        ->and($lead->demo_request_id)->toBe(DemoRequest::sole()->id)
        ->and([$user->first_name, $user->last_name, (int) $user->user_type_id, $user->getAttributes()['password']])->toBe(['Amina', 'Otieno', 4, null])
        ->and([$org->name, (int) $org->owner_user_id, (bool) $org->is_trial, (int) $org->program_industry_id])->toBe(['Green Fund', $user->id, false, $this->industry])
        // no real address before the first invoice is paid: a placeholder, then the name once paid
        ->and(Workspace::where('organization_id', $org->id)->sole()->slug)->toStartWith(\App\Modules\Commercial\Intake\RequestAccounts::PLACEHOLDER)
        ->and(Workspace::create(['organization_id' => Organization::factory()->create()->id, 'name' => 'Other', 'slug' => 'green-fund', 'subdomain' => 'green-fund'])->slug)->toBe('green-fund')
        ->and(app(\App\Modules\Commercial\Intake\RequestAccounts::class)->claimWorkspace($org))->toBe('green-fund-2')
        ->and(Workspace::where('organization_id', $org->id)->sole()->slug)->toBe('green-fund-2')
        ->and(app(\App\Modules\Commercial\Intake\RequestAccounts::class)->claimWorkspace($org))->toBeNull()
        ->and(OrganizationUserRole::where('user_id', $user->id)->sole()->status)->toBe('pending');

    // one email to the customer (the link, not a second plain confirmation) and one to the team
    $mails = collect(app('mailer')->getSymfonyTransport()->messages()->all())->map(fn ($s) => $s->getOriginalMessage()->getTo()[0]->getAddress());
    expect($mails->filter(fn ($m) => strtolower($m) === 'amina@greenfund.org')->count())->toBe(1)->and($mails->count())->toBe(2);
    expect(cmMail('info@tujitume.com') ?: cmMail((string) config('mail.tujitume.contact_email')))->toContain('/admin/commercial#/leads/'.$lead->id);
});

it('lets the customer choose a password with the link, verifies the address and sends them on to their form', function () {
    cmWebsite(['request_type' => 'pilot'])->assertCreated();
    $token = cmLinkToken('amina@greenfund.org');
    $this->getJson("/api/v1/organization-invitations/{$token}")->assertOk()->assertExactJson(['data' => ['email' => 'amina@greenfund.org', 'first_name' => 'Amina', 'organization_name' => 'Green Fund',
        'expired' => false, 'password_only' => true, 'can_resend' => true, 'next' => '/request/pilot']]);
    $this->postJson('/api/v1/organization-invitations/accept', ['token' => $token, 'password' => 'short', 'password_confirmation' => 'short'])->assertStatus(422);
    $this->postJson('/api/v1/organization-invitations/accept', ['token' => $token, 'password' => 'Secret123', 'password_confirmation' => 'Secret123'])->assertStatus(422)->assertJsonValidationErrors('accept_terms');
    $this->postJson('/api/v1/organization-invitations/accept', ['token' => $token, 'password' => 'Secret123', 'password_confirmation' => 'Secret123', 'accept_terms' => true])->assertOk();

    $user = User::where('email', 'amina@greenfund.org')->sole();
    expect(Hash::check('Secret123', $user->getAttributes()['password']))->toBeTrue()->and($user->email_verified_at)->not->toBeNull()
        ->and($user->display_name)->toBe('Green Fund')->and(OrganizationUserRole::where('user_id', $user->id)->sole()->status)->toBe('active');
    // the link works once
    $this->getJson("/api/v1/organization-invitations/{$token}")->assertNotFound()->assertJsonPath('code', 'invitation_invalid');

    // No dashboard until the first invoice is paid (owner, 2026-12-08): signing in gives a request-only key instead
    $this->actingAs($user, 'sanctum')->getJson('/api/v1/commercial/org/requests/pilot')->assertForbidden()->assertJsonPath('code', 'request_only')->assertJsonPath('request_type', 'pilot');
    $this->app['auth']->forgetGuards();
    $this->app['auth']->shouldUse('web');
    $login = $this->postJson('/api/v1/login', ['email' => 'amina@greenfund.org', 'password' => 'Secret123', 'browserLoginCheck' => true])
        ->assertJson(['code' => 'request_only', 'auth' => false, 'request_type' => 'pilot']);
    $key = $login->json('proposal_access_token');
    expect($key)->toBeString()->not->toBeEmpty();
    $this->withToken($key)->getJson('/api/v1/public/commercial/expired-demo/requests/pilot')->assertOk()->assertJsonPath('data.state', 'new')->assertJsonPath('data.can_manage', true)
        ->assertJsonPath('data.answers.org', 'Green Fund')->assertJsonPath('data.answers.contact', 'Amina Otieno')->assertJsonPath('data.answers.email', 'amina@greenfund.org')
        ->assertJsonPath('data.answers.programType', 'accelerator')->assertJsonPath('data.answers.objectives', 'Reduce screening time')
        ->assertJsonPath('data.answers.country', 'Kenya');
    $this->withToken($key)->getJson('/api/v1/programs/organization-wallet')->assertUnauthorized(); // never a dashboard session
    expect(Organization::find($user->organization_id)->opened_by_request)->toBeTruthy();

    // Once the first invoice is paid the dashboard opens
    \App\Modules\Commercial\Models\Invoice::create(['organization_id' => $user->organization_id, 'kind' => 'first', 'status' => 'paid', 'currency' => 'USD', 'total_minor' => 100, 'amount_paid_minor' => 100]);
    $this->app['auth']->forgetGuards();
    $this->withHeaders(['Authorization' => '']);
    $this->actingAs($user, 'sanctum')->getJson('/api/v1/commercial/org/requests/pilot')->assertOk()->assertJsonPath('data.state', 'new')->assertJsonPath('data.can_manage', true)
        ->assertJsonPath('data.answers.org', 'Green Fund')->assertJsonPath('data.answers.contact', 'Amina Otieno')->assertJsonPath('data.answers.email', 'amina@greenfund.org')
        ->assertJsonPath('data.answers.programType', 'accelerator')->assertJsonPath('data.answers.objectives', 'Reduce screening time')
        ->assertJsonPath('data.answers.country', 'Kenya'); // nothing else says it: the time zone their browser sent
    // the other form starts from the same website request
    $this->getJson('/api/v1/commercial/org/requests/proposal')->assertOk()->assertJsonPath('data.answers.country', 'Kenya')
        ->assertJsonPath('data.answers.problem', 'Reduce screening time')->assertJsonPath('data.answers.programTypes', ['accelerator']);
});

it('sends an existing organization its sign-in link instead of opening a second account', function () {
    $this->orgUser->update(['email' => 'owner@acme.org']);
    cmWebsite(['email' => 'owner@acme.org'])->assertCreated()->assertJsonPath('link_sent', true);

    expect(User::where('email', 'owner@acme.org')->count())->toBe(1)->and(Organization::where('name', 'Green Fund')->exists())->toBeFalse()
        ->and(Lead::sole()->organization_id)->toBe($this->organization->id)->and(Lead::sole()->account_user_id)->toBe($this->orgUser->id);
    expect(cmMail('owner@acme.org'))->toContain('/request/proposal')->not->toContain('organization-invitations/accept');
});

it('refuses an address that cannot open the form: another account type, a team member, a disposable address', function () {
    cmWebsite(['email' => $this->applicantUser->email])->assertStatus(409)->assertJsonPath('code', 'email_in_use');

    $member = User::factory()->create(['user_type_id' => 4, 'organization_id' => $this->organization->id]);
    OrganizationUserRole::create(['organization_id' => $this->organization->id, 'user_id' => $member->id, 'role_id' => 10002, 'status' => 'active']);
    cmWebsite(['email' => $member->email])->assertStatus(409)->assertJsonPath('code', 'not_account_admin');

    cmWebsite(['email' => 'x@mailinator.com'])->assertStatus(422)->assertJsonPath('code', 'disposable_email');
    expect(Lead::count())->toBe(0)->and(DemoRequest::count())->toBe(0);
});

it('keeps one open request per kind: a repeat resends the link, at most every few minutes, and the other kind is allowed', function () {
    cmWebsite()->assertCreated();
    $first = cmLinkToken('amina@greenfund.org');
    cmWebsite(['org' => 'Other name'])->assertStatus(409)->assertJsonPath('code', 'request_already_open');
    expect(Lead::count())->toBe(1)->and(cmLinkToken('amina@greenfund.org'))->toBe($first); // just sent: not sent again

    $this->travel(11)->minutes();
    cmWebsite()->assertStatus(409);
    $second = cmLinkToken('amina@greenfund.org');
    expect($second)->not->toBe($first);
    $this->getJson("/api/v1/organization-invitations/{$first}")->assertNotFound(); // replaced by the newer link
    $this->getJson("/api/v1/organization-invitations/{$second}")->assertOk();

    cmWebsite(['request_type' => 'pilot'])->assertCreated(); // same account, second request
    expect(Lead::count())->toBe(2)->and(User::where('email', 'amina@greenfund.org')->count())->toBe(1)->and(Lead::pluck('account_user_id')->unique()->count())->toBe(1);

    Lead::where('source', 'request_proposal')->update(['status' => 'lost']);
    cmWebsite()->assertCreated(); // closed: a new one may be sent
});

it('renews an expired link from the page, to the account\'s own address', function () {
    cmWebsite()->assertCreated();
    $token = cmLinkToken('amina@greenfund.org');
    $this->travel(15)->days();
    $this->getJson("/api/v1/organization-invitations/{$token}")->assertOk()->assertJsonPath('data.expired', true);
    $this->postJson('/api/v1/organization-invitations/accept', ['token' => $token, 'password' => 'Secret123', 'password_confirmation' => 'Secret123'])->assertStatus(422);
    for ($i = 0; $i < 6; $i++) $this->getJson("/api/v1/organization-invitations/{$token}")->assertOk(); // opening the page does not use up the button
    $this->postJson('/api/v1/organization-invitations/resend', ['token' => $token])->assertOk();
    $new = cmLinkToken('amina@greenfund.org');
    expect($new)->not->toBe($token);
    $this->postJson('/api/v1/organization-invitations/accept', ['token' => $new, 'password' => 'Secret123', 'password_confirmation' => 'Secret123', 'accept_terms' => true])->assertOk();

    // unknown token, or a normal team invitation
    $this->postJson('/api/v1/organization-invitations/resend', ['token' => str_repeat('z', 64)])->assertStatus(422)->assertJsonPath('code', 'invitation_not_renewable');
});

it('keeps asking invited team members for their name and phone', function () {
    $member = User::factory()->create(['user_type_id' => 4, 'organization_id' => $this->organization->id, 'password' => null]);
    $token = str_repeat('m', 64);
    OrganizationUserRole::create(['organization_id' => $this->organization->id, 'user_id' => $member->id, 'role_id' => 10002, 'status' => 'pending', 'invitation_token_hash' => hash('sha256', $token), 'invitation_expires_at' => now()->addDay()]);
    $this->getJson("/api/v1/organization-invitations/{$token}")->assertOk()->assertJsonPath('data.password_only', false)->assertJsonPath('data.can_resend', false)->assertJsonPath('data.next', null);
    $this->postJson('/api/v1/organization-invitations/accept', ['token' => $token, 'password' => 'Secret123', 'password_confirmation' => 'Secret123'])->assertStatus(422)->assertJsonValidationErrors(['display_name', 'phone']);
});

it('drops bots silently and checks the captcha when one is configured', function () {
    cmWebsite(['website' => 'http://spam'])->assertCreated();
    expect(Lead::count())->toBe(0)->and(DemoRequest::count())->toBe(0)->and(User::where('email', 'amina@greenfund.org')->exists())->toBeFalse();

    config(['commercial.intake.captcha.provider' => 'turnstile', 'commercial.intake.captcha.secret' => 'x']);
    Http::fake(['*' => Http::sequence()->push(['success' => false])->push(['success' => true])]);
    cmWebsite(['captcha_token' => 'bad'])->assertStatus(422)->assertJsonPath('code', 'captcha_failed');
    cmWebsite(['captcha_token' => 'good'])->assertCreated();
    expect(Lead::count())->toBe(1);
});

it('leaves demo and other requests, and everything when the module is off, as they were', function () {
    cmWebsite(['request_type' => 'demo'])->assertCreated()->assertJsonPath('link_sent', false);
    cmWebsite(['request_type' => 'info', 'email' => 'info@greenfund.org'])->assertCreated();
    expect(Lead::count())->toBe(0)->and(User::where('email', 'amina@greenfund.org')->exists())->toBeFalse();

    config(['commercial.enabled' => false]);
    cmWebsite(['request_type' => 'pilot', 'email' => 'off@greenfund.org'])->assertCreated()->assertJsonPath('link_sent', false);
    expect(Lead::count())->toBe(0)->and(DemoRequest::where('request_type', 'pilot')->count())->toBe(1);
});

it('never loses a request when the account cannot be opened: the team is told and can send the link again', function () {
    \App\Models\Auth\Role::where('name', 'super_admin')->delete();
    cmWebsite()->assertCreated()->assertJsonPath('link_sent', false);
    $lead = Lead::sole();
    expect($lead->account_user_id)->toBeNull()->and(User::where('email', 'amina@greenfund.org')->exists())->toBeFalse()->and(cmMail('amina@greenfund.org'))->not->toBe('');

    $this->seed(\Database\Seeders\RoleSeeder::class);
    $this->actingAsStaff($this->staff(['manage']))->postJson("/api/v1/commercial/admin/leads/{$lead->id}/invite")->assertOk()->assertJsonPath('data.account.claimed', false);
    expect(cmLinkToken('amina@greenfund.org'))->toHaveLength(64);
});

it('follows the website request: proposal sent, launched, closed and reopened', function () {
    cmWebsite()->assertCreated();
    $r = DemoRequest::sole();
    $leads = app(\App\Modules\Commercial\Pricing\LeadService::class);
    foreach (['proposal_sent' => 'proposal_sent', 'launched' => 'converted'] as $status => $expected) {
        $leads->transition(Lead::sole(), $status);
        expect($r->fresh()->status)->toBe($expected);
    }
    cmWebsite(['request_type' => 'pilot'])->assertCreated();
    $pilot = Lead::where('source', 'start_pilot')->sole();
    $leads->transition($pilot, 'lost', 'No budget');
    expect($pilot->demo_request_id)->not->toBeNull()->and(DemoRequest::find($pilot->demo_request_id)->status)->toBe('closed');
    $leads->transition($pilot->fresh(), 'new');
    expect(DemoRequest::find($pilot->demo_request_id)->status)->toBe('pending');
});

it('points the Demo Requests pages to Commercial, with one place to work on a request', function () {
    cmWebsite()->assertCreated();
    cmWebsite(['request_type' => 'info', 'email' => 'info@greenfund.org'])->assertCreated();
    [$proposal, $info] = [DemoRequest::where('request_type', 'proposal')->sole(), DemoRequest::where('request_type', 'info')->sole()];
    $this->actingAsStaff($this->staff(['manage']));
    // Demo Requests lists Book a Demo only (owner, 2026-12-07): the proposal is worked on in Commercial, not listed here
    $this->get('/admin/demo-requests?status=all')->assertOk()->assertDontSee('/admin/commercial#/leads/'.Lead::sole()->id, false)->assertSee('/admin/commercial', false);
    $this->get('/admin/demo-requests?type=info&status=all')->assertOk()->assertSee('info@greenfund.org');
    $this->get("/admin/demo-requests/{$proposal->id}")->assertOk()->assertSee('This request is handled in Commercial')->assertDontSee('Proposal terms (internal calculator)')->assertDontSee('Reject with a reason');
    $this->get("/admin/demo-requests/{$info->id}")->assertOk()->assertDontSee('This request is handled in Commercial')->assertSee('Reject with a reason');

    config(['commercial.enabled' => false]);
    $this->get("/admin/demo-requests/{$proposal->id}")->assertOk()->assertDontSee('This request is handled in Commercial')->assertSee('Proposal terms (internal calculator)');
});

it('removes accounts nobody opened after a while and frees their address, never one in use', function () {
    cmWebsite()->assertCreated();
    cmWebsite(['email' => 'used@other.org', 'org' => 'Used'])->assertCreated();
    User::where('email', 'used@other.org')->update(['password' => Hash::make('x')]);
    $this->artisan('commercial:task clean-unclaimed')->assertSuccessful();
    expect(User::where('email', 'amina@greenfund.org')->exists())->toBeTrue(); // too early

    $this->travel(61)->days();
    $this->artisan('commercial:task clean-unclaimed')->assertSuccessful();
    expect(User::where('email', 'amina@greenfund.org')->exists())->toBeFalse()->and(Organization::where('name', 'Green Fund')->exists())->toBeFalse()
        ->and(Workspace::where('slug', 'green-fund')->exists())->toBeFalse()->and(User::where('email', 'used@other.org')->exists())->toBeTrue()
        ->and(AuditLog::where('action', 'lead.unclaimed_account_removed')->count())->toBe(1);

    $lead = Lead::where('contact_email', 'amina@greenfund.org')->sole();
    expect($lead->account_user_id)->toBeNull()->and($lead->organization_id)->toBeNull();
    app(RequestAccounts::class)->open($lead); // the request stays and can open an account again
    expect(Workspace::where('organization_id', $lead->fresh()->organization_id)->sole()->slug)->toStartWith(RequestAccounts::PLACEHOLDER);
});

it('shows staff the account of a request and never sends customers internal words', function () {
    cmWebsite()->assertCreated();
    $this->actingAsStaff($this->staff(['manage']))->getJson('/api/v1/commercial/admin/leads/'.Lead::sole()->id)->assertOk()
        ->assertJsonPath('data.customer.account.claimed', false)->assertJsonPath('data.next_step.key', 'wait_form')->assertJsonPath('data.brief.type', 'proposal');
    expect(collect(CommercialNotifier::$sent)->pluck('event')->all())->toBe(['commercial.request_link']);
    $this->assertNoInternalData(strip_tags(cmMail('amina@greenfund.org')));
});
