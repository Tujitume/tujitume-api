<?php

namespace Tests\Feature\Meetings;

use App\Models\Communication\Meeting;
use App\Modules\Access\Modules;

/** The Phase 10B routes: one meeting, change, attendance, calendar file and a record's meetings. */
class MeetingRoutesTest extends MeetingsTestCase
{
    public function test_a_meeting_opens_for_its_people_only(): void
    {
        $host = $this->person();
        [$a, $b] = [$this->person(), $this->person()];
        $rows = $this->book($host, [$a, $b], ['duration_minutes' => 60]);
        $mine = $rows->firstWhere('client_id', $a->id);

        $data = $this->as($a)->getJson('/api/v1/meetings/'.$rows->first()->id)->assertOk()->json('data');
        $this->assertSame($mine->id, $data['id']); // the invitee sees their own invitation
        $this->assertFalse($data['is_host']);
        $this->assertSame('pending', $data['my_response']);
        $this->assertSame(60, $data['duration_minutes']);
        $this->assertSame('2027-01-05T08:00:00+00:00', $data['ends_at']);
        $this->assertCount(2, $data['attendees']);
        $this->assertFalse($data['actions']['change']);
        $this->assertTrue($data['actions']['respond']);
        $this->assertTrue($data['actions']['cancel']);

        $hostView = $this->as($host)->getJson('/api/v1/meetings/'.$mine->id)->assertOk()->json('data');
        $this->assertTrue($hostView['is_host']);
        $this->assertTrue($hostView['actions']['change']);
        $this->assertFalse($hostView['actions']['mark_attendance']);

        $this->as($this->person())->getJson('/api/v1/meetings/'.$mine->id)->assertNotFound();
        $this->as($a)->getJson('/api/v1/meetings/999999')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/meetings/'.$mine->id)->assertUnauthorized();
    }

    public function test_the_host_changes_the_whole_meeting(): void
    {
        $host = $this->person();
        [$a, $b] = [$this->person(), $this->person()];
        $rows = $this->book($host, [$a, $b]);

        $this->as($a)->patchJson('/api/v1/meetings/'.$rows->first()->id, ['time' => '12:00'])->assertForbidden()->assertJsonPath('errors.code', 'not_allowed');
        $this->as($this->person())->patchJson('/api/v1/meetings/'.$rows->first()->id, ['time' => '12:00'])->assertNotFound();
        $this->as($host)->patchJson('/api/v1/meetings/'.$rows->first()->id, ['duration_minutes' => 45])->assertStatus(422);

        $data = $this->as($host)->patchJson('/api/v1/meetings/'.$rows->first()->id, [
            'time' => '12:00', 'duration_minutes' => 90, 'place_type' => 'in_person', 'location_address' => 'Westlands office',
        ])->assertOk()->json('data');
        $this->assertSame('12:00', $data['time']);
        $this->assertSame(90, $data['duration_minutes']);
        $this->assertSame('in_person', $data['place_type']);
        $this->assertSame('', $data['link']);
        $this->assertSame(1, $data['sequence']);
        $this->assertSame(2, Meeting::where('group_key', $rows->first()->group_key)->where('time', '12:00')->where('sequence', 1)->count());

        $this->book($host, [$this->person()], ['time' => '15:00']);
        $this->as($host)->patchJson('/api/v1/meetings/'.$rows->first()->id, ['time' => '14:00'])->assertStatus(422)->assertJsonPath('errors.code', 'clash');

        $this->service()->cancel($rows->first(), $host);
        $this->as($host)->patchJson('/api/v1/meetings/'.$rows->first()->id, ['time' => '17:00'])->assertStatus(422)->assertJsonPath('errors.code', 'cancelled');
    }

    public function test_attendance_is_marked_by_the_host_after_the_start(): void
    {
        $host = $this->person();
        [$a, $b] = [$this->person(), $this->person()];
        $rows = $this->book($host, [$a, $b], ['status' => 'accepted']);
        $rowA = $rows->firstWhere('client_id', $a->id);

        $this->as($host)->postJson('/api/v1/meetings/'.$rowA->id.'/attendance', ['attendance' => 'attended'])->assertStatus(422)->assertJsonPath('errors.code', 'too_early');
        $this->travelTo(\Carbon\Carbon::parse('2027-01-05 07:45:00', 'UTC'));
        $this->as($a)->postJson('/api/v1/meetings/'.$rowA->id.'/attendance', ['attendance' => 'attended'])->assertForbidden();
        $this->as($host)->postJson('/api/v1/meetings/'.$rowA->id.'/attendance', ['attendance' => 'maybe'])->assertStatus(422);

        $data = $this->as($host)->postJson('/api/v1/meetings/'.$rowA->id.'/attendance', ['attendance' => 'missed', 'note' => 'No show'])->assertOk()->json('data');
        $marked = collect($data['attendees'])->firstWhere('user_id', $a->id);
        $this->assertSame('missed', $marked['attendance']);
        $this->assertSame('No show', $marked['attendance_note']);
        $this->assertNull(collect($data['attendees'])->firstWhere('user_id', $b->id)['attendance']);
        $this->assertTrue($data['actions']['mark_attendance']);

        // The invitee sees their own mark (and not the note on someone else's)
        $mineView = $this->as($a)->getJson('/api/v1/meetings/'.$rowA->id)->json('data');
        $this->assertSame('missed', $mineView['my_attendance']);
        $list = $this->as($a)->getJson('/api/v1/meetings')->json('meetings.0');
        $this->assertSame('missed', $list['my_attendance']);
        $this->assertNull($this->as($b)->getJson('/api/v1/meetings/'.$rowA->id)->json('data.attendees.0.attendance_note'));
    }

    public function test_the_calendar_file_has_the_real_length_place_and_sequence(): void
    {
        $host = $this->person();
        $guest = $this->person();
        $rows = $this->book($host, [$guest], ['duration_minutes' => 90, 'place_type' => 'in_person', 'location_address' => 'Kenyatta Ave, Nairobi', 'location_lat' => -1.28, 'location_lng' => 36.82, 'title' => 'Site walk, phase 1']);
        $this->service()->change($rows->first(), ['time' => '11:00'], $host);

        $res = $this->as($guest)->get('/api/v1/meetings/'.$rows->first()->id.'/ics')->assertOk();
        $this->assertStringContainsString('text/calendar', (string) $res->headers->get('Content-Type'));
        $this->assertStringContainsString('site-walk-phase-1.ics', (string) $res->headers->get('Content-Disposition'));
        $ics = $res->getContent();
        $this->assertStringContainsString('DTSTART:20270105T080000Z', $ics);
        $this->assertStringContainsString('DTEND:20270105T093000Z', $ics);
        $this->assertStringContainsString('SEQUENCE:1', $ics);
        $this->assertStringContainsString('LOCATION:Kenyatta Ave\\, Nairobi', $ics);
        $this->assertStringContainsString('GEO:-1.28;36.82', $ics);
        $this->assertStringContainsString('SUMMARY:Site walk\\, phase 1', $ics);
        $this->assertStringContainsString('UID:'.$rows->first()->group_key.'@tujitume', $ics);
        $this->assertStringContainsString('STATUS:CONFIRMED', $ics);

        $online = $this->book($host, [$guest], ['time' => '16:00']);
        $ics = $this->as($host)->get('/api/v1/meetings/'.$online->first()->id.'/ics')->getContent();
        $this->assertStringContainsString('URL:https://meet.example.com/plan', $ics);
        $this->assertStringContainsString('DTEND:20270105T133000Z', $ics);

        $this->as($this->person())->get('/api/v1/meetings/'.$online->first()->id.'/ics')->assertNotFound();
        $this->service()->cancel($online->first(), $host);
        $this->assertStringContainsString('STATUS:CANCELLED', $this->as($guest)->get('/api/v1/meetings/'.$online->first()->id.'/ics')->getContent());
    }

    public function test_a_deal_rooms_meetings_are_listed_for_the_people_who_see_it(): void
    {
        $editor = $this->member('editor');
        $rows = $this->book($editor, [$this->applicantUser], ['linkable_type' => 'deal_room', 'linkable_id' => $this->application->id, 'status' => 'accepted']);
        $url = '/api/v1/meetings/linked/deal_room/'.$this->application->id;

        $res = $this->as($this->applicantUser)->getJson($url)->assertOk();
        $this->assertCount(1, $res->json('data.items'));
        $this->assertSame('deal_room', $res->json('data.linked.type'));
        $this->assertSame('dashboard.entrepreneur.programsDealroom.detail', $res->json('data.linked.route.name'));
        $this->assertSame('dashboard.programOrg.programDealroomDetail', $this->as($this->orgUser)->getJson($url)->assertOk()->json('data.linked.route.name'));
        $this->as($this->member('viewer'))->getJson($url)->assertOk(); // the team with access to the program sees them

        // The meeting itself opens for the team (it can see the deal room) and shows the linked record
        $linked = $this->as($this->orgUser)->getJson('/api/v1/meetings/'.$rows->first()->id)->assertOk()->json('data.linked');
        $this->assertSame($this->application->id, $linked['id']);
        $this->assertNotNull($linked['title']);
        $this->assertFalse($this->as($this->orgUser)->getJson('/api/v1/meetings/'.$rows->first()->id)->json('data.actions.change'));

        // Another organization, a stranger, an unknown kind or record: 404
        [$otherOwner] = $this->otherOrganization();
        $this->as($otherOwner)->getJson($url)->assertNotFound();
        $this->as($otherOwner)->getJson('/api/v1/meetings/'.$rows->first()->id)->assertNotFound();
        $this->as($this->person())->getJson($url)->assertNotFound();
        $this->as($this->applicantUser)->getJson('/api/v1/meetings/linked/spaceship/1')->assertNotFound();
        $this->as($this->applicantUser)->getJson('/api/v1/meetings/linked/deal_room/999999')->assertNotFound();

        // The module off for the organization: the record's meetings are not listed
        Modules::switch((int) $this->organization->id, 'meetings', false, null);
        $this->as($this->applicantUser)->getJson($url)->assertNotFound();
        $this->as($this->orgUser)->getJson('/api/v1/meetings/'.$rows->first()->id)->assertNotFound(); // not a participant
        $this->as($this->applicantUser)->getJson('/api/v1/meetings/'.$rows->first()->id)->assertOk(); // a participant still sees their meeting
    }
}
