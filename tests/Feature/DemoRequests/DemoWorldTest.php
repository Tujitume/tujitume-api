<?php

namespace Tests\Feature\DemoRequests;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\DemoRequest;
use App\Models\Misc\Event;
use App\Models\Organizations\Organization;
use App\Models\ProgramIndustry;
use App\Models\Programs\Program;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundReviewer;
use App\Models\Services\Services;
use App\Service\Demo\DemoMoney;
use App\Service\Demo\DemoServices;
use App\Service\DemoRequests\TrialAccountService;
use Database\Seeders\ProgramIndustrySeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * A demo is "a dead universe" (owner, 2026-12-07): it comes with sample programs, made-up Business Coaches and sample
 * services for its industry; nothing made in it is seen outside it, nothing is mailed to its made-up people, and it is
 * all deleted with the demo.
 */
class DemoWorldTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DemoMoney::reset();
        $this->seed([RoleSeeder::class, ProgramIndustrySeeder::class]);
    }

    protected function tearDown(): void
    {
        DemoMoney::reset();
        parent::tearDown();
    }

    private function demo(string $industry = 'diaspora-construction', string $email = 'owner@acme.test'): array
    {
        $request = DemoRequest::create([
            'name' => 'Demo Owner', 'org' => 'Acme Housing', 'email' => $email,
            'program_industry_id' => ProgramIndustry::where('url', $industry)->value('id'),
            'request_type' => DemoRequest::TYPE_DEMO, 'status' => DemoRequest::STATUS_PENDING,
        ]);
        app(TrialAccountService::class)->create($request);
        $request->refresh();

        return [User::findOrFail($request->trial_user_id), Organization::findOrFail($request->trial_organization_id), $request];
    }

    private function realUser(): User
    {
        return User::create(['first_name' => 'Real', 'last_name' => 'Person', 'email' => 'real@acme.test', 'password' => 'Secret123', 'user_type_id' => 4]);
    }

    private function event(User $by, string $name): Event
    {
        return Event::create([
            'user_id' => $by->id, 'event_name' => $name, 'event_type' => 'Workshop', 'sector' => 'Housing',
            'start_date' => now()->addDays(3), 'end_date' => now()->addDays(3)->addHours(2), 'timezone' => 'Africa/Nairobi',
            'location_type' => 'virtual', 'description' => 'Test', 'cost_type' => 'free', 'cover_image' => 'files/x.png',
        ]);
    }

    public function test_a_demo_gets_a_single_round_and_a_live_three_round_program_with_made_up_coaches(): void
    {
        [$owner, $org] = $this->demo();

        $programs = Program::where('organization_id', $org->id)->get()->keyBy('program_type');
        $this->assertCount(2, $programs);
        $this->assertTrue($programs->every(fn ($p) => ! $p->visible));

        $single = $programs['single_round'];
        $this->assertSame('draft', $single->status);
        $this->assertSame(1, ProgramRound::where('program_id', $single->id)->count());

        $multi = $programs['multi_round'];
        $this->assertSame('published', $multi->status);
        $rounds = ProgramRound::where('program_id', $multi->id)->orderBy('round_number')->get();
        $this->assertCount(3, $rounds);
        [$r1, $r2, $r3] = $rounds;
        $this->assertSame(['published', 'ai_only', 'owner_only'], [$r1->status, $r1->review_method, $r1->assignment_type]);
        $this->assertNotNull($r1->ai_only_acknowledged_at);
        $this->assertSame(['draft', 'both'], [$r2->status, $r2->assignment_type]);
        $this->assertSame(['draft', 'internal'], [$r3->status, $r3->assignment_type]);
        $this->assertEqualsCanonicalizing(['internal', 'internal', 'external', 'external'], RoundReviewer::where('round_id', $r2->id)->pluck('reviewer_type')->all());
        $this->assertEqualsCanonicalizing(['internal', 'internal'], RoundReviewer::where('round_id', $r3->id)->pluck('reviewer_type')->all());

        // Every step of every round is set up, so the wizard and the overview show them ready
        $config = app(\App\Service\Program\RoundConfiguration::class);
        foreach ([$single->rounds()->first(), $r1, $r2, $r3] as $round) {
            $this->assertSame([], $config->readiness($round)['missing'], $round->round_name);
        }

        // The made-up people: reserved addresses, no password, in the demo organization only
        $fake = User::where('organization_id', $org->id)->where('id', '!=', $owner->id)->get();
        $this->assertCount(13, $fake); // 2 team members, 2 Business Coaches, 1 service provider, 8 sample applicants
        $this->assertTrue($fake->every(fn ($u) => str_ends_with($u->email, '@demo.invalid') && $u->password === null));
        $this->assertSame(2, OrganizationUserRole::where('organization_id', $org->id)->where('status', 'active')->count());
    }

    public function test_nothing_is_ever_mailed_to_a_made_up_address(): void
    {
        config(['mail.default' => 'array']);
        $sent = fn () => app('mailer')->getSymfonyTransport()->messages();

        Mail::raw('Hello', fn ($m) => $m->to('grace.wanjiru.1@demo.invalid'));
        $this->assertCount(0, $sent());

        Mail::raw('Hello', fn ($m) => $m->to('real@acme.test')->cc('peter.kamau.1@demo.invalid'));
        $this->assertCount(1, $sent());
        $message = $sent()->first()->getOriginalMessage();
        $this->assertSame([], $message->getCc());
        $this->assertSame('real@acme.test', $message->getTo()[0]->getAddress());
    }

    public function test_a_demo_sees_only_its_own_sample_services_for_its_industry_and_nobody_else_sees_them(): void
    {
        [$owner, $org] = $this->demo('sme-finance');
        $real = $this->realUser();
        $realService = Services::create(['user_id' => $real->id, 'name' => 'A real service', 'price' => 1000, 'active' => 1]);

        $this->actingAs($owner);
        $this->getJson('/api/v1/latServicesAuth?all=1')->assertOk()->assertJsonMissing(['name' => 'A real service']);
        $seen = Services::pluck('name')->all();
        $this->assertEqualsCanonicalizing(DemoServices::namesFor('sme-finance'), $seen);
        $this->assertNull(Services::find($realService->id), 'a demo never books a real provider');

        $this->app['auth']->forgetGuards();
        $this->actingAs($real);
        $this->assertSame(['A real service'], Services::pluck('name')->all());
        $this->app['auth']->forgetGuards();
        $this->assertSame(['A real service'], Services::pluck('name')->all(), 'visitors');
        $this->assertSame(7, DB::table('services')->count());
    }

    public function test_events_made_in_a_demo_are_never_seen_outside_it(): void
    {
        [$owner] = $this->demo();
        $real = $this->realUser();
        $demoEvent = $this->event($owner, 'Demo launch');
        $this->event($real, 'Real launch');

        $this->getJson('/api/v1/all-events')->assertOk()->assertJsonMissing(['event_name' => 'Demo launch'])->assertJsonFragment(['event_name' => 'Real launch']);

        $this->actingAs($real);
        $this->assertNull(Event::find($demoEvent->id));

        $this->app['auth']->forgetGuards();
        $this->actingAs($owner);
        $this->assertEqualsCanonicalizing(['Demo launch', 'Real launch'], Event::pluck('event_name')->all());
    }

    public function test_the_live_program_has_sample_applicants_some_scored_by_ai_and_some_waiting_and_the_ai_never_runs(): void
    {
        [$owner, $org] = $this->demo();
        $program = Program::where('organization_id', $org->id)->where('program_type', 'multi_round')->firstOrFail();
        $round1 = ProgramRound::where('program_id', $program->id)->where('round_number', 1)->firstOrFail();

        $applications = \App\Models\Programs\ProgramApplication::where('program_id', $program->id)->get();
        $this->assertCount(8, $applications);
        $this->assertTrue($applications->every(fn ($a) => (int) $a->current_round_id === $round1->id && str_ends_with($a->email, '@demo.invalid')));
        $scored = $applications->where('round_status', 'scored');
        $this->assertCount(5, $scored);
        $this->assertCount(3, $applications->where('round_status', 'submitted'));
        // Above and below the round's bar (60): some can move on, some cannot
        $this->assertTrue($scored->contains(fn ($a) => $a->is_eligible_to_advance) && $scored->contains(fn ($a) => ! $a->is_eligible_to_advance));
        $score = \App\Models\Programs\Rounds\ApplicationScore::where('round_id', $round1->id)->firstOrFail();
        $this->assertSame('ai', $score->source);
        $this->assertNotEmpty($score->criterion_scores[0]['comment']);
        $this->assertSame(5, \App\Models\Programs\Ai\ApplicationAiReview::where('round_id', $round1->id)->where('status', 'ready')->count());

        // The owner sees them on the round page
        $this->actingAs($owner, 'sanctum')->getJson("/api/v1/programs/rounds/{$round1->id}/applications")->assertOk()
            ->assertJsonFragment(['startup_name' => 'Mavuno Fresh Produce']);

        // The AI is never asked to review a demo's applicants: no tokens are spent on made-up people
        config(['ai_review.enabled' => true]);
        $waiting = $applications->firstWhere('round_status', 'submitted');
        $this->assertNull(app(\App\Service\AiReview\AiReviewDispatcher::class)->dispatchFor($waiting->fresh(), $round1));
        \Illuminate\Support\Facades\Queue::fake();
        $this->artisan('ai-reviews:sweep')->assertSuccessful();
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
        $this->assertSame(5, \App\Models\Programs\Ai\ApplicationAiReview::where('round_id', $round1->id)->count());
    }

    public function test_ending_the_demo_deletes_its_programs_people_services_and_events(): void
    {
        [$owner, $org, $request] = $this->demo();
        $this->event($owner, 'Demo launch');

        app(TrialAccountService::class)->purge($request, DemoRequest::STATUS_EXPIRED);

        $this->assertSame(0, Program::where('organization_id', $org->id)->count());
        $this->assertSame(0, User::where('email', 'like', '%@demo.invalid')->count());
        $this->assertSame(0, DB::table('services')->count());
        $this->assertSame(0, DB::table('smilestones')->count());
        $this->assertSame(0, DB::table('events')->count());
        $this->assertSame(0, DB::table('round_reviewers')->count());
        $this->assertSame(0, DB::table('demo_wallets')->count());
        $this->assertSame(0, DB::table('program_applications')->count());
        $this->assertSame(0, DB::table('application_scores')->count());
        $this->assertSame(0, DB::table('application_ai_reviews')->count());
    }

    public function test_once_a_demo_ends_it_can_do_nothing_even_before_the_cleanup_runs(): void
    {
        config(['commercial.enabled' => true]); // the request page after a demo ends is a commercial route (off by default, as in CI)
        [$owner, $org, $request] = $this->demo();
        $owner->forceFill(['password' => bcrypt('DemoPass2026')])->save();
        $token = $owner->createToken('main')->plainTextToken;
        $as = fn () => $this->withHeader('Authorization', 'Bearer '.$token);

        $as()->getJson('/api/v1/programs/organization-wallet')->assertOk();

        $this->travelTo($org->trial_expires_at->copy()->addSecond());
        // Someone using the demo right up to its end (a session idle that long would have timed out anyway)
        \Laravel\Sanctum\PersonalAccessToken::query()->update(['last_used_at' => now(), 'created_at' => now()]);
        $this->app['auth']->forgetGuards();

        $as()->getJson('/api/v1/programs/organization-wallet')->assertForbidden()->assertJson(['code' => 'demo_ended']);
        $as()->postJson('/api/v1/programs/organization-wallet/setup')->assertForbidden()->assertJson(['code' => 'demo_ended']);
        $as()->postJson('/api/v1/lipr-onboard')->assertForbidden();
        $this->assertNull($owner->fresh()->lipr_wallet, 'nothing happened');
        // It can still say why, and sign out; public pages work as for anyone
        $as()->getJson('/api/v1/trial/status')->assertOk();
        $as()->getJson('/api/v1/all-events')->assertOk();
        // Signing in again is refused (a fresh request, as in the browser)
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->withHeaders(['Authorization' => '']);
        $ended = $this->postJson('/api/v1/login', ['email' => $owner->email, 'password' => 'DemoPass2026', 'browserLoginCheck' => true])
            ->assertJson(['code' => 'demo_ended', 'auth' => false]);
        $proposalAccess = $ended->json('proposal_access_token');
        expect($proposalAccess)->toBeString()->not->toBeEmpty();
        expect($ended->json('request_type'))->toBeNull(); // no request started yet: the sign-in page offers both
        $this->withToken($proposalAccess)->getJson('/api/v1/public/commercial/expired-demo/requests/proposal')
            ->assertOk()->assertJsonPath('data.can_manage', true)->assertJsonPath('data.expired_demo', true)
            ->assertJsonPath('data.answers.email', $owner->email);
        expect(\App\Modules\Commercial\Models\Lead::where('account_user_id', $owner->id)->where('source', 'request_proposal')->exists())->toBeTrue();
        // Signing in again goes straight back to that request, outside the dashboard (owner, 2026-12-08)
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => '']);
        $this->postJson('/api/v1/login', ['email' => $owner->email, 'password' => 'DemoPass2026', 'browserLoginCheck' => true])
            ->assertJson(['code' => 'demo_ended', 'auth' => false, 'request_type' => 'proposal']);
        $this->artisan('demo-trials:sweep')->assertSuccessful();
        expect($owner->fresh())->not->toBeNull(); // retained only as the locked identity behind the open request
        // The scoped token is not an account session and cannot reopen any dashboard API.
        $this->withToken($proposalAccess)->getJson('/api/v1/programs/organization-wallet')->assertUnauthorized();

        // The team extends it: it works again
        app(TrialAccountService::class)->extend($request->fresh(), 2);
        $this->app['auth']->forgetGuards();
        $as()->getJson('/api/v1/programs/organization-wallet')->assertOk();
    }
}
