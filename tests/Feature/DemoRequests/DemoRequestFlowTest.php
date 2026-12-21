<?php

namespace Tests\Feature\DemoRequests;

use App\Models\Admin;
use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Business\BusinessSubscriptions;
use App\Models\DemoRequest;
use App\Models\Organizations\Organization;
use App\Models\Organizations\Workspace;
use App\Models\ProgramRegistrationInvite;
use App\Models\Programs\Program;
use Database\Seeders\ProgramIndustrySeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Landing-page request → admin review → 7-day demo account → "Get full access" (one-time sign-up link) →
 * invite-only program-provider sign-up → first payment (workspace ready, demo deleted); and demos that end.
 */
class DemoRequestFlowTest extends TestCase
{
    use RefreshDatabase;

    private int $industryId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RoleSeeder::class, ProgramIndustrySeeder::class]);
        $this->industryId = (int) \App\Models\ProgramIndustry::where('url', 'sacco-housing')->value('id');
        config(['app.app_url' => 'https://tujitume.test', 'app.workspace_url_pattern' => 'https://{slug}.tujitume.test']);
    }

    private function sentEmails(): array
    {
        return array_map(fn ($sent) => $sent->getOriginalMessage(), app('mailer')->getSymfonyTransport()->messages()->all());
    }

    private function lastEmailTo(string $email): ?\Symfony\Component\Mime\Email
    {
        $found = null;
        foreach ($this->sentEmails() as $message) {
            if (collect($message->getTo())->contains(fn ($a) => strcasecmp($a->getAddress(), $email) === 0)) $found = $message;
        }

        return $found;
    }

    /** The one-time sign-up link of a demo once its proposal or pilot is accepted and paid ("Give full access") */
    private function fullAccessToken(DemoRequest $r): string
    {
        app(\App\Service\DemoRequests\DemoRequestService::class)->grantFullAccess($r->fresh(), null, true);
        $this->app['auth']->forgetGuards();

        return $this->tokenIn($this->lastEmailTo($r->email), 'invite');
    }

    private function tokenIn(?\Symfony\Component\Mime\Email $email, string $param): string
    {
        $this->assertNotNull($email);
        $this->assertSame(1, preg_match('/[?&]'.$param.'=([A-Za-z0-9]{64})/', (string) $email->getHtmlBody(), $m), 'link with '.$param.' in the email');

        return $m[1];
    }

    private function submit(array $overrides = [])
    {
        return $this->postJson('/api/v1/contact/request-demo', $overrides + [
            'name' => 'Jane Wanjiru',
            'org' => 'Impala SACCO',
            'email' => 'jane@impala.test',
            'request_type' => 'demo',
            'program_industry_id' => $this->industryId,
            'notes' => 'Member housing loans',
            'timezone' => 'America/New_York',
        ]);
    }

    private function admin(): Admin
    {
        return Admin::create(['name' => 'Ops', 'email' => 'ops@tujitume.test', 'password' => Hash::make('secret')]);
    }

    private function approvedDemo(): DemoRequest
    {
        $this->submit()->assertCreated();
        $r = DemoRequest::firstOrFail();
        $this->actingAs($this->admin(), 'admin')->post(route('admin.demo_requests.approve', $r))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull(session('error'), (string) session('error'));

        return $r->fresh();
    }

    private function registrationPayload(string $token, string $email): array
    {
        return [
            'user_type_id' => 4, 'accept_terms' => true, 'invite_token' => $token,
            'first_name' => 'Jane', 'last_name' => 'Wanjiru', 'email' => $email, 'password' => 'Secret123',
            'org_name' => 'Impala SACCO', 'org_display_name' => 'Impala', 'org_legal_name' => 'Impala SACCO Ltd',
            'organization_type' => 'cooperative', 'year_established' => 2010, 'org_email' => 'info@impala.test',
            'org_phone' => '+254700000000', 'org_website' => 'https://impala.test', 'description' => 'Housing SACCO',
            'program_industry_id' => $this->industryId, 'focus_sectors' => ['housing'], 'operating_countries' => ['KE'],
            'target_regions' => ['Nairobi'], 'country' => 'KE', 'region' => 'Nairobi', 'city' => 'Nairobi',
            'financial_year_start_month' => 1, 'workspace_slug' => 'impala',
        ];
    }

    public function test_a_request_is_saved_confirmed_by_email_and_a_second_one_is_refused_while_it_is_reviewed(): void
    {
        $this->submit()->assertCreated();

        $r = DemoRequest::firstOrFail();
        $this->assertSame('pending', $r->status);
        $this->assertSame('demo', $r->request_type);
        $this->assertSame($this->industryId, (int) $r->program_industry_id);
        $this->assertSame('America/New_York', $r->timezone);
        $this->assertDatabaseHas('action_acknowledgements', [
            'action' => 'enquiry_privacy_notice',
            'subject_type' => 'demo_request',
            'subject_id' => $r->id,
            'statement' => \App\Service\Account\ActionAcknowledgement::ENQUIRY_NOTICE,
        ]);
        $this->assertNotNull($this->lastEmailTo('jane@impala.test'), 'thank-you email to the requester');
        $this->assertNotNull($this->lastEmailTo(config('mail.tujitume.contact_email')), 'notice to the team');

        $this->submit(['email' => 'JANE@impala.test'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'request_already_open')
            ->assertJsonFragment(['message' => 'Your "Book a Demo" request is being reviewed. We will email you at jane@impala.test as soon as it is.']);

        // Another kind of request is fine
        $this->submit(['request_type' => 'proposal'])->assertCreated();
        $this->assertSame(2, DemoRequest::count());
    }

    public function test_marketing_subscription_is_optional_and_logged_separately_from_the_enquiry(): void
    {
        $this->submit()->assertCreated();
        $this->assertDatabaseMissing('prospects', ['email' => 'jane@impala.test']);

        $this->submit(['email' => 'updates@impala.test', 'marketing_opt_in' => true])->assertCreated();
        $prospect = \App\Models\Misc\Prospects::where('email', 'updates@impala.test')->firstOrFail();
        $this->assertNotNull($prospect->consent_at);
        $this->assertDatabaseHas('action_acknowledgements', [
            'action' => 'marketing_subscription',
            'subject_type' => 'marketing_prospect',
            'subject_id' => $prospect->id,
            'statement' => \App\Service\Account\ActionAcknowledgement::MARKETING_STATEMENT,
        ]);
        $marketingEmail = (string) $this->lastEmailTo('updates@impala.test')?->getHtmlBody();
        $this->assertStringContainsString('/marketing/confirm/', $marketingEmail);
        $this->assertStringContainsString('/marketing/unsubscribe/', $marketingEmail);
    }

    public function test_approving_a_demo_creates_a_hidden_seven_day_account_whose_link_sets_the_password(): void
    {
        $r = $this->approvedDemo();

        $this->assertSame('trial_active', $r->status);
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $r->trial_expires_at->timestamp, 5);

        $user = User::findOrFail($r->trial_user_id);
        $org = Organization::findOrFail($r->trial_organization_id);
        $this->assertSame(4, (int) $user->user_type_id);
        $this->assertNull($user->password);
        $this->assertTrue($org->is_trial);
        $this->assertSame($this->industryId, (int) $org->program_industry_id);
        $this->assertTrue(Workspace::where('organization_id', $org->id)->where('slug', 'like', 'impala-sacco-demo-%')->exists());
        $this->assertSame('America/New_York', $user->settings?->timezone ?? \App\Models\Auth\UserSetting::where('user_id', $user->id)->value('timezone'));
        $this->assertSame(2, Program::where('organization_id', $org->id)->count());
        $this->assertTrue(BusinessSubscriptions::where('investor_id', $user->id)->where('trial', 1)->exists());

        // A demo account's programs never reach applicants, even when published
        $program = Program::where('organization_id', $org->id)->first();
        $program->update(['visible' => true, 'status' => 'published']);
        $this->assertFalse((bool) $program->fresh()->visible);

        // The emailed link opens on the demo workspace and sets the password (one use)
        $email = $this->lastEmailTo('jane@impala.test');
        $this->assertStringContainsString('.tujitume.test/organization-invitations/accept?token=', (string) $email->getHtmlBody());
        $this->assertStringContainsString('(America/New_York)', (string) $email->getHtmlBody());
        $token = $this->tokenIn($email, 'token');

        $this->postJson('/api/v1/organization-invitations/accept', [
            'token' => $token, 'display_name' => 'Jane', 'phone' => '0700000000',
            'password' => 'Secret123', 'password_confirmation' => 'Secret123', 'accept_terms' => true,
        ])->assertOk();
        $this->assertTrue(Hash::check('Secret123', $user->fresh()->password));
        $this->assertSame('active', OrganizationUserRole::where('user_id', $user->id)->value('status'));

        $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/trial/status')
            ->assertOk()->assertJsonPath('data.is_trial', true);
    }

    public function test_a_rejection_needs_a_reason_and_emails_it(): void
    {
        $this->submit()->assertCreated();
        $r = DemoRequest::firstOrFail();
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')->post(route('admin.demo_requests.reject', $r), [])->assertSessionHasErrors('rejection_reason');
        $this->actingAs($admin, 'admin')->post(route('admin.demo_requests.reject', $r), ['rejection_reason' => 'Outside our region for now'])->assertRedirect();

        $this->assertSame('rejected', $r->fresh()->status);
        $this->assertStringContainsString('Outside our region for now', (string) $this->lastEmailTo('jane@impala.test')->getHtmlBody());
        // Rejected is not open: they may ask again
        $this->submit()->assertCreated();
    }

    public function test_a_proposal_is_sent_from_the_edited_template(): void
    {
        $this->submit(['request_type' => 'proposal'])->assertCreated();
        $r = DemoRequest::firstOrFail();
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')->post(route('admin.demo_requests.templates.save', 'proposal'), [
            'subject' => 'Proposal for {org}', 'body' => "Hi {name},\nPlan: Gold for {program_type}.",
        ])->assertRedirect();
        // The admin page drafts the email only for a request Commercial does not handle (an older one): website pilot and
        // proposal requests are answered from the Commercial console now
        $this->app->forgetInstance(\App\Modules\Commercial\Support\Hooks::REQUEST_STATUS);
        $this->actingAs($admin, 'admin')->get(route('admin.demo_requests.show', $r))
            ->assertOk()->assertSee('Proposal for Impala SACCO')->assertSee('Plan: Gold for SACCO Housing.');

        $this->actingAs($admin, 'admin')->post(route('admin.demo_requests.proposal', $r), [
            'proposal_subject' => 'Proposal for Impala SACCO', 'proposal_body' => "Hi Jane,\nPlan: Gold, USD 29.99 a month.",
        ])->assertRedirect();

        $this->assertSame('proposal_sent', $r->fresh()->status);
        $email = $this->lastEmailTo('jane@impala.test');
        $this->assertSame('Proposal for Impala SACCO', $email->getSubject());
        $this->assertStringContainsString('USD 29.99 a month', (string) $email->getHtmlBody());
    }

    public function test_program_provider_sign_up_needs_a_one_time_invite_for_that_email(): void
    {
        [$invite, $token] = ProgramRegistrationInvite::issue('new@fund.test', 'New Fund');

        $this->postJson('/api/v1/register', $this->registrationPayload('', 'new@fund.test'))->assertStatus(403);
        $this->postJson('/api/v1/register', $this->registrationPayload($token, 'other@fund.test'))->assertStatus(422)->assertJsonValidationErrors('email');

        $this->getJson('/api/v1/program-invites/'.$token)->assertOk()->assertJsonPath('data.email', 'new@fund.test');
        $this->postJson('/api/v1/register', $this->registrationPayload($token, 'new@fund.test'))->assertCreated();

        $this->assertNotNull($invite->fresh()->used_at);
        // Used once: the link no longer works
        $this->getJson('/api/v1/program-invites/'.$token)->assertNotFound();
        $this->postJson('/api/v1/register', $this->registrationPayload($token, 'new@fund.test') + ['workspace_slug' => 'other'])->assertStatus(403);
    }

    public function test_full_access_from_the_demo_goes_through_a_proposal_then_sign_up_replaces_the_demo(): void
    {
        $r = $this->approvedDemo();
        $trialUser = User::findOrFail($r->trial_user_id);

        // Inside the demo, full access only points to a proposal or a pilot: no sign-up link, nothing changes
        $this->actingAs($trialUser, 'sanctum')->postJson('/api/v1/trial/request-full-access')->assertOk()
            ->assertJsonPath('data.proposal', '/request/proposal')->assertJsonPath('data.pilot', '/request/pilot')
            ->assertJsonMissingPath('data.invite_url');
        $this->assertSame(0, ProgramRegistrationInvite::count());
        $this->assertSame('trial_active', $r->fresh()->status);

        // After the proposal is accepted and paid the sign-up link is sent; the same address as the demo is allowed
        // and the demo account stops being reachable
        $token = $this->fullAccessToken($r);
        $this->assertSame('full_access_requested', $r->fresh()->status);
        $this->postJson('/api/v1/register', $this->registrationPayload($token, 'jane@impala.test'))->assertCreated();
        $this->assertSame('registered', $r->fresh()->status);
        $this->assertFalse(User::whereKey($r->trial_user_id)->exists());
        $this->assertSame('Set up your Tujitume workspace', $this->lastEmailTo('jane@impala.test')->getSubject());
    }

    public function test_a_demo_with_an_open_full_access_link_is_kept_past_its_end(): void
    {
        $r = $this->approvedDemo();
        $this->fullAccessToken($r);

        $this->travelTo($r->trial_expires_at->copy()->addHour());
        $this->artisan('demo-trials:sweep')->assertSuccessful();
        $this->assertTrue(Organization::whereKey($r->trial_organization_id)->exists());

        // A link sent after payment lasts until the account is made (a year at most)
        $this->travelTo(now()->addDays(ProgramRegistrationInvite::PAID_VALID_DAYS));
        $this->artisan('demo-trials:sweep')->assertSuccessful();
        $this->assertSame('expired', $r->fresh()->status);
        $this->assertFalse(Organization::whereKey($r->trial_organization_id)->exists());
    }

    /** From a demo, the team starts a proposal or pilot in Commercial for that person: one open lead per kind, tied to the demo account. */
    public function test_the_team_starts_a_proposal_in_commercial_from_a_demo(): void
    {
        config(['commercial.enabled' => true]);
        $r = $this->approvedDemo();
        $admin = Admin::firstOrFail();

        $first = $this->actingAs($admin, 'admin')->post(route('admin.demo_requests.commercial', [$r, 'proposal']));
        $lead = \App\Modules\Commercial\Models\Lead::firstOrFail();
        // The staff panel is on the API's address (ADMIN_URL / API_BASE_URL), which need not be APP_URL (the website)
        $first->assertRedirect(\App\Support\AdminUrl::to('/admin/commercial').'#/leads/'.$lead->id);
        $this->assertSame('request_proposal', $lead->source);
        $this->assertSame((int) $r->trial_user_id, (int) $lead->account_user_id);
        $this->assertSame(strtolower($r->email), $lead->contact_email);
        $this->assertNull($lead->organization_id, 'a demo organization is never the customer organization');

        // Again: the open one is reused; a pilot is its own lead
        $this->actingAs($admin, 'admin')->post(route('admin.demo_requests.commercial', [$r, 'proposal']))->assertRedirect();
        $this->actingAs($admin, 'admin')->post(route('admin.demo_requests.commercial', [$r, 'pilot']))->assertRedirect();
        $this->assertSame(1, \App\Modules\Commercial\Models\Lead::where('source', 'request_proposal')->count());
        $this->assertSame(1, \App\Modules\Commercial\Models\Lead::where('source', 'start_pilot')->count());

        $this->actingAs($admin, 'admin')->get(route('admin.demo_requests.show', $r))->assertOk()->assertSee($lead->reference);
    }

    public function test_admin_pages_render(): void
    {
        $r = $this->approvedDemo();
        $admin = Admin::firstOrFail();

        foreach (['pending', 'trials', 'converted', 'closed', 'all'] as $tab) {
            $this->actingAs($admin, 'admin')->get(route('admin.demo_requests.index', ['status' => $tab]))->assertOk();
        }
        $this->actingAs($admin, 'admin')->get(route('admin.demo_requests.index', ['status' => 'trials']))->assertSee('Impala SACCO');
        $this->actingAs($admin, 'admin')->get(route('admin.demo_requests.show', $r))->assertOk()->assertSee('Demo account (temporary)');

        // Demo Requests lists Book a Demo only (owner, 2026-12-07); pilots and proposals are leads in Commercial
        DemoRequest::create(['name' => 'Pilot Person', 'org' => 'Pilot Org Ltd', 'email' => 'pilot@pilot.test', 'request_type' => DemoRequest::TYPE_PILOT, 'status' => DemoRequest::STATUS_PENDING]);
        $this->actingAs($admin, 'admin')->get(route('admin.demo_requests.index', ['status' => 'all']))->assertOk()->assertSee('Impala SACCO')->assertDontSee('Pilot Org Ltd');
        $this->actingAs($admin, 'admin')->get(route('admin.demo_requests.index', ['type' => 'info']))->assertOk();
        $this->actingAs($admin, 'admin')->get(route('admin.demo_requests.templates'))->assertOk();
        $this->actingAs($admin, 'admin')->get(route('admin.demo_requests.invites'))->assertOk();

        $newEnd = now()->addDays(3)->setTimezone($r->displayTimezone())->seconds(0);
        $this->actingAs($admin, 'admin')->post(route('admin.demo_requests.extend', $r), [
            'ends_at' => $newEnd->format('Y-m-d\\TH:i'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta($newEnd->timestamp, $r->fresh()->trial_expires_at->timestamp, 5);

        $earlierEnd = now()->addHours(6)->setTimezone($r->displayTimezone())->seconds(0);
        $this->actingAs($admin, 'admin')->post(route('admin.demo_requests.extend', $r), [
            'ends_at' => $earlierEnd->format('Y-m-d\\TH:i'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta($earlierEnd->timestamp, $r->fresh()->trial_expires_at->timestamp, 5);

        $this->actingAs($admin, 'admin')->post(route('admin.demo_requests.invites.create'), ['email' => 'cold@lead.test'])->assertRedirect();
        $this->assertTrue(ProgramRegistrationInvite::where('email', 'cold@lead.test')->exists());

        // Guests cannot reach the admin pages
        $this->app['auth']->forgetGuards();
        $this->get(route('admin.demo_requests.index'))->assertRedirect();
    }

    public function test_the_admin_opens_a_demo_account_once_with_a_short_sign_in_that_cannot_request_full_access(): void
    {
        $r = $this->approvedDemo();

        $redirect = $this->actingAs(Admin::firstOrFail(), 'admin')->post(route('admin.demo_requests.open-account', $r))->assertRedirect();
        $this->assertSame(1, preg_match('/auth\/admin-view\?code=([A-Za-z0-9]{64})/', (string) $redirect->headers->get('Location'), $m));
        $this->app['auth']->forgetGuards();

        $token = $this->postJson('/api/v1/auth/admin-view', ['code' => $m[1]])->assertOk()->json('token');
        $this->postJson('/api/v1/auth/admin-view', ['code' => $m[1]])->assertForbidden(); // once

        $sanctum = \Laravel\Sanctum\PersonalAccessToken::findToken($token);
        $this->assertSame((int) $r->trial_user_id, (int) $sanctum->tokenable_id);
        $this->assertStringStartsWith('admin-view:', $sanctum->name);
        $this->assertEqualsWithDelta(now()->addHours(2)->timestamp, $sanctum->expires_at->timestamp, 5);

        $this->withToken($token)->getJson('/api/v1/trial/status')->assertOk()->assertJsonPath('data.admin_view', true);
        $this->withToken($token)->postJson('/api/v1/trial/request-full-access')->assertForbidden();
        $this->assertNull($r->fresh()->full_access_requested_at);
    }

    /** A demo is never verified, and its wallets hold test money only (DemoMoney; owner 2026-12-07) — never a real LIPR wallet. */
    public function test_a_demo_account_is_not_asked_for_kyc_and_sets_up_a_test_money_wallet_itself(): void
    {
        $r = $this->approvedDemo();
        $user = User::findOrFail($r->trial_user_id);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/kyc')->assertForbidden();
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/kyc/submit')->assertForbidden();
        $this->assertNull($user->fresh()->lipr_wallet, 'a demo starts with no wallet, like a real account');
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/lipr-onboard')->assertOk();
        $this->assertStringStartsWith('demo-', (string) $user->fresh()->lipr_wallet);
    }

    public function test_the_emails_always_come_from_tujitume_even_to_someone_in_an_organisation(): void
    {
        $owner = User::factory()->create(['user_type_id' => 4, 'email' => 'jane@impala.test']);
        $org = Organization::create(['owner_user_id' => $owner->id, 'name' => 'Amari', 'legal_name' => 'Amari', 'organization_type' => 'other',
            'email' => 'jane@impala.test', 'focus_sectors' => [], 'operating_countries' => [], 'target_regions' => [], 'financial_year_start_month' => 1, 'status' => 'active']);
        $owner->update(['organization_id' => $org->id]);

        $this->submit()->assertCreated();

        $mail = $this->lastEmailTo('jane@impala.test');
        $this->assertNotNull($mail);
        $this->assertStringNotContainsString('Amari', collect($mail->getFrom())->map->getName()->implode(' '));
        $this->assertStringNotContainsString('The Amari', (string) $mail->getHtmlBody());
        $this->assertStringContainsString('Tujitume', (string) $mail->getHtmlBody());
    }

    public function test_the_demo_ready_email_is_short_points_full_access_to_a_proposal_or_pilot_and_the_demo_is_in_shillings(): void
    {
        $r = $this->approvedDemo();

        $ready = $this->lastEmailTo('jane@impala.test');
        $this->assertSame('Your Tujitume demo account is ready', $ready->getSubject());
        $html = (string) $ready->getHtmlBody();
        // Full access goes through a proposal or a pilot in the demo's own workspace: no account straight from the email
        $this->assertStringNotContainsString('Create your full account', $html);
        $this->assertStringNotContainsString('invite=', $html);
        $this->assertSame(1, preg_match('#href="(https?://[^"/]+)/request/proposal"#', $html, $proposal), 'Request a proposal link');
        $this->assertStringContainsString($proposal[1].'/request/pilot', $html);
        $this->assertStringContainsString($proposal[1].'/organization-invitations/accept', $html, 'same workspace as the demo');
        $this->assertSame(0, ProgramRegistrationInvite::count());
        $this->assertSame('trial_active', $r->fresh()->status);

        $program = Program::where('organization_id', $r->trial_organization_id)->firstOrFail();
        $this->assertSame('KES', $program->currency);
        $this->assertEquals(250000, (float) $program->funding_per_business);
        $this->assertSame('KES', \App\Models\Auth\UserSetting::where('user_id', $r->trial_user_id)->value('currency'));

        // Once the proposal is accepted and paid, the emailed sign-up link opens the full account
        $token = $this->fullAccessToken($r);
        $this->postJson('/api/v1/register', $this->registrationPayload($token, 'jane@impala.test'))->assertCreated();
        $this->assertSame('registered', $r->fresh()->status);
    }

    public function test_the_sign_up_link_brings_the_phone_given_in_the_demo_and_sign_up_frees_it(): void
    {
        $r = $this->approvedDemo();
        $demoUser = User::findOrFail($r->trial_user_id);
        $demoUser->update(['phone' => '+254712345678']);

        $m = [1 => $this->fullAccessToken($r)];

        $this->getJson('/api/v1/program-invites/'.$m[1])->assertOk()
            ->assertJsonPath('data.email', 'jane@impala.test')
            ->assertJsonPath('data.phone', '+254712345678')
            ->assertJsonPath('data.org_name', 'Impala SACCO');

        $this->postJson('/api/v1/register', ['phone' => '+254712345678'] + $this->registrationPayload($m[1], 'jane@impala.test'))->assertCreated();
        $this->assertNull($demoUser->fresh(), 'the demo account is gone');
        $this->assertSame(1, User::where('phone', '+254712345678')->count());
    }

    public function test_the_full_account_keeps_the_demo_password_so_sign_up_does_not_ask_again(): void
    {
        $r = $this->approvedDemo();
        $demoUser = User::findOrFail($r->trial_user_id);
        $demoUser->update(['password' => 'DemoPass123']);

        $m = [1 => $this->fullAccessToken($r)];
        $this->getJson('/api/v1/program-invites/'.$m[1])->assertOk()->assertJsonPath('data.password_set', true);

        $payload = $this->registrationPayload($m[1], 'jane@impala.test');
        unset($payload['password']);
        $id = $this->postJson('/api/v1/register', $payload)->assertCreated()->json('user.id');

        $this->assertTrue(Hash::check('DemoPass123', User::findOrFail($id)->password));
        $this->assertTrue(\Illuminate\Support\Facades\Auth::guard('web')->validate(['email' => 'jane@impala.test', 'password' => 'DemoPass123']));
    }

    public function test_without_a_demo_password_sign_up_still_needs_one(): void
    {
        [, $token] = ProgramRegistrationInvite::issue('new@impala.test', 'New Person');
        $this->getJson('/api/v1/program-invites/'.$token)->assertOk()->assertJsonPath('data.password_set', false);

        $payload = $this->registrationPayload($token, 'new@impala.test');
        unset($payload['password']);
        $this->postJson('/api/v1/register', $payload)->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_a_demo_organisation_never_brands_emails_but_the_real_account_does(): void
    {
        $r = $this->approvedDemo();
        $this->assertFalse(\App\Service\Notification\EmailBrand::forEmail('jane@impala.test')['custom']);
        $this->assertSame('Tujitume', \App\Service\Notification\EmailBrand::forEmail('jane@impala.test')['name']);

        $m = [1 => $this->fullAccessToken($r)];
        $this->postJson('/api/v1/register', $this->registrationPayload($m[1], 'jane@impala.test'))->assertCreated();

        $brand = \App\Service\Notification\EmailBrand::forEmail('jane@impala.test');
        $this->assertTrue($brand['custom']);
        $this->assertSame('Impala SACCO', $brand['name']);
    }

    public function test_old_direct_sign_up_links_of_demos_are_cancelled_but_admin_and_paid_ones_are_kept(): void
    {
        $r = $this->approvedDemo();
        // Sent before 2026-12-08 with the demo-ready email / the old "Get full access" button
        [$old, $oldToken] = ProgramRegistrationInvite::issue('old@demo.test', 'Old', $r->id);
        [$byAdmin] = ProgramRegistrationInvite::issue('admin@demo.test', 'Admin', $r->id, Admin::firstOrFail()->id);
        [$paid] = ProgramRegistrationInvite::issue('paid@demo.test', 'Paid', $r->id);
        [$plain] = ProgramRegistrationInvite::issue('plain@fund.test', 'Plain');
        $lead = \App\Modules\Commercial\Models\Lead::create(['reference' => 'LEAD-R-1', 'source' => 'request_proposal', 'org_name' => 'Paid Org',
            'contact_name' => 'P', 'contact_email' => 'paid@demo.test', 'status' => 'accepted']);
        \App\Modules\Commercial\Models\Proposal::create(['lead_id' => $lead->id, 'number' => 'PROP-R-1', 'version' => 1, 'status' => 'accepted',
            'currency' => 'USD', 'billing_period' => 'monthly', 'control_mode' => 'admin_approval',
            'credit_terms' => ['usage_period' => 'monthly', 'rollover' => false, 'validity_days' => 31], 'accepted_at' => now(), 'review_after_days' => 60]);

        $this->artisan('demo-trials:revoke-direct-signups')->expectsOutputToContain('1 link(s) would be cancelled')->assertSuccessful();
        $this->assertNotNull(ProgramRegistrationInvite::findUsable($oldToken), 'a dry run changes nothing');

        $this->artisan('demo-trials:revoke-direct-signups', ['--apply' => true])->expectsOutputToContain('Cancelled 1 link(s)')->assertSuccessful();
        $this->assertSame('revoked', $old->fresh()->state());
        foreach ([$byAdmin, $paid, $plain] as $kept) $this->assertSame('open', $kept->fresh()->state(), $kept->email);
        $this->postJson('/api/v1/register', $this->registrationPayload($oldToken, 'old@demo.test'))->assertStatus(403);
    }
}
