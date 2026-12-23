<?php

namespace Tests\Feature\Cohorts;

use App\Modules\Cohorts\Events\CohortMembershipChanged;
use App\Modules\Cohorts\Models\CohortMember;
use App\Modules\Cohorts\Support\CohortDirectory;
use Illuminate\Support\Facades\Event;

/**
 * Who is in a cohort: eligibility, one cohort per program, capacity, bulk add, remove with a reason, move, export,
 * the events other modules listen to, the participant's notices and their own "My cohorts" list.
 */
class CohortMembershipTest extends CohortTestCase
{
    public function test_adding_a_participant_audits_notifies_and_dispatches_after_commit(): void
    {
        $cohort = $this->cohort(['name' => 'Wave 1']);
        $this->as($this->orgUser)->addVia($cohort, [$this->application->id])->assertCreated()
            ->assertJsonPath('data.added.0.application.id', $this->application->id)
            ->assertJsonPath('data.added.0.participant.id', $this->applicantUser->id)
            ->assertJsonPath('data.added.0.workspace.available', true)
            ->assertJsonPath('data.added.0.workspace.application_id', $this->application->id)
            ->assertJsonPath('data.stats.members', 1);

        $member = CohortMember::firstOrFail();
        $this->assertSame((int) $this->applicantUser->id, (int) $member->user_id);
        $this->assertSame([(int) $this->applicantUser->id], CohortDirectory::memberUserIds($cohort->id));
        $this->assertTrue(CohortDirectory::isMember($cohort->id, $this->applicantUser->id));

        $log = $this->auditRow('cohort_member_added');
        $this->assertSame('cohort_member', $log->subject_type);
        $this->assertSame(['old' => null, 'new' => 'Wave 1'], $log->changes['cohort']);

        Event::assertDispatched(CohortMembershipChanged::class, fn ($e) => $e->cohortId === (int) $cohort->id
            && $e->userId === (int) $this->applicantUser->id && $e->change === CohortMembershipChanged::JOINED
            && $e->organizationId === (int) $this->organization->id && $e->programId === (int) $this->program->id);
        $this->assertDatabaseHas('notifications', ['receiver_id' => $this->applicantUser->id, 'link' => 'dashboard.entrepreneur.cohorts']);

        $this->getJson("/api/v1/cohorts/{$cohort->id}/members")->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.application.business_name', $this->application->startup_name);
    }

    public function test_only_selected_or_awarded_applications_of_the_program_join_and_only_one_cohort_per_program(): void
    {
        $cohort = $this->cohort();
        $second = $this->cohort();
        $approved = $this->applicationWith('approved');
        $pending = $this->applicationWith('pending');
        $rejected = $this->applicationWith('rejected');
        $elsewhere = $this->applicationWith('awarded', $this->secondProgram());
        $this->as($this->orgUser);

        $response = $this->addVia($cohort, [$this->application->id, $approved->id, $pending->id, $rejected->id, $elsewhere->id, 999999])->assertCreated();
        $this->assertCount(2, $response->json('data.added'));
        $reasons = collect($response->json('data.skipped'))->pluck('reason', 'application_id')->all();
        $this->assertSame('not_eligible', $reasons[$pending->id]);
        $this->assertSame('not_eligible', $reasons[$rejected->id]);
        $this->assertSame('not_found', $reasons[$elsewhere->id]);
        $this->assertSame('not_found', $reasons[999999]);
        $workspace = collect($response->json('data.added'))->pluck('workspace.available', 'application.id')->all();
        $this->assertTrue($workspace[$this->application->id]);
        $this->assertFalse($workspace[$approved->id], 'an approved application has no deal room yet');

        $this->addVia($cohort, [$this->application->id])->assertUnprocessable()->assertJsonPath('errors.code', 'nothing_added')
            ->assertJsonPath('errors.skipped.0.reason', 'already_member');
        $this->addVia($second, [$this->application->id])->assertUnprocessable()->assertJsonPath('errors.skipped.0.reason', 'in_another_cohort');

        // The candidates list offers what may still join
        $candidate = $this->applicationWith('in_monitoring');
        $this->getJson("/api/v1/cohorts/{$second->id}/candidates")->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $candidate->id);

        $this->postJson("/api/v1/cohorts/{$cohort->id}/members", ['application_ids' => []])->assertUnprocessable()->assertJsonValidationErrors('application_ids');
        $this->postJson("/api/v1/cohorts/{$cohort->id}/members", ['application_ids' => range(1, 201)])->assertUnprocessable()->assertJsonValidationErrors('application_ids');
    }

    public function test_capacity_refuses_a_bulk_add_that_does_not_fit_and_closed_cohorts_take_nobody(): void
    {
        $cohort = $this->cohort(['capacity' => 2]);
        $a = $this->applicationWith();
        $b = $this->applicationWith();
        $this->as($this->orgUser);

        $this->addVia($cohort, [$this->application->id, $a->id, $b->id])->assertUnprocessable()
            ->assertJsonPath('errors.code', 'cohort_full')->assertJsonPath('errors.seats_left', 2);
        $this->assertSame(0, CohortMember::count(), 'all or nothing');
        $this->addVia($cohort, [$this->application->id, $a->id])->assertCreated();
        $this->addVia($cohort, [$b->id])->assertUnprocessable()->assertJsonPath('errors.code', 'cohort_full');

        $done = $this->cohort(['status' => 'completed']);
        $this->addVia($done, [$b->id])->assertUnprocessable()->assertJsonPath('errors.code', 'cohort_closed');
        $this->addVia($this->cohort(['status' => 'draft']), [$b->id])->assertCreated();
    }

    public function test_removing_needs_a_reason_and_the_participant_can_rejoin_later(): void
    {
        $cohort = $this->cohort(['name' => 'Wave 2']);
        $this->as($this->orgUser)->addVia($cohort, [$this->application->id])->assertCreated();
        $member = CohortMember::firstOrFail();

        $this->postJson("/api/v1/cohorts/{$cohort->id}/members/{$member->id}/remove", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/cohorts/{$cohort->id}/members/{$member->id}/remove", ['reason' => 'Left the program'])->assertOk()
            ->assertJsonPath('data.active', false)->assertJsonPath('data.left_reason', 'Left the program');
        $this->postJson("/api/v1/cohorts/{$cohort->id}/members/{$member->id}/remove", ['reason' => 'Again'])->assertUnprocessable()->assertJsonPath('errors.code', 'already_left');

        $log = $this->auditRow('cohort_member_removed');
        $this->assertSame(['old' => 'Wave 2', 'new' => null], $log->changes['cohort']);
        $this->assertSame(['old' => null, 'new' => 'Left the program'], $log->changes['reason']);
        Event::assertDispatched(CohortMembershipChanged::class, fn ($e) => $e->change === CohortMembershipChanged::LEFT && $e->cohortId === (int) $cohort->id);
        $this->assertSame([], CohortDirectory::memberUserIds($cohort->id));
        // The participant is told, without the organization's reason
        $notice = \Illuminate\Support\Facades\DB::table('notifications')->where('receiver_id', $this->applicantUser->id)->orderByDesc('id')->first();
        $this->assertStringContainsString('no longer in the cohort Wave 2', $notice->text);
        $this->assertStringNotContainsString('Left the program', $notice->text);

        $this->getJson("/api/v1/cohorts/{$cohort->id}/members?status=left")->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson("/api/v1/cohorts/{$cohort->id}/members")->assertOk()->assertJsonCount(0, 'data.items');

        // Added again: the same row comes back
        $this->addVia($cohort, [$this->application->id])->assertCreated();
        $this->assertSame(1, CohortMember::count());
        $this->assertNull($member->fresh()->left_at);

        // A member of another cohort is not found here
        $other = $this->cohort();
        $this->postJson("/api/v1/cohorts/{$other->id}/members/{$member->id}/remove", ['reason' => 'Nope'])->assertNotFound();
    }

    public function test_moving_to_another_cohort_of_the_same_program(): void
    {
        $from = $this->cohort(['name' => 'Morning']);
        $to = $this->cohort(['name' => 'Evening', 'capacity' => 1]);
        $this->as($this->orgUser)->addVia($from, [$this->application->id])->assertCreated();
        $member = CohortMember::firstOrFail();

        $this->postJson("/api/v1/cohorts/{$from->id}/members/{$member->id}/move", ['to_cohort_id' => $from->id])->assertUnprocessable()->assertJsonPath('errors.code', 'same_cohort');
        $otherProgram = $this->cohort([], $this->secondProgram());
        $this->postJson("/api/v1/cohorts/{$from->id}/members/{$member->id}/move", ['to_cohort_id' => $otherProgram->id])->assertUnprocessable()->assertJsonPath('errors.code', 'other_program');
        $this->postJson("/api/v1/cohorts/{$from->id}/members/{$member->id}/move", ['to_cohort_id' => 999999])->assertNotFound();

        $this->postJson("/api/v1/cohorts/{$from->id}/members/{$member->id}/move", ['to_cohort_id' => $to->id, 'reason' => 'Works days'])->assertOk()
            ->assertJsonPath('data.cohort_id', $to->id)->assertJsonPath('data.active', true);
        $this->assertNotNull($member->fresh()->left_at);
        $this->assertSame('Works days', $member->fresh()->left_reason);
        $this->assertSame([(int) $to->id], CohortDirectory::cohortIdsOf($this->applicantUser->id));

        $log = $this->auditRow('cohort_member_moved');
        $this->assertSame(['old' => 'Morning', 'new' => 'Evening'], $log->changes['cohort']);
        Event::assertDispatched(CohortMembershipChanged::class, fn ($e) => $e->change === CohortMembershipChanged::LEFT && $e->cohortId === (int) $from->id);
        Event::assertDispatched(CohortMembershipChanged::class, fn ($e) => $e->change === CohortMembershipChanged::JOINED && $e->cohortId === (int) $to->id);
        $this->assertDatabaseHas('notifications', ['receiver_id' => $this->applicantUser->id, 'text' => 'You moved from the cohort Morning to Evening in '.$this->program->program_title.'.']);

        // The target is full now
        $this->addVia($from, [$this->applicationWith()->id])->assertCreated();
        $second = CohortMember::where('cohort_id', $from->id)->whereNull('left_at')->firstOrFail();
        $this->postJson("/api/v1/cohorts/{$from->id}/members/{$second->id}/move", ['to_cohort_id' => $to->id])->assertUnprocessable()->assertJsonPath('errors.code', 'cohort_full');
    }

    public function test_export_is_audited_without_the_rows_and_needs_the_export_permission(): void
    {
        $cohort = $this->cohort(['name' => 'Export me']);
        $this->as($this->orgUser)->addVia($cohort, [$this->application->id])->assertCreated();

        $this->getJson("/api/v1/cohorts/{$cohort->id}/export?status=all")->assertOk()
            ->assertJsonPath('data.items.0.business_name', $this->application->startup_name)
            ->assertJsonPath('data.truncated', false)
            ->assertJsonMissingPath('data.items.0.email');
        $log = $this->auditRow('cohort_exported');
        $this->assertSame(['old' => null, 'new' => 1], $log->changes['rows']);

        $person = $this->member('internal_reviewer');
        $this->give($person, $this->customRole(['cohorts.view' => 'organization'], 'Looker'));
        $this->as($person)->getJson("/api/v1/cohorts/{$cohort->id}/export")->assertForbidden();
        $this->as($person)->getJson("/api/v1/cohorts/{$cohort->id}/members")->assertOk();
        $this->as($person)->getJson("/api/v1/cohorts/{$cohort->id}/candidates")->assertForbidden();
    }

    public function test_a_participant_sees_their_own_cohorts_with_dates_and_staff_names(): void
    {
        $cohort = $this->cohort(['name' => 'Kisumu', 'starts_on' => '2027-02-01', 'ends_on' => '2027-05-31']);
        $this->as($this->orgUser)->addVia($cohort, [$this->application->id])->assertCreated();
        $trainer = $this->member('viewer');
        $this->give($trainer, $this->customRole(['cohorts.view' => 'assignment'], 'Cohort lead'), 'cohorts', [$cohort->id]);

        $this->as($this->applicantUser)->getJson('/api/v1/my/cohorts')->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.active', true)
            ->assertJsonPath('data.items.0.cohort.name', 'Kisumu')
            ->assertJsonPath('data.items.0.cohort.starts_on', '01/02/2027')
            ->assertJsonPath('data.items.0.program.id', $this->program->id)
            ->assertJsonPath('data.items.0.staff.0.role', 'Cohort lead')
            // The fixture application is awarded: its deal room is open to the participant
            ->assertJsonPath('data.items.0.workspace.available', true)
            ->assertJsonPath('data.items.0.workspace.application_id', $this->application->id)
            ->assertJsonMissingPath('data.items.0.staff.0.email');

        // Somebody else sees nothing of it; with the organization's module off, nothing either
        $this->as($this->reviewerUser)->getJson('/api/v1/my/cohorts')->assertOk()->assertJsonCount(0, 'data.items');
        \App\Modules\Access\Modules::switch((int) $this->organization->id, 'cohorts', false, null);
        $this->as($this->applicantUser)->getJson('/api/v1/my/cohorts')->assertOk()->assertJsonCount(0, 'data.items');
    }
}
