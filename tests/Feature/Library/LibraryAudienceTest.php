<?php

namespace Tests\Feature\Library;

use App\Models\Auth\User;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Library\Models\LibraryAudience;
use App\Modules\Library\Models\LibraryEvent;
use App\Modules\Library\Models\LibraryItem;
use App\Service\Pending\PendingTasks;
use Illuminate\Support\Facades\DB;

/**
 * Who sees what: each audience is matched at read time, so leaving a cohort, losing a role or having access revoked
 * takes the item away at once. The person's own library (every dashboard), opening, acknowledging, notices.
 */
class LibraryAudienceTest extends LibraryTestCase
{
    public function test_accepted_participants_of_the_program_see_it_applicants_still_under_review_do_not(): void
    {
        $item = $this->published(LibraryAudience::PARTICIPANTS, $this->program->id);
        $everyProgram = $this->published(LibraryAudience::PARTICIPANTS, null);
        $accepted = $this->participant('awarded');
        $pending = $this->participant('pending');

        $this->assertSame([$item->id, $everyProgram->id], $this->myLibraryIds($accepted));
        $this->assertSame([], $this->myLibraryIds($pending));
        $this->as($pending)->getJson("/api/v1/my/library/{$item->id}")->assertNotFound();
    }

    public function test_coaches_who_accepted_see_it_and_declined_ones_do_not(): void
    {
        $item = $this->published(LibraryAudience::COACHES, $this->program->id);
        $this->assertSame([$item->id], $this->myLibraryIds($this->coach('accepted')));
        $this->assertSame([], $this->myLibraryIds($this->coach('declined')));
    }

    public function test_a_cohort_member_stops_seeing_it_the_moment_they_leave(): void
    {
        $cohort = $this->cohort();
        $person = User::factory()->create(['user_type_id' => 1]);
        $membership = $this->joinCohort($cohort, $person);
        $item = $this->published(LibraryAudience::COHORT, $cohort->id);
        // The person is also an accepted participant, but only the cohort was given the item
        $this->assertSame([$item->id], $this->myLibraryIds($person));

        $membership->update(['left_at' => now(), 'left_reason' => 'Moved away']);
        $this->assertSame([], $this->myLibraryIds($person));
        $this->as($person)->getJson("/api/v1/my/library/{$item->id}")->assertNotFound();
    }

    public function test_a_role_audience_follows_the_role_and_staff_follow_their_membership(): void
    {
        $role = $this->customRole(['library.view' => 'organization'], 'Evaluator');
        $evaluator = $this->member('viewer');
        $this->give($evaluator, $role);
        $forEvaluators = $this->published(LibraryAudience::ROLE, (int) $role->id);
        $forStaff = $this->published(LibraryAudience::ORGANIZATION);
        $forEditors = $this->published(LibraryAudience::ROLE, (int) $this->systemRole('editor')->id);

        $this->assertSame([$forEvaluators->id, $forStaff->id], $this->myLibraryIds($evaluator->fresh()));
        $this->assertSame([$forStaff->id, $forEditors->id], $this->myLibraryIds($this->member('editor')));
        $this->assertContains($forStaff->id, $this->myLibraryIds($this->orgUser));

        AccessRoleAssignment::where('user_id', $evaluator->id)->delete();
        \App\Modules\Access\Versions::bump((int) $evaluator->id);
        $this->assertSame([$forStaff->id], $this->myLibraryIds($evaluator->fresh()));

        // A member whose access ended is refused by the engine before the library is asked (their sign-ins are cut too)
        DB::table('organization_user_roles')->where('user_id', $evaluator->id)->update(['status' => 'revoked']);
        $this->as($evaluator->fresh())->getJson('/api/v1/my/library')->assertForbidden();
        $this->assertSame([], \App\Modules\Library\Support\Audiences::itemIdsFor($evaluator->fresh()));
        // Outsiders never match the organization's staff audience
        $this->assertSame([], $this->myLibraryIds($this->participant()));
    }

    public function test_trainers_and_selected_individuals(): void
    {
        $trainer = User::factory()->create(['user_type_id' => 3]);
        DB::table('trainers')->insert(['organization_id' => $this->organization->id, 'kind' => 'external', 'user_id' => $trainer->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $forTrainers = $this->published(LibraryAudience::TRAINERS);
        $person = $this->participant();
        $forOne = $this->published(LibraryAudience::USER, (int) $person->id);

        $this->assertSame([$forTrainers->id], $this->myLibraryIds($trainer));
        $this->assertSame([$forOne->id], $this->myLibraryIds($person));
        $this->assertSame([], $this->myLibraryIds($this->participant()));

        DB::table('trainers')->where('user_id', $trainer->id)->update(['status' => 'inactive']);
        $this->assertSame([], $this->myLibraryIds($trainer));
    }

    public function test_only_live_items_of_organizations_with_the_library_on_are_shown(): void
    {
        $person = $this->participant();
        $live = $this->published(LibraryAudience::USER, (int) $person->id);
        foreach ([
            ['status' => 'draft'], ['status' => 'archived'], ['status' => 'scheduled', 'publish_at' => now()->addDay()],
            ['status' => 'published', 'expires_at' => now()->subMinute()], ['status' => 'pending_approval'],
        ] as $attributes) {
            $hidden = $this->item($attributes);
            $this->shareWith($hidden, LibraryAudience::USER, (int) $person->id);
        }
        $this->assertSame([$live->id], $this->myLibraryIds($person));

        \App\Modules\Access\Modules::switch((int) $this->organization->id, 'library', false, null);
        $this->assertSame([], $this->myLibraryIds($person));
        $this->as($person)->getJson("/api/v1/my/library/{$live->id}")->assertNotFound();
    }

    public function test_staff_share_revoke_and_share_again_through_the_api(): void
    {
        $person = $this->participant();
        $item = $this->item(['status' => 'published', 'published_at' => now()]);
        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$item->id}/audiences", ['audiences' => [
            ['type' => 'participants', 'target_id' => $this->program->id], ['type' => 'organization'],
        ]])->assertStatus(201)->assertJsonCount(2, 'data.added');
        $shared = $this->audit('library_shared');
        $this->assertCount(2, $shared->changes['audiences']['new']);
        $this->assertSame([$item->id], $this->myLibraryIds($person));
        // The person is told, on their own dashboard's Library page
        $this->assertDatabaseHas('notifications', ['receiver_id' => $person->id, 'link' => 'dashboard.entrepreneur.library']);

        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$item->id}/revoke", ['user_id' => $person->id])->assertOk()->assertJsonPath('data.effect', 'exclude');
        $this->assertSame([], $this->myLibraryIds($person));
        $this->assertSame($person->id, $this->audit('library_access_revoked')->changes['user_id']['old']);

        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$item->id}/audiences", ['audiences' => [['type' => 'user', 'target_id' => $person->id]]])->assertStatus(201);
        $this->assertSame([$item->id], $this->myLibraryIds($person));

        $list = $this->as($this->orgUser)->getJson("/api/v1/library/items/{$item->id}/audiences")->assertOk();
        $participants = collect($list->json('data.items'))->firstWhere('type', 'participants');
        $this->assertSame(1, $participants['people']); // the fixture's applicant is still under review
        $audienceId = $participants['id'];
        $this->as($this->orgUser)->deleteJson("/api/v1/library/items/{$item->id}/audiences/{$audienceId}")->assertOk();
        $this->assertSame(['old' => 'participants: '.$this->program->program_title, 'new' => null], $this->audit('library_access_revoked')->changes['audience']);

        // Taking a revocation away gives access back, and is audited as sharing
        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$item->id}/audiences", ['audiences' => [['type' => 'participants', 'target_id' => $this->program->id]]])->assertStatus(201);
        $exclude = $this->as($this->orgUser)->postJson("/api/v1/library/items/{$item->id}/revoke", ['user_id' => $person->id])->assertOk()->json('data.id');
        $this->assertSame([], $this->myLibraryIds($person));
        $this->as($this->orgUser)->deleteJson("/api/v1/library/items/{$item->id}/audiences/{$exclude}")->assertOk();
        $this->assertSame([$item->id], $this->myLibraryIds($person));
        $this->assertSame(['old' => 'exclude', 'new' => null], $this->audit('library_shared')->changes['effect']);
    }

    public function test_sharing_checks_every_target_against_the_organization(): void
    {
        [$owner, $organization, $theirProgram] = $this->otherOrganization();
        $theirCohort = \App\Modules\Cohorts\Models\Cohort::create(['organization_id' => $organization->id, 'program_id' => $theirProgram->id, 'name' => 'Theirs', 'status' => 'active']);
        $theirRole = app(\App\Modules\Access\Services\RoleService::class)->create($owner, (int) $organization->id, 'Their role', null, ['library.view' => 'organization']);
        $item = $this->item();
        $this->as($this->orgUser);
        $url = "/api/v1/library/items/{$item->id}/audiences";
        $this->postJson($url, ['audiences' => [['type' => 'cohort', 'target_id' => $theirCohort->id]]])->assertNotFound();
        $this->postJson($url, ['audiences' => [['type' => 'participants', 'target_id' => $theirProgram->id]]])->assertNotFound();
        $this->postJson($url, ['audiences' => [['type' => 'role', 'target_id' => $theirRole->id]]])->assertNotFound();
        $stranger = User::factory()->create(['user_type_id' => 1]);
        $this->postJson($url, ['audiences' => [['type' => 'user', 'target_id' => $stranger->id]]])->assertStatus(422)->assertJsonPath('errors.code', 'unknown_person');
        $this->postJson($url, ['audiences' => [['type' => 'cohort']]])->assertStatus(422);
        $this->postJson($url, ['audiences' => [['type' => 'everyone']]])->assertStatus(422);
        $this->assertSame(0, LibraryAudience::count());
        // Viewers cannot share; editors can (Q-16)
        $this->as($this->member('viewer'))->postJson($url, ['audiences' => [['type' => 'organization']]])->assertForbidden();
        $this->as($this->member('editor'))->postJson($url, ['audiences' => [['type' => 'organization']]])->assertStatus(201);
    }

    public function test_many_items_are_shared_at_once_and_one_foreign_item_stops_it_all(): void
    {
        $a = $this->item();
        $b = $this->item();
        [$owner, $organization] = $this->otherOrganization();
        $theirs = LibraryItem::create(['organization_id' => $organization->id, 'type' => 'faq', 'title' => 'T', 'status' => 'draft']);
        $this->as($this->orgUser)->postJson('/api/v1/library/items/share', ['item_ids' => [$a->id, $theirs->id], 'audiences' => [['type' => 'organization']]])->assertNotFound();
        $this->assertSame(0, LibraryAudience::count());
        $this->as($this->orgUser)->postJson('/api/v1/library/items/share', ['item_ids' => [$a->id, $b->id], 'audiences' => [['type' => 'organization'], ['type' => 'coaches']]])
            ->assertOk()->assertJsonPath('data.items.0.added', 2)->assertJsonPath('data.items.1.added', 2);
        $this->assertSame(4, LibraryAudience::count());
    }

    public function test_the_audience_picker_lists_the_organizations_own_options(): void
    {
        $cohort = $this->cohort();
        $person = $this->participant();
        $person->update(['first_name' => 'Amina', 'last_name' => 'Otieno']);
        $this->as($this->orgUser);
        $this->assertSame([$cohort->id], collect($this->getJson('/api/v1/library/audience-options?type=cohort')->assertOk()->json('data.items'))->pluck('id')->all());
        $this->assertContains($this->program->id, collect($this->getJson('/api/v1/library/audience-options?type=participants')->json('data.items'))->pluck('id')->all());
        $roles = collect($this->getJson('/api/v1/library/audience-options?type=role')->json('data.items'))->pluck('name')->all();
        $this->assertContains('Editor', $roles);
        $people = $this->getJson('/api/v1/library/audience-options?type=user&q=amina')->json('data.items');
        $this->assertSame([$person->id], array_column($people, 'id'));
        $this->assertSame([], $this->getJson('/api/v1/library/audience-options?type=user&q=nobody-here')->json('data.items'));
    }

    public function test_opening_a_link_and_a_faq_counts_views_and_a_view_only_item_is_not_downloaded(): void
    {
        $person = $this->participant();
        $link = $this->published(LibraryAudience::USER, (int) $person->id, ['allow_download' => false]);
        $faq = $this->item(['type' => 'faq', 'status' => 'published', 'published_at' => now(), 'body' => 'Yes, monthly.'], null);
        $this->shareWith($faq, LibraryAudience::USER, (int) $person->id);

        $this->as($person)->getJson("/api/v1/my/library/{$faq->id}")->assertOk()->assertJsonPath('data.body', 'Yes, monthly.');
        $this->as($person)->postJson("/api/v1/my/library/{$link->id}/open")->assertOk()->assertJsonPath('data.kind', 'url')->assertJsonPath('data.url', 'https://example.org/guide');
        $this->as($person)->postJson("/api/v1/my/library/{$link->id}/open", ['download' => true])->assertForbidden()->assertJsonPath('errors.code', 'view_only');
        $this->assertSame(2, LibraryEvent::where('user_id', $person->id)->where('event', 'view')->count());
        // The page and its content again, a minute later: still one view each
        $this->travel(1)->minutes();
        $this->as($person)->getJson("/api/v1/my/library/{$link->id}")->assertOk();
        $this->as($person)->postJson("/api/v1/my/library/{$faq->id}/open")->assertOk();
        $this->assertSame(2, LibraryEvent::where('user_id', $person->id)->where('event', 'view')->count());
        $this->travel(6)->minutes();
        $this->as($person)->postJson("/api/v1/my/library/{$faq->id}/open")->assertOk();
        $this->assertSame(3, LibraryEvent::where('user_id', $person->id)->where('event', 'view')->count());
        $this->assertSame('user', LibraryEvent::where('library_item_id', $faq->id)->value('audience'));
        $this->assertNull($this->audit('library_viewed')); // views are analytics only
    }

    public function test_acknowledging_required_reading(): void
    {
        $person = $this->participant();
        $item = $this->published(LibraryAudience::PARTICIPANTS, $this->program->id, ['required_reading' => true, 'requires_acknowledgement' => true]);
        $plain = $this->published(LibraryAudience::PARTICIPANTS, $this->program->id);

        $list = $this->as($person)->getJson('/api/v1/my/library')->assertOk();
        $list->assertJsonPath('data.outstanding', 1)->assertJsonPath('data.items.0.id', $item->id)->assertJsonPath('data.items.0.done', false);
        $this->assertSame([$item->id], collect($this->as($person)->getJson('/api/v1/my/library?required=1')->json('data.items'))->pluck('id')->all());
        // It waits in the person's Pending drawer
        $pending = (new PendingTasks())->for($person->fresh());
        $types = collect($pending['groups'])->flatMap(fn ($g) => $g['items'])->pluck('type')->all();
        $this->assertContains('library.required_reading', $types);

        $this->as($person)->postJson("/api/v1/my/library/{$item->id}/acknowledge")->assertStatus(422)->assertJsonPath('errors.code', 'not_opened');
        $this->as($person)->postJson("/api/v1/my/library/{$plain->id}/acknowledge")->assertStatus(422)->assertJsonPath('errors.code', 'no_acknowledgement');
        $this->as($person)->getJson("/api/v1/my/library/{$item->id}")->assertOk();
        $this->as($person)->postJson("/api/v1/my/library/{$item->id}/acknowledge")->assertOk()->assertJsonPath('data.version', 1);
        $this->as($person)->postJson("/api/v1/my/library/{$item->id}/acknowledge")->assertOk();
        $this->assertDatabaseCount('library_acknowledgements', 1);
        $this->assertSame(['old' => null, 'new' => 'participants'], $this->audit('library_acknowledged')->changes['as']);
        $this->as($person)->getJson('/api/v1/my/library')->assertJsonPath('data.outstanding', 0);

        // A new version that asks again: the acknowledgement no longer counts
        $this->as($this->orgUser)->postJson("/api/v1/library/items/{$item->id}/versions", ['url' => 'https://example.org/v2', 'ask_again' => true])->assertStatus(201);
        $this->as($person)->getJson('/api/v1/my/library')->assertJsonPath('data.outstanding', 1);
    }

    public function test_publishing_tells_everyone_reached_except_the_publisher_and_required_reading_is_emailed(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $participant = $this->participant();
        $coach = $this->coach();
        $editor = $this->member('editor');
        $item = $this->item(['required_reading' => true]);
        $this->shareWith($item, LibraryAudience::PARTICIPANTS, $this->program->id);
        $this->shareWith($item, LibraryAudience::COACHES, $this->program->id);
        $this->shareWith($item, LibraryAudience::ORGANIZATION);

        $this->as($editor)->postJson("/api/v1/library/items/{$item->id}/publish")->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertDatabaseHas('notifications', ['receiver_id' => $participant->id, 'link' => 'dashboard.entrepreneur.library']);
        $this->assertDatabaseHas('notifications', ['receiver_id' => $coach->id, 'link' => 'dashboard.businessCoach.library']);
        $this->assertDatabaseHas('notifications', ['receiver_id' => $this->orgUser->id, 'link' => 'dashboard.programOrg.myLibrary']);
        $this->assertDatabaseMissing('notifications', ['receiver_id' => $editor->id]);
        $this->assertStringContainsString('Required reading', (string) DB::table('notifications')->where('receiver_id', $participant->id)->value('text'));
    }
}
