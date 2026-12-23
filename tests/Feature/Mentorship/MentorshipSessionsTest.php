<?php

namespace Tests\Feature\Mentorship;

use App\Models\Communication\Meeting;
use App\Models\Programs\ProgramMilestone;

/** Booking mentorship sessions in the coach's Office Hours, attendance, "2 of 4 sessions done", Late, and the coach's page. */
class MentorshipSessionsTest extends MentorshipTestCase
{
    private function active(array $overrides = []): ProgramMilestone
    {
        $milestone = $this->mentorship($overrides);
        $this->activate()->assertOk();

        return $milestone->fresh();
    }

    public function test_the_applicant_books_sessions_in_the_coach_office_hours(): void
    {
        $milestone = $this->mentorship();
        // Before the plan is active the applicant does not see it
        $this->as($this->applicantUser)->getJson("/api/v1/my/mentorship/milestones/{$milestone->id}")->assertNotFound();
        $this->activate()->assertOk();

        // The coach has no Office Hours yet: no free times, and the coach is reminded once a day
        $slots = $this->as($this->applicantUser)->getJson("/api/v1/my/mentorship/milestones/{$milestone->id}/slots?from=2027-01-04&to=2027-01-10&timezone=Africa/Nairobi")
            ->assertOk()->assertJsonPath('data.has_office_hours', false)->assertJsonPath('data.slots', []);
        $this->bookSession($milestone)->assertStatus(422)->assertJsonPath('errors.code', 'no_office_hours');
        $reminders = $this->noticesTo($this->coach)->filter(fn ($t) => str_contains($t, 'Set your Office Hours'));
        $this->assertCount(1, $reminders, 'reminded at most once a day');
        $this->as($this->applicantUser)->getJson("/api/v1/my/mentorship/milestones/{$milestone->id}")->assertOk()
            ->assertJsonPath('data.progress.coach_has_office_hours', false)->assertJsonPath('data.progress.can_book', true);

        $this->officeHours($this->coach, ['Tuesday'], '09:00', '12:00', 'Africa/Nairobi', 'https://meet.example.com/coach');
        $times = $this->as($this->applicantUser)->getJson("/api/v1/my/mentorship/milestones/{$milestone->id}/slots?from=2027-01-04&to=2027-01-10&timezone=Africa/Nairobi")
            ->assertOk()->assertJsonPath('data.has_office_hours', true)->assertJsonPath('data.minutes', 60)->json('data.slots');
        $this->assertSame(['09:00', '09:30', '10:00', '10:30', '11:00'], array_column($times, 'time'));

        // Booked: accepted at once, hosted by the coach at the coach's link, the milestone's length
        $this->bookSession($milestone, ['starts_at' => $times[2]['starts_at']])->assertCreated()->assertJsonPath('data.progress.sessions_booked', 1);
        $row = Meeting::where('linkable_type', 'mentorship_milestone')->where('linkable_id', $milestone->id)->firstOrFail();
        $this->assertSame($this->coach->id, (int) $row->host_id);
        $this->assertSame($this->applicantUser->id, (int) $row->client_id);
        $this->assertSame($this->applicantUser->id, (int) $row->booked_by);
        $this->assertSame('accepted', $row->status);
        $this->assertSame(60, (int) $row->duration_minutes);
        $this->assertSame('https://meet.example.com/coach', $row->link);
        $this->assertSame('10:00', substr((string) $row->time, 0, 5));
        $this->assertSame($this->organization->id, (int) $row->organization_id);

        // Outside the Office Hours, or on top of another session: refused
        $this->bookSession($milestone, ['time' => '11:30'])->assertStatus(422)->assertJsonPath('errors.code', 'outside_office_hours');
        $this->bookSession($milestone, ['time' => '10:30'])->assertStatus(422)->assertJsonPath('errors.code', 'clash');
        $this->bookSession($milestone, ['time' => '11:00'])->assertCreated();
        // Every session booked: no more
        $this->bookSession($milestone, ['time' => '09:00'])->assertStatus(422)->assertJsonPath('errors.code', 'all_booked');

        // After the sessions the coach marks them; a missed session can be booked again
        $this->travelTo(\Carbon\Carbon::parse('2027-01-05 10:00:00', 'UTC'));
        $rows = Meeting::where('linkable_id', $milestone->id)->where('linkable_type', 'mentorship_milestone')->orderBy('starts_at')->get();
        $mark = fn ($row, $value) => $this->as($this->coach)->postJson("/api/v1/my/mentorship/coaching/{$milestone->id}/sessions/{$row->id}/attendance", ['attendance' => $value]);
        $mark($rows[0], 'attended')->assertOk()->assertJsonPath('data.progress.sessions_attended', 1);
        $mark($rows[1], 'missed')->assertOk()->assertJsonPath('data.progress.sessions_missed', 1)->assertJsonPath('data.progress.sessions_left_to_book', 1);
        $this->bookSession($milestone, ['date' => '2027-01-12', 'time' => '09:00'])->assertCreated();
        $this->as($this->applicantUser)->getJson("/api/v1/my/mentorship/milestones/{$milestone->id}")->assertOk()
            ->assertJsonPath('data.progress.sessions_attended', 1)
            ->assertJsonPath('data.progress.sessions_required', 2)
            ->assertJsonPath('data.progress.status.value', 'in_progress')
            ->assertJsonCount(3, 'data.sessions');
    }

    public function test_only_the_current_milestone_of_an_active_plan_can_be_booked(): void
    {
        $this->officeHours($this->coach, ['Tuesday'], '09:00', '12:00');
        $this->funding(['amount' => 5000]);
        $milestone = $this->mentorship();
        $this->activate()->assertOk();

        $this->bookSession($milestone)->assertStatus(422)->assertJsonPath('errors.code', 'not_current');
        $this->as($this->orgUser)->getJson("/api/v1/mentorship/milestones/{$milestone->id}")->assertOk()
            ->assertJsonPath('data.progress.status.value', 'waiting')->assertJsonPath('data.progress.can_book', false);
        // Booking needs the shared meetings switched on as well
        $this->moduleOff('meetings');
        $this->bookSession($milestone)->assertStatus(422)->assertJsonPath('errors.code', 'booking_off');
    }

    public function test_sessions_done_are_counted_from_the_coach_attendance(): void
    {
        $milestone = $this->active(['sessions_required' => 4]);
        $this->pastSession($milestone, 'attended');
        $this->pastSession($milestone, 'attended', null, '2026-12-30');
        $this->pastSession($milestone, 'missed', null, '2026-12-29');
        // A session the coach cancelled never counts
        $cancelled = $this->pastSession($milestone, 'none', null, '2027-01-02');
        $cancelled->forceFill(['status' => 'cancelled'])->save();

        $this->as($this->orgUser)->getJson("/api/v1/mentorship/milestones/{$milestone->id}")->assertOk()
            ->assertJsonPath('data.progress.sessions_attended', 2)
            ->assertJsonPath('data.progress.sessions_required', 4)
            ->assertJsonPath('data.progress.sessions_missed', 1)
            ->assertJsonPath('data.progress.sessions_left_to_book', 2);
        $card = collect($this->as($this->orgUser)->getJson($this->templatesUrl())->assertOk()->json('data'))->firstWhere('id', $milestone->id);
        $this->assertSame(2, $card['mentorship']['sessions_attended']);
        $this->assertSame(4, $card['mentorship']['sessions_required']);
    }

    public function test_a_late_milestone_is_told_once(): void
    {
        $milestone = $this->active(['estimated_completion_date' => '2027-01-03']);
        $this->as($this->orgUser)->getJson("/api/v1/mentorship/milestones/{$milestone->id}")->assertOk()->assertJsonPath('data.progress.is_late', true);

        $this->artisan('mentorship:daily')->assertSuccessful();
        $this->artisan('mentorship:daily')->assertSuccessful();
        $late = $this->noticesTo($this->applicantUser)->filter(fn ($t) => str_contains($t, 'Mentorship milestone late'));
        $this->assertCount(1, $late);
        $this->assertNotNull($milestone->fresh()->late_notified_at);
        $this->assertCount(1, $this->noticesTo($this->orgUser)->filter(fn ($t) => str_contains($t, 'Mentorship milestone late')));
        // The coach has no Office Hours: reminded when the milestone opened, and not again that day
        $this->assertCount(1, $this->noticesTo($this->coach)->filter(fn ($t) => str_contains($t, 'Set your Office Hours')));
        // The next day the daily run reminds again
        $this->travelTo(\Carbon\Carbon::parse('2027-01-05 08:00:00', 'UTC'));
        $this->artisan('mentorship:daily')->assertSuccessful();
        $this->assertCount(2, $this->noticesTo($this->coach)->filter(fn ($t) => str_contains($t, 'Set your Office Hours')));

        // With the switch off the command does nothing
        $this->moduleOff('mentorship');
        ProgramMilestone::whereKey($milestone->id)->update(['late_notified_at' => null]);
        $this->artisan('mentorship:daily')->assertSuccessful();
        $this->assertNull($milestone->fresh()->late_notified_at);
    }

    public function test_the_coach_page_shows_only_their_mentorship(): void
    {
        $milestone = $this->active();
        $session = $this->pastSession($milestone, 'none');
        $this->as($this->coach)->getJson('/api/v1/my/mentorship/coaching')->assertOk()
            ->assertJsonPath('data.items.0.id', $milestone->id)
            ->assertJsonPath('data.items.0.progress.sessions_required', 2)
            ->assertJsonPath('data.items.0.business_name', $this->application->startup_name);
        $detail = $this->as($this->coach)->getJson("/api/v1/my/mentorship/coaching/{$milestone->id}")->assertOk()
            ->assertJsonPath('data.sessions.0.can_mark', true);
        $this->assertArrayNotHasKey('approval', $detail->json('data.progress'));

        // Another coach sees nothing of it
        $other = $this->coachOf($this->program);
        $this->as($other)->getJson('/api/v1/my/mentorship/coaching')->assertOk()->assertJsonPath('data.items', []);
        $this->as($other)->getJson("/api/v1/my/mentorship/coaching/{$milestone->id}")->assertNotFound();
        $this->as($other)->postJson("/api/v1/my/mentorship/coaching/{$milestone->id}/sessions/{$session->id}/attendance", ['attendance' => 'attended'])->assertNotFound();
        // A service provider never opens the coach area
        $provider = $this->person('Africa/Nairobi', 3);
        $this->as($provider)->getJson('/api/v1/my/mentorship/coaching')->assertForbidden();
        // The applicant's answers are never on the coach's page
        $this->as($this->coach)->postJson("/api/v1/my/mentorship/coaching/{$milestone->id}/sessions/{$session->id}/attendance", ['attendance' => 'maybe'])->assertStatus(422);
        $this->as($this->coach)->postJson("/api/v1/my/mentorship/coaching/{$milestone->id}/sessions/{$session->id}/attendance", ['attendance' => 'attended'])->assertOk()
            ->assertJsonPath('data.progress.sessions_attended', 1);
        $this->assertNull($this->as($this->coach)->getJson("/api/v1/my/mentorship/coaching/{$milestone->id}")->json('data.progress.completion'));
    }

    public function test_the_linked_record_shows_on_the_shared_meeting(): void
    {
        $milestone = $this->active();
        $session = $this->pastSession($milestone, 'none', null, '2027-01-02');
        $this->as($this->applicantUser)->getJson("/api/v1/meetings/linked/mentorship_milestone/{$milestone->id}")->assertOk();
        $this->as($this->orgUser)->getJson("/api/v1/meetings/linked/mentorship_milestone/{$milestone->id}")->assertOk();
        $this->as($this->person())->getJson("/api/v1/meetings/linked/mentorship_milestone/{$milestone->id}")->assertNotFound();
        $this->assertSame($milestone->id, (int) $session->linkable_id);
    }
}
