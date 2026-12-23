<?php

namespace Tests\Feature\Programs;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Models\Misc\Event;
use App\Models\Organizations\Organization;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\ProgramMilestone;
use App\Models\Programs\ProgramWatchlist;
use App\Models\Programs\Rounds\ApplicationScore;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundReviewer;
use App\Service\TestMode\TestMode;

/**
 * The security fixes made before Phase 1 (docs/program-expansion/QUESTIONS.md Q-22, PERMISSION_MATRIX.md §8).
 * S-02 (program metadata) is tested in ProgramMetadataTest.
 */
class SecurityBatchTest extends ProgramTestCase
{
    private const ROLE_IDS = ['super_admin' => 10001, 'editor' => 10002, 'viewer' => 10003, 'internal_reviewer' => 10004];

    private function role(string $name): Role
    {
        return Role::find(self::ROLE_IDS[$name]) ?? Role::forceCreate(['id' => self::ROLE_IDS[$name], 'name' => $name, 'access_types' => '[]']);
    }

    /** A team member of the fixture organization. */
    private function member(string $role, string $status = 'active'): User
    {
        $person = User::factory()->create(['user_type_id' => 4, 'organization_id' => $this->organization->id]);
        OrganizationUserRole::create([
            'organization_id' => $this->organization->id, 'user_id' => $person->id, 'role_id' => $this->role($role)->id,
            'status' => $status, 'accepted_at' => $status === 'active' ? now() : null, 'invited_at' => now()->subDay(),
        ]);

        return $person;
    }

    /** The owner of another organization, with its own program. */
    private function otherOrganizationOwner(): User
    {
        $owner = User::factory()->create(['user_type_id' => 4]);
        $organization = Organization::factory()->create(['owner_user_id' => $owner->id]);
        $owner->update(['organization_id' => $organization->id]);
        $this->createVerifiedKyc($owner, 'organization', $organization->id);
        \App\Models\Business\BusinessSubscriptions::create(['plan' => 'gold', 'investor_id' => $owner->id, 'amount' => 29.99,
            'start_date' => now(), 'expire_date' => now()->addYear(), 'token_remaining' => 30, 'trial' => 0, 'active' => 1]);

        return $owner->fresh();
    }

    // ── S-01: bulk milestone release ─────────────────────────────────────────────────────────────

    private function milestone(): ProgramMilestone
    {
        return ProgramMilestone::factory()->create(['app_id' => $this->application->id, 'is_template' => false, 'status' => 'pending', 'amount' => 5000]);
    }

    private function releaseBulk(array $payload)
    {
        return $this->postJson('/api/v1/programs/program-milestone-release-bulk', $payload);
    }

    public function test_s01_bulk_release_validates_its_input(): void
    {
        $this->milestone();
        $this->actingAsOrgOwner();

        $this->releaseBulk([])->assertUnprocessable()->assertJsonValidationErrors(['pitch_ids', 'stripeToken']);
        $this->releaseBulk(['pitch_ids' => 'all', 'stripeToken' => 'tok'])->assertUnprocessable()->assertJsonValidationErrors(['pitch_ids']);
        $this->releaseBulk(['pitch_ids' => [$this->application->id, $this->application->id], 'stripeToken' => 'tok'])
            ->assertUnprocessable()->assertJsonValidationErrors(['pitch_ids.0']);
    }

    public function test_s01_another_organization_cannot_release_and_nothing_changes(): void
    {
        $milestone = $this->milestone();
        $this->actingAs($this->otherOrganizationOwner(), 'sanctum');

        $this->releaseBulk(['pitch_ids' => [$this->application->id], 'stripeToken' => 'tok_visa'])
            ->assertNotFound()->assertJsonPath('message', 'Application not found.');

        $this->assertSame('pending', $milestone->fresh()->status);
        $this->assertEquals(100000, (float) $this->wallet->fresh()->balance);
    }

    public function test_s01_an_applicant_cannot_release(): void
    {
        $milestone = $this->milestone();
        $this->actingAsApplicant();

        $this->releaseBulk(['pitch_ids' => [$this->application->id], 'stripeToken' => 'tok_visa'])->assertNotFound();
        $this->assertSame('pending', $milestone->fresh()->status);
    }

    public function test_s01_a_team_editor_who_did_not_create_the_program_is_refused(): void
    {
        $milestone = $this->milestone();
        $this->actingAs($this->member('editor'), 'sanctum');

        $this->releaseBulk(['pitch_ids' => [$this->application->id], 'stripeToken' => 'tok_visa'])
            ->assertForbidden()->assertJsonPath('message', 'Only the program owner can release funds.');
        $this->assertSame('pending', $milestone->fresh()->status);
    }

    public function test_s01_one_foreign_or_unknown_id_refuses_the_whole_request(): void
    {
        $milestone = $this->milestone();
        $other = $this->otherOrganizationOwner();
        $foreignProgram = Program::factory()->create(['user_id' => $other->id, 'status' => 'published']);
        $foreign = ProgramApplication::factory()->create(['program_id' => $foreignProgram->id, 'user_id' => $this->applicantUser->id, 'program_owner_id' => $other->id]);
        $this->actingAsOrgOwner();

        $this->releaseBulk(['pitch_ids' => [$this->application->id, $foreign->id], 'stripeToken' => 'tok_visa'])->assertNotFound();
        $this->releaseBulk(['pitch_ids' => [$this->application->id, 999999], 'stripeToken' => 'tok_visa'])->assertNotFound();
        $this->assertSame('pending', $milestone->fresh()->status);
    }

    public function test_s01_an_application_without_a_milestone_is_refused_before_any_charge(): void
    {
        $this->actingAsOrgOwner();

        $this->releaseBulk(['pitch_ids' => [$this->application->id], 'stripeToken' => 'tok_visa'])->assertUnprocessable();
        $this->assertEquals(100000, (float) $this->wallet->fresh()->balance);
    }

    // ── S-15: the open cache-clearing route ──────────────────────────────────────────────────────

    public function test_s15_the_cache_clearing_route_is_gone(): void
    {
        $this->get('/api/clear')->assertNotFound();
    }

    // ── S-07: program bookmarks (watchlist) ──────────────────────────────────────────────────────

    public function test_s07_only_applications_of_your_own_programs_can_be_bookmarked(): void
    {
        $this->actingAs($this->otherOrganizationOwner(), 'sanctum');
        $this->getJson("/api/v1/programs/store-watchlist/{$this->application->id}")->assertNotFound();
        $this->getJson('/api/v1/programs/store-watchlist/abc')->assertNotFound();
        $this->getJson('/api/v1/programs/store-watchlist/999999')->assertNotFound();
        $this->assertSame(0, ProgramWatchlist::count());

        $this->actingAsOrgOwner();
        $this->getJson("/api/v1/programs/store-watchlist/{$this->application->id}")->assertOk()->assertJsonPath('message', 'Added to watchlist');
        $this->getJson('/api/v1/programs/get-watchlist')->assertOk()->assertJsonCount(1, 'pitches')
            ->assertJsonPath('pitches.0.id', $this->application->id)
            ->assertJsonMissingPath('pitches.0.program');
        $this->getJson("/api/v1/programs/store-watchlist/{$this->application->id}")->assertOk()->assertJsonPath('message', 'Removed from watchlist');
    }

    public function test_s07_an_old_bookmark_of_another_organizations_application_is_not_returned(): void
    {
        $other = $this->otherOrganizationOwner();
        ProgramWatchlist::create(['pitch_id' => $this->application->id, 'program_owner_id' => $other->id]);

        $this->actingAs($other, 'sanctum')->getJson('/api/v1/programs/get-watchlist')->assertOk()->assertJsonCount(0, 'pitches');
    }

    // ── S-08: events ─────────────────────────────────────────────────────────────────────────────

    private function event(User $owner): Event
    {
        return Event::create([
            'user_id' => $owner->id, 'event_name' => 'Summit', 'event_type' => 'conference', 'sector' => 'Agriculture',
            'start_date' => now()->addDays(10)->toDateTimeString(), 'end_date' => now()->addDays(11)->toDateTimeString(),
            'timezone' => 'Africa/Nairobi', 'location_type' => 'in-person', 'city' => 'Nairobi', 'country' => 'Kenya',
            'description' => 'About', 'cost_type' => 'free', 'cover_image' => 'events/cover.jpg', 'active' => 1,
        ]);
    }

    public function test_s08_only_the_events_creator_can_change_it(): void
    {
        $event = $this->event($this->orgUser);

        foreach ([$this->applicantUser, $this->otherOrganizationOwner(), $this->member('editor')] as $someoneElse) {
            $this->actingAs($someoneElse, 'sanctum');
            $this->postJson('/api/v1/event-update', ['id' => $event->id, 'event_name' => 'Hijacked'])->assertForbidden();
            $this->putJson("/api/v1/events/{$event->id}", ['event_name' => 'Hijacked'])->assertForbidden();
            $this->postJson('/api/v1/event-deactivate', ['id' => $event->id])->assertForbidden();
            $this->postJson('/api/v1/event-activate', ['id' => $event->id])->assertForbidden();
        }

        $this->assertSame('Summit', $event->fresh()->event_name);
        $this->assertSame(1, (int) $event->fresh()->active);
    }

    public function test_s08_a_missing_event_answers_not_found(): void
    {
        $this->actingAsOrgOwner();
        $this->postJson('/api/v1/event-update', ['id' => 999999])->assertNotFound();
        $this->postJson('/api/v1/event-deactivate', ['id' => 999999])->assertNotFound();
        $this->postJson('/api/v1/event-activate', [])->assertUnprocessable();
    }

    public function test_s08_the_creator_still_manages_their_event(): void
    {
        $event = $this->event($this->orgUser);
        $this->actingAsOrgOwner();

        $this->postJson('/api/v1/event-deactivate', ['id' => $event->id])->assertOk();
        $this->assertSame(0, (int) $event->fresh()->active);
        $this->postJson('/api/v1/event-activate', ['id' => $event->id])->assertOk();
        $this->assertSame(1, (int) $event->fresh()->active);
        // Past the ownership check: the (incomplete) form is then validated, and its mistakes answer 422, not 500
        $this->postJson('/api/v1/event-update', ['id' => $event->id, 'event_name' => 'Renamed'])
            ->assertUnprocessable()->assertJsonValidationErrors(['event_type', 'start_date']);
        $this->assertSame('Summit', $event->fresh()->event_name);
    }

    // ── S-04: removing one Business Coach from a round ───────────────────────────────────────────

    public function test_s04_removing_a_coach_removes_only_that_coach(): void
    {
        $second = User::factory()->create(['user_type_id' => 6]);
        RoundReviewer::create(['round_id' => $this->round->id, 'user_id' => $this->reviewerUser->id]);
        RoundReviewer::create(['round_id' => $this->round->id, 'user_id' => $second->id]);
        $this->actingAsOrgOwner();

        $this->deleteJson("/api/v1/programs/rounds/{$this->round->id}/reviewers/{$this->reviewerUser->id}")->assertOk();

        $this->assertSame([$second->id], RoundReviewer::where('round_id', $this->round->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_s04_a_coach_not_on_the_round_answers_not_found_and_removes_nobody(): void
    {
        RoundReviewer::create(['round_id' => $this->round->id, 'user_id' => $this->reviewerUser->id]);
        $notOnRound = User::factory()->create(['user_type_id' => 6]);
        $this->actingAsOrgOwner();

        $this->deleteJson("/api/v1/programs/rounds/{$this->round->id}/reviewers/{$notOnRound->id}")->assertNotFound();
        $this->deleteJson("/api/v1/programs/rounds/{$this->round->id}/reviewers/abc")->assertNotFound();
        $this->assertSame(1, RoundReviewer::where('round_id', $this->round->id)->count());
    }

    public function test_s04_another_organization_cannot_remove_coaches(): void
    {
        RoundReviewer::create(['round_id' => $this->round->id, 'user_id' => $this->reviewerUser->id]);
        $this->actingAs($this->otherOrganizationOwner(), 'sanctum');

        $this->deleteJson("/api/v1/programs/rounds/{$this->round->id}/reviewers/{$this->reviewerUser->id}")->assertForbidden();
        $this->assertSame(1, RoundReviewer::where('round_id', $this->round->id)->count());
    }

    // ── S-05: random auto-scoring is a Test Mode tool ────────────────────────────────────────────

    public function test_s05_auto_scoring_is_refused_while_test_mode_is_off(): void
    {
        $this->actingAsOrgOwner()->postJson("/api/v1/programs/rounds/{$this->round->id}/applications/auto-score")
            ->assertForbidden()->assertJsonPath('message', 'Test Mode is off. An admin can switch it on in Admin › Test Mode.');

        // Switched on by an admin, but this server does not allow Test Mode
        config(['test_mode.allowed' => false]);
        TestMode::switchTo(true, 'test');
        $this->postJson("/api/v1/programs/rounds/{$this->round->id}/applications/auto-score")->assertForbidden();

        $this->assertSame(0, ApplicationScore::count());
    }

    public function test_s05_with_test_mode_on_only_the_programs_team_can_auto_score(): void
    {
        config(['test_mode.allowed' => true]);
        TestMode::switchTo(true, 'test');
        $this->round->update(['scoring_criteria' => [['name' => 'Impact', 'weight' => 100, 'score_range' => 100]]]);

        $this->actingAs($this->otherOrganizationOwner(), 'sanctum')
            ->postJson("/api/v1/programs/rounds/{$this->round->id}/applications/auto-score")->assertForbidden();
        $this->assertSame(0, ApplicationScore::count());

        $this->actingAsOrgOwner()->postJson("/api/v1/programs/rounds/{$this->round->id}/applications/auto-score")->assertOk();
        $this->assertSame(1, ApplicationScore::count());
    }

    // ── S-25: accounts only linked to the organization (external Business Coaches) ───────────────

    /** @return array<string, string> */
    private function teamOnlyReads(): array
    {
        return [
            'application' => "/api/v1/programs/applications/{$this->application->id}",
            'program wallets' => "/api/v1/programs/{$this->program->id}/wallets",
            'all applications' => "/api/v1/programs/{$this->program->id}/applications",
            'round applications' => "/api/v1/programs/rounds/{$this->round->id}/applications",
            'organization wallet' => '/api/v1/programs/organization-wallet',
            'round set-up' => "/api/v1/programs/rounds/{$this->round->id}",
        ];
    }

    private function externalCoach(): User
    {
        // How RegisterService::registerExternalReviewer links an invited external coach: organization_id, no membership
        return User::factory()->create(['user_type_id' => 6, 'organization_id' => $this->organization->id]);
    }

    public function test_s25_an_external_coach_not_on_a_round_sees_none_of_the_organizations_data(): void
    {
        $this->actingAs($this->externalCoach(), 'sanctum');

        foreach ($this->teamOnlyReads() as $label => $url) {
            $response = $this->getJson($url);
            $this->assertSame(403, $response->status(), "{$label} ({$url}) answered {$response->status()}");
            $this->assertStringNotContainsString((string) $this->applicantUser->email, $response->getContent(), $label);
        }
    }

    public function test_s25_an_external_coach_on_a_round_still_reaches_the_rounds_applications(): void
    {
        $coach = $this->externalCoach();
        RoundReviewer::create(['round_id' => $this->round->id, 'user_id' => $coach->id]);
        $this->actingAs($coach, 'sanctum');

        $this->getJson("/api/v1/programs/rounds/{$this->round->id}/applications")->assertOk();
        $this->getJson("/api/v1/programs/applications/{$this->application->id}")->assertOk();
        // ...but not the organization's money. (A coach on a round still sees all of the program's applications: limiting
        // coaches to the applications assigned to them comes with Phase 1, QUESTIONS.md Q-14 and PERMISSION_MATRIX.md L6.)
        $this->getJson('/api/v1/programs/organization-wallet')->assertForbidden();
    }

    public function test_s25_the_team_keeps_its_access(): void
    {
        foreach ([$this->orgUser, $this->member('editor'), $this->member('viewer')] as $person) {
            $this->actingAs($person, 'sanctum');
            foreach ($this->teamOnlyReads() as $label => $url) {
                $response = $this->getJson($url);
                $this->assertSame(200, $response->status(), "{$label} ({$url}) answered {$response->status()} for user {$person->id}");
            }
        }
    }

    public function test_s25_a_round_of_a_program_without_an_organization_is_not_open_to_everyone(): void
    {
        // Before: showRound compared organization ids, so null === null let anyone without an organization in
        $creator = User::factory()->create(['user_type_id' => 4]);
        $program = Program::factory()->create(['user_id' => $creator->id, 'status' => 'published']);
        $round = ProgramRound::factory()->create(['program_id' => $program->id, 'status' => 'published']);
        $stranger = User::factory()->create(['user_type_id' => 6]);

        $this->actingAs($stranger, 'sanctum')->getJson("/api/v1/programs/rounds/{$round->id}")->assertForbidden();
        $this->actingAs($creator, 'sanctum')->getJson("/api/v1/programs/rounds/{$round->id}")->assertOk();
    }
}
