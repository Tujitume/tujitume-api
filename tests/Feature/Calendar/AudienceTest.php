<?php

namespace Tests\Feature\Calendar;

use App\Modules\Calendar\Models\SessionAttendee;
use App\Modules\Calendar\Support\SessionDirectory;

/**
 * The audience routes: participants see their published sessions and check in; facilitators (a team member or an
 * external service provider, Q-03) see their sessions and take attendance (@assignee). Nobody else sees anything.
 */
class AudienceTest extends CalendarTestCase
{
    public function test_a_participant_sees_only_their_published_sessions_without_the_guest_list(): void
    {
        $draft = $this->createSession(['title' => 'Draft one', 'date' => '2027-01-20', 'participants' => [['type' => 'user', 'id' => $this->applicantUser->id]]]);
        $session = $this->publishedSession(['materials' => [
            ['phase' => 'before', 'kind' => 'link', 'title' => 'Read first', 'url' => 'https://example.com/read'],
            ['phase' => 'after', 'kind' => 'recording', 'title' => 'Recording', 'url' => 'https://example.com/rec'],
        ]]);

        $items = $this->as($this->applicantUser)->getJson('/api/v1/my/calendar/sessions?from=2027-01-01&to=2027-01-31')->assertOk()->json('data.items');
        $this->assertCount(1, $items);
        $this->assertSame($session->id, $items[0]['id']);
        $this->assertSame('participant', $items[0]['role']);
        $this->assertSame('expected', $items[0]['my_attendance']['status']['value']);
        $this->assertSame(['Read first'], array_column($items[0]['materials'], 'title'), 'post-session material only after completion');
        $this->assertArrayNotHasKey('participants', $items[0]);

        $this->getJson("/api/v1/my/calendar/sessions/{$session->id}")->assertOk()->assertJsonPath('data.title', 'Financial literacy workshop');
        $this->getJson("/api/v1/my/calendar/sessions/{$draft->id}")->assertNotFound();
        $ics = $this->get("/api/v1/my/calendar/sessions/{$session->id}/ics")->assertOk()->getContent();
        $this->assertStringContainsString('ATTENDEE;CN=', $ics);

        // Facilitator routes are not theirs; another person sees nothing
        $this->getJson("/api/v1/my/calendar/sessions/{$session->id}/attendance")->assertNotFound();
        $this->as($this->applicant())->getJson("/api/v1/my/calendar/sessions/{$session->id}")->assertNotFound();
        $this->getJson('/api/v1/my/calendar/sessions')->assertOk()->assertJsonCount(0, 'data.items');

        // The organization switches the module off: its sessions disappear
        \App\Modules\Access\Modules::switch((int) $this->organization->id, 'calendar', false, null);
        $this->as($this->applicantUser)->getJson('/api/v1/my/calendar/sessions?from=2027-01-01&to=2027-01-31')->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_an_external_trainer_sees_their_sessions_and_takes_attendance_without_emails(): void
    {
        $trainer = $this->provider();
        $session = $this->publishedSession(['facilitator_user_id' => $trainer->id]);
        $this->assertCount(1, SessionDirectory::forFacilitator((int) $trainer->id, (int) $this->organization->id));

        $items = $this->as($trainer)->getJson('/api/v1/my/calendar/sessions?role=facilitator&from=2027-01-01&to=2027-01-31')->assertOk()->json('data.items');
        $this->assertSame('facilitator', $items[0]['role']);
        $this->assertSame(2, $items[0]['counts']['invited']);

        // Staff routes stay closed to them
        $this->getJson("/api/v1/calendar/sessions/{$session->id}")->assertNotFound();

        $register = $this->getJson("/api/v1/my/calendar/sessions/{$session->id}/attendance")->assertOk()->json('data.items');
        $this->assertCount(2, $register);
        $this->assertArrayNotHasKey('email', $register[0], 'an external facilitator sees names and statuses only');
        $this->getJson("/api/v1/my/calendar/sessions/{$session->id}/checkin-code")->assertOk()->assertJsonStructure(['data' => ['token', 'url', 'opens_at']]);

        $this->travelTo(\Carbon\Carbon::parse('2027-01-11 06:20:00', 'UTC'));
        $id = SessionAttendee::where('session_id', $session->id)->where('user_id', $this->applicantUser->id)->value('id');
        $this->patchJson("/api/v1/my/calendar/sessions/{$session->id}/attendance", ['marks' => [['attendee_id' => $id, 'status' => 'present']]])->assertOk()->assertJsonPath('data.changed', 1);
        $this->assertSame((int) $trainer->id, (int) $this->auditRow('attendance_marked')->actor_user_id);
        $this->postJson("/api/v1/my/calendar/sessions/{$session->id}/complete")->assertOk()->assertJsonPath('data.status.value', 'completed');

        // Someone else's session
        $other = $this->publishedSession(['title' => 'Other', 'date' => '2027-01-25', 'venue_name' => 'Room 4']);
        $this->as($trainer)->getJson("/api/v1/my/calendar/sessions/{$other->id}/attendance")->assertNotFound();
        $this->patchJson("/api/v1/my/calendar/sessions/{$other->id}/attendance", ['marks' => [['attendee_id' => $id, 'status' => 'absent']]])->assertNotFound();
    }

    public function test_a_trainer_role_given_assigned_reaches_only_the_sessions_they_facilitate(): void
    {
        $trainer = $this->member('internal_reviewer');
        $coach = $this->systemRole('business_coach');
        $coach->permissions()->whereIn('permission', ['calendar.view', 'calendar.export'])->delete();
        $this->give($trainer, $this->customRole(['calendar.view' => 'assigned', 'calendar.edit' => 'assigned'], 'Trainer'));
        \Illuminate\Support\Facades\Cache::flush();

        $mine = $this->createSession(['facilitator_user_id' => $trainer->id]);
        $notMine = $this->createSession(['title' => 'Not mine', 'date' => '2027-01-22', 'venue_name' => 'Room 2']);

        $this->as($trainer)->getJson('/api/v1/calendar/sessions?from=2027-01-01&to=2027-01-31')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $mine->id);
        $this->patchJson("/api/v1/calendar/sessions/{$mine->id}", ['instructions' => 'Bring laptops'])->assertOk();
        $this->getJson("/api/v1/calendar/sessions/{$notMine->id}")->assertForbidden();
        $this->patchJson("/api/v1/calendar/sessions/{$notMine->id}", ['instructions' => 'x'])->assertForbidden();
    }
}
