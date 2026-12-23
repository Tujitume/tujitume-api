<?php

namespace Tests\Feature\Meetings;

use App\Models\Communication\Meeting;
use App\Models\Communication\Schedule;
use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Access\Modules;

/**
 * Today's routes with the meetings switch: create-meeting takes length, place, a deal room and the organization; the
 * list shows them; cancel-meeting records who and why; Office Hours keep a default link. Switch off: exactly today.
 * Team access levels (Gate 3) for an organization's meetings.
 */
class MeetingBookingTest extends MeetingsTestCase
{
    private function body(array $overrides = []): array
    {
        return $overrides + [
            'client_id' => $this->applicantUser->id,
            'date' => '2027-01-05', 'time' => '10:00', 'timezone' => 'Africa/Nairobi',
            'title' => 'Intro call', 'link' => 'https://meet.example.com/abc',
        ];
    }

    public function test_switch_off_create_and_list_answer_exactly_as_today(): void
    {
        $this->moduleOff('meetings');
        $host = $this->person();

        $res = $this->as($host)->postJson('/api/v1/create-meeting', $this->body(['duration_minutes' => 90, 'place_type' => 'in_person']))->assertCreated();
        $this->assertSame(
            ['host_id', 'client_id', 'host_name', 'client_name', 'date', 'time', 'timezone', 'starts_at', 'title', 'description', 'link', 'status', 'created_at', 'updated_at', 'id'],
            array_keys($res->json('data'))
        );
        $row = Meeting::firstOrFail();
        $this->assertSame(30, (int) $row->duration_minutes); // the column default: the extra fields were ignored
        $this->assertSame('online', $row->place_type);

        $entry = $this->as($host)->getJson('/api/v1/meetings')->assertOk()->json('meetings.0');
        foreach (['group_key', 'duration_minutes', 'place_type', 'linkable_type', 'attendance', 'sequence', 'reminders_sent', 'actions', 'linked'] as $field) {
            $this->assertArrayNotHasKey($field, $entry);
        }
        $this->assertArrayNotHasKey('row_id', $entry['attendees'][0]);

        // A past time and no link: refused as today (link required), past allowed as today
        $this->as($host)->postJson('/api/v1/create-meeting', $this->body(['link' => null]))->assertStatus(422);
        $this->as($host)->postJson('/api/v1/create-meeting', $this->body(['date' => '2026-12-01']))->assertCreated();

        // The new routes are not there
        $this->as($host)->getJson('/api/v1/meetings/'.$row->id)->assertNotFound()->assertJsonPath('errors.code', 'module_off');
        $this->as($host)->getJson('/api/v1/meetings/'.$row->id.'/ics')->assertNotFound();
        $this->as($host)->patchJson('/api/v1/meetings/'.$row->id, ['time' => '11:00'])->assertNotFound();
    }

    public function test_switch_on_booking_takes_length_and_place(): void
    {
        $host = $this->person();
        $this->as($host)->postJson('/api/v1/create-meeting', $this->body([
            'duration_minutes' => 60, 'place_type' => 'in_person', 'link' => null,
            'location_address' => 'iHub, Ngong Road', 'location_lat' => -1.29, 'location_lng' => 36.82,
        ]))->assertCreated()->assertJsonPath('data.duration_minutes', 60)->assertJsonPath('data.place_type', 'in_person');

        $entry = $this->as($host)->getJson('/api/v1/meetings')->assertOk()->json('meetings.0');
        $this->assertSame(60, $entry['duration_minutes']);
        $this->assertSame('in_person', $entry['place_type']);
        $this->assertSame('iHub, Ngong Road', $entry['location_address']);
        $this->assertStringContainsString('maps', (string) $entry['map_url']);
        $this->assertSame('2027-01-05T08:00:00+00:00', $entry['ends_at']);
        $this->assertNotNull($entry['attendees'][0]['row_id']);
        $this->assertTrue($entry['actions']['change']);

        // Rules: online needs a link, lengths are 30/60/90/120, no clash, not in the past
        $this->as($host)->postJson('/api/v1/create-meeting', $this->body(['time' => '15:00', 'link' => null]))->assertStatus(422);
        $this->as($host)->postJson('/api/v1/create-meeting', $this->body(['time' => '15:00', 'duration_minutes' => 45]))->assertStatus(422);
        $this->as($host)->postJson('/api/v1/create-meeting', $this->body(['time' => '10:30']))->assertStatus(422)->assertJsonPath('errors.code', 'clash');
        $this->as($host)->postJson('/api/v1/create-meeting', $this->body(['date' => '2027-01-03']))->assertStatus(422)->assertJsonPath('errors.code', 'in_past');
        $this->as($host)->postJson('/api/v1/create-meeting', $this->body(['time' => '15:00', 'place_type' => 'in_person', 'link' => null]))
            ->assertStatus(422)->assertJsonPath('errors.code', 'invalid_place');
    }

    public function test_a_deal_room_meeting_belongs_to_the_programs_organization(): void
    {
        $this->as($this->applicantUser)->postJson('/api/v1/create-meeting', $this->body([
            'client_id' => $this->orgUser->id, 'linkable_type' => 'deal_room', 'linkable_id' => $this->application->id,
        ]))->assertCreated()->assertJsonPath('data.organization_id', $this->organization->id)
            ->assertJsonPath('data.application_id', $this->application->id);
        $this->assertSame(1, OrganizationAuditLog::where('organization_id', $this->organization->id)->where('action', 'meeting_set')->count());

        // Someone who cannot see the deal room, an unknown kind, or the module off for the organization: refused
        $stranger = $this->person();
        $this->as($stranger)->postJson('/api/v1/create-meeting', $this->body(['time' => '12:00', 'client_id' => $this->orgUser->id, 'linkable_type' => 'deal_room', 'linkable_id' => $this->application->id]))
            ->assertNotFound();
        $this->as($this->applicantUser)->postJson('/api/v1/create-meeting', $this->body(['time' => '12:00', 'linkable_type' => 'site_visit_x', 'linkable_id' => 1]))
            ->assertStatus(422);
        Modules::switch((int) $this->organization->id, 'meetings', false, null);
        $this->as($this->applicantUser)->postJson('/api/v1/create-meeting', $this->body(['time' => '12:00', 'client_id' => $this->orgUser->id, 'linkable_type' => 'deal_room', 'linkable_id' => $this->application->id]))
            ->assertNotFound();
    }

    public function test_team_access_levels_with_the_module_on_for_the_organization(): void
    {
        $orgBody = fn (string $time) => $this->body(['time' => $time, 'organization_id' => $this->organization->id]);

        $this->as($this->member('viewer'))->postJson('/api/v1/create-meeting', $orgBody('09:00'))->assertForbidden()->assertJsonPath('errors.code', 'not_allowed');
        $this->as($this->member('editor'))->postJson('/api/v1/create-meeting', $orgBody('09:30'))->assertCreated()->assertJsonPath('data.organization_id', $this->organization->id);
        $this->as($this->orgUser)->postJson('/api/v1/create-meeting', $orgBody('11:00'))->assertCreated();
        $this->as($this->member('internal_reviewer'))->postJson('/api/v1/create-meeting', $orgBody('12:00'))->assertCreated();

        // A custom role decides (base role Viewer + a role with meetings.create)
        $planner = $this->member('viewer');
        $this->give($planner, $this->customRole(['meetings.view' => 'organization', 'meetings.create' => 'organization'], 'Planner'));
        $this->as($planner)->postJson('/api/v1/create-meeting', $orgBody('13:00'))->assertCreated();

        // Without naming the organization it is the person's own meeting (not affected)
        $this->as($this->member('viewer'))->postJson('/api/v1/create-meeting', $this->body(['time' => '14:00']))->assertCreated()->assertJsonPath('data.organization_id', null);
        // The applicant is outside the team: naming the organization changes nothing
        $this->as($this->applicantUser)->postJson('/api/v1/create-meeting', $this->body(['client_id' => $this->orgUser->id, 'time' => '15:00', 'organization_id' => $this->organization->id]))
            ->assertCreated()->assertJsonPath('data.organization_id', null);

        // Change and cancel need meetings.edit: the planner (create only) books but cannot change or cancel
        $id = Meeting::where('host_id', $planner->id)->value('id');
        $this->as($planner)->patchJson('/api/v1/meetings/'.$id, ['time' => '16:00'])->assertForbidden()->assertJsonPath('errors.code', 'not_allowed');
        $this->as($planner)->postJson('/api/v1/cancel-meeting', ['id' => $id])->assertForbidden();
        $this->as($planner)->getJson('/api/v1/meetings/'.$id)->assertOk()->assertJsonPath('data.actions.change', false)->assertJsonPath('data.actions.cancel', false);
        $editorMeeting = Meeting::where('time', '09:30')->firstOrFail();
        $editor = \App\Models\Auth\User::find($editorMeeting->host_id);
        $this->as($editor)->patchJson('/api/v1/meetings/'.$editorMeeting->id, ['time' => '16:30'])->assertOk();
        $this->as($editor)->postJson('/api/v1/cancel-meeting', ['id' => $editorMeeting->id, 'reason' => 'Clash'])->assertOk();
        $this->assertSame('Clash', Meeting::find($editorMeeting->id)->cancel_reason);
        $this->assertSame($editor->id, (int) Meeting::find($editorMeeting->id)->cancelled_by);
    }

    public function test_team_access_levels_without_the_organizations_module_or_engine_follow_the_legacy_viewer_rule(): void
    {
        $orgBody = fn (string $time) => $this->body(['time' => $time, 'organization_id' => $this->organization->id]);

        // Platform switch on, module off for this organization: Viewers cannot book there, Editors can
        Modules::switch((int) $this->organization->id, 'meetings', false, null);
        $this->as($this->member('viewer'))->postJson('/api/v1/create-meeting', $orgBody('09:00'))->assertForbidden();
        $this->as($this->member('editor'))->postJson('/api/v1/create-meeting', $orgBody('09:30'))->assertCreated();
        $this->as($this->member('editor', 'revoked'))->postJson('/api/v1/create-meeting', $orgBody('11:00'))->assertForbidden();

        // The access engine off for this organization (on elsewhere): the same legacy rule
        \App\Modules\Access\Features::switch((int) $this->organization->id, false, null);
        $this->as($this->member('viewer'))->postJson('/api/v1/create-meeting', $orgBody('13:00'))->assertForbidden()->assertJsonPath('errors.code', 'not_allowed');
        $this->as($this->member('editor'))->postJson('/api/v1/create-meeting', $orgBody('13:30'))->assertCreated();

        // The meetings switch off everywhere: as today, anyone books
        $this->moduleOff('meetings');
        $this->as($this->member('viewer'))->postJson('/api/v1/create-meeting', $orgBody('12:00'))->assertCreated();
    }

    public function test_cancel_by_the_host_and_answers_by_invitees_work_as_today(): void
    {
        $host = $this->person();
        $guest = $this->person();
        $this->as($host)->postJson('/api/v1/create-meeting', $this->body(['client_id' => $guest->id]))->assertCreated();
        $row = Meeting::firstOrFail();

        $this->as($guest)->postJson('/api/v1/respond-meeting', ['id' => $row->id, 'response' => 'accepted'])->assertOk();
        $this->assertStringContainsString('Meeting accepted', (string) $this->noticesTo($host)->last());
        $this->as($guest)->postJson('/api/v1/cancel-meeting', ['id' => $row->id])->assertOk(); // an invitee's cancel is a decline
        $this->assertSame('declined', Meeting::find($row->id)->status);

        $this->as($host)->postJson('/api/v1/cancel-meeting', ['id' => $row->id, 'reason' => 'Travel'])->assertOk();
        $row = Meeting::find($row->id);
        $this->assertSame('cancelled', $row->status);
        $this->assertSame($host->id, (int) $row->cancelled_by);
        $this->as($host)->postJson('/api/v1/cancel-meeting', ['id' => $row->id])->assertStatus(422);
    }

    public function test_office_hours_keep_a_default_link_that_only_the_owner_reads(): void
    {
        $coach = $this->person();
        $hours = ['timezone' => 'Africa/Nairobi', 'day' => ['Monday'], 'start_hour' => ['09:00'], 'end_hour' => ['12:00']];

        $this->as($coach)->postJson('/api/v1/create-schedule', $hours + ['meeting_link' => 'not a link'])->assertStatus(422);
        $this->as($coach)->postJson('/api/v1/create-schedule', $hours + ['meeting_link' => 'https://meet.example.com/coach'])->assertOk();
        $this->assertSame('https://meet.example.com/coach', Schedule::where('user_id', $coach->id)->value('meeting_link'));
        $this->assertSame('https://meet.example.com/coach', $this->service()->defaultLink($coach));
        // Saving the hours without the field keeps the link
        $this->as($coach)->postJson('/api/v1/create-schedule', $hours)->assertOk();
        $this->assertSame('https://meet.example.com/coach', Schedule::where('user_id', $coach->id)->value('meeting_link'));

        $this->assertSame('https://meet.example.com/coach', $this->as($coach)->getJson('/api/v1/schedules')->json('schedules.0.meeting_link'));
        $other = $this->as($this->person())->getJson('/api/v1/client-schedules/'.$coach->id)->assertOk()->json('schedules');
        $this->assertArrayNotHasKey('meeting_link', $other);

        $this->moduleOff('meetings');
        $this->assertArrayNotHasKey('meeting_link', $this->as($coach)->getJson('/api/v1/schedules')->json('schedules.0'));
    }
}
