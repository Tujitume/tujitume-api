<?php

namespace Tests\Feature\Meetings;

use App\Models\Communication\Meeting;
use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Meetings\Contracts\LinkableResolver;
use App\Modules\Meetings\Exceptions\MeetingException;
use App\Modules\Meetings\Support\Linkables;
use App\Modules\Meetings\Support\MeetingsModule;
use App\Models\Auth\User;

/** MeetingService: the contract 10C and 10D build on (book, change, cancel, attendance, linked rows, free slots). */
class MeetingServiceTest extends MeetingsTestCase
{
    private function refused(callable $work, string $code): void
    {
        try {
            $work();
            $this->fail("Expected the {$code} refusal");
        } catch (MeetingException $e) {
            $this->assertSame($code, $e->code, $e->getMessage());
        }
    }

    public function test_a_booking_makes_one_row_per_invitee_with_one_group_key(): void
    {
        $host = $this->person();
        [$a, $b] = [$this->person('America/New_York'), $this->person()];

        $rows = $this->book($host, [$a, $b, $host], ['duration_minutes' => 90, 'description' => 'Agenda']);

        $this->assertCount(2, $rows);
        $this->assertSame(1, $rows->pluck('group_key')->unique()->count());
        $first = Meeting::findOrFail($rows->first()->id);
        $this->assertSame(90, (int) $first->duration_minutes);
        $this->assertSame('online', $first->place_type);
        $this->assertSame('2027-01-05 07:00:00', (string) $first->getRawOriginal('starts_at'));
        $this->assertSame('pending', $first->status);
        $this->assertSame($host->id, (int) $first->booked_by);
        $this->assertNull($first->organization_id);
        $this->assertSame(0, (int) $first->sequence);
        // Each invitee is invited (today's text), the host is told the invitations went out
        $this->assertStringContainsString('New meeting invitation', (string) $this->noticesTo($a)->first());
        $this->assertStringContainsString('Meeting scheduled', (string) $this->noticesTo($host)->first());
        $this->assertCount(1, $this->mailsTo($a->email));
    }

    public function test_length_place_and_past_are_checked(): void
    {
        $host = $this->person();
        $guest = $this->person();

        $this->refused(fn () => $this->book($host, [$guest], ['duration_minutes' => 45]), 'invalid_duration');
        $this->refused(fn () => $this->book($host, [$guest], ['place_type' => 'in_person']), 'invalid_place');
        $this->refused(fn () => $this->book($host, [$guest], ['place_type' => 'boat']), 'invalid_place');
        $this->refused(fn () => $this->book($host, [$guest], ['date' => '2027-01-04', 'time' => '10:30']), 'in_past'); // 07:30 UTC, now is 08:00
        $this->refused(fn () => $this->book($host, [$host]), 'no_invitees');

        $rows = $this->book($host, [$guest], ['place_type' => 'in_person', 'link' => 'https://ignored.example.com', 'location_address' => 'iHub, Ngong Road', 'location_lat' => -1.2921, 'location_lng' => 36.8219]);
        $row = Meeting::findOrFail($rows->first()->id);
        $this->assertSame('in_person', $row->place_type);
        $this->assertSame('', $row->link);
        $this->assertSame('iHub, Ngong Road', $row->location_address);
        $this->assertEqualsWithDelta(-1.2921, (float) $row->location_lat, 0.00001);

        // A map pin alone is a place too
        $pin = $this->book($host, [$guest], ['time' => '15:00', 'place_type' => 'in_person', 'location_lat' => 1.5, 'location_lng' => 2.5]);
        $this->assertNull(Meeting::findOrFail($pin->first()->id)->location_address);
    }

    public function test_the_host_cannot_be_double_booked(): void
    {
        $host = $this->person();
        $guest = $this->person();
        $this->book($host, [$guest], ['time' => '10:00', 'duration_minutes' => 60]);

        $this->refused(fn () => $this->book($host, [$this->person()], ['time' => '10:30']), 'clash');
        $this->refused(fn () => $this->book($host, [$this->person()], ['time' => '09:30', 'duration_minutes' => 60]), 'clash');
        // Back to back is fine
        $this->assertCount(1, $this->book($host, [$this->person()], ['time' => '11:00']));
        $this->assertCount(1, $this->book($host, [$this->person()], ['time' => '09:30']));

        // An accepted invitation keeps the host busy too; a cancelled meeting does not
        $other = $this->person();
        $rows = $this->book($other, [$host], ['time' => '14:00', 'status' => 'accepted']);
        $this->refused(fn () => $this->book($host, [$guest], ['time' => '14:00']), 'clash');
        $this->service()->cancel($rows->first(), $other);
        $this->assertCount(1, $this->book($host, [$guest], ['time' => '14:00']));

        // The guest's own meetings do not matter (only the host's)
        $this->assertCount(1, $this->book($this->person(), [$guest], ['time' => '10:00']));
    }

    public function test_office_hours_are_checked_when_asked_in_the_hosts_own_zone(): void
    {
        $coach = $this->person('Africa/Lagos');
        $mentee = $this->person();
        $this->assertFalse($this->service()->hasOfficeHours($coach));
        $this->officeHours($coach, ['Tuesday'], '09:00', '12:00', 'Africa/Lagos'); // Lagos is UTC+1, Nairobi UTC+3
        $this->assertTrue($this->service()->hasOfficeHours($coach));

        // 10:00 Nairobi = 08:00 Lagos: outside (hours start at 09:00 Lagos)
        $this->refused(fn () => $this->book($coach, [$mentee], ['booked_by' => $mentee, 'within_office_hours' => true]), 'outside_office_hours');
        // 13:30 Nairobi for 60 minutes runs past 12:00 Lagos
        $this->refused(fn () => $this->book($coach, [$this->person()], ['time' => '13:30', 'duration_minutes' => 60, 'within_office_hours' => true]), 'outside_office_hours');
        // 13:00 Nairobi = 11:00 Lagos, 60 minutes: ends exactly at 12:00
        $rows = $this->book($coach, [$mentee], ['booked_by' => $mentee, 'time' => '13:00', 'duration_minutes' => 60, 'within_office_hours' => true, 'status' => 'accepted']);
        $this->assertSame($mentee->id, (int) Meeting::findOrFail($rows->first()->id)->booked_by);
        $this->assertSame($coach->id, (int) $rows->first()->host_id);
        // Without the flag the hours are not checked
        $this->assertCount(1, $this->book($coach, [$this->person()], ['time' => '18:00']));

        // Booked by the mentee: the coach is told, the mentee gets a confirmation
        $this->assertStringContainsString('booked "Planning call" with you', (string) $this->noticesTo($coach)->first());
        $this->assertStringContainsString('is in your Meetings', (string) $this->noticesTo($mentee)->first());
    }

    public function test_free_slots_follow_the_length_hours_and_live_meetings(): void
    {
        $coach = $this->person();
        $this->officeHours($coach, ['Tuesday'], '09:00', '11:00');
        $this->book($coach, [$this->person()], ['time' => '09:30', 'duration_minutes' => 30]);

        $slots = $this->service()->freeSlots($coach, '2027-01-04', '2027-01-10', 60, 'Africa/Nairobi');
        $this->assertSame(['10:00'], array_column($slots, 'time'));
        $this->assertSame('2027-01-05', $slots[0]['date']);

        $thirty = array_column($this->service()->freeSlots($coach, '2027-01-04', '2027-01-10', 30, 'Africa/Nairobi'), 'time');
        $this->assertSame(['09:00', '10:00', '10:30'], $thirty);

        // In the reader's zone (New York is 8 hours behind Nairobi in January)
        $ny = $this->service()->freeSlots($coach, '2027-01-04', '2027-01-10', 60, 'America/New_York');
        $this->assertSame(['date' => '2027-01-05', 'time' => '02:00'], ['date' => $ny[0]['date'], 'time' => $ny[0]['time']]);
        $this->assertSame([], $this->service()->freeSlots($this->person(), '2027-01-04', '2027-01-10', 60, 'Africa/Nairobi'));
    }

    public function test_change_moves_every_row_raises_the_sequence_and_resets_reminders(): void
    {
        $host = $this->person();
        [$a, $b] = [$this->person(), $this->person()];
        $rows = $this->book($host, [$a, $b]);
        Meeting::whereIn('id', $rows->pluck('id'))->update(['reminders_sent' => 3]);

        $fresh = $this->service()->change($rows->first(), ['time' => '15:00', 'duration_minutes' => 60, 'title' => 'Moved call'], $host);

        $this->assertCount(2, $fresh);
        foreach ($fresh as $row) {
            $this->assertSame('15:00', $row->time);
            $this->assertSame('2027-01-05 12:00:00', (string) $row->getRawOriginal('starts_at'));
            $this->assertSame(60, (int) $row->duration_minutes);
            $this->assertSame(1, (int) $row->sequence);
            $this->assertSame(0, (int) $row->reminders_sent);
            $this->assertSame('Moved call', $row->title);
        }
        $this->assertStringContainsString('Meeting changed', (string) $this->noticesTo($a)->last());
        $this->assertStringContainsString('Meeting changed', (string) $this->noticesTo($b)->last());

        // Nothing changed: no new sequence
        $same = $this->service()->change($fresh->first(), ['time' => '15:00'], $host);
        $this->assertSame(1, (int) $same->first()->sequence);

        // Moving onto another of the host's meetings, or into the past, is refused
        $this->book($host, [$this->person()], ['time' => '17:00']);
        $this->refused(fn () => $this->service()->change($fresh->first(), ['time' => '16:30'], $host), 'clash');
        $this->refused(fn () => $this->service()->change($fresh->first(), ['date' => '2027-01-03'], $host), 'in_past');
        $this->refused(fn () => $this->service()->change($fresh->first(), ['duration_minutes' => 20], $host), 'invalid_duration');
    }

    public function test_an_older_meeting_without_a_group_key_gets_one_when_changed(): void
    {
        $host = $this->person();
        [$a, $b] = [$this->person(), $this->person()];
        $at = now();
        foreach ([$a, $b] as $client) {
            $m = new Meeting(['host_id' => $host->id, 'client_id' => $client->id, 'host_name' => 'H', 'client_name' => 'C', 'date' => '2027-01-06', 'time' => '09:00',
                'timezone' => 'Africa/Nairobi', 'starts_at' => '2027-01-06 06:00:00', 'title' => 'Old', 'link' => 'https://x.example.com', 'status' => 'active']);
            $m->created_at = $at;
            $m->updated_at = $at;
            $m->save();
        }
        $old = Meeting::where('client_id', $a->id)->firstOrFail();
        $this->assertNull($old->group_key);
        $this->assertCount(2, $this->service()->rowsOf($old));

        $fresh = $this->service()->change($old, ['time' => '10:00'], $host);
        $this->assertCount(2, $fresh);
        $this->assertSame(1, $fresh->pluck('group_key')->unique()->count());
        $this->assertNotNull($fresh->first()->group_key);
    }

    public function test_a_cancel_by_the_host_never_counts_against_the_invitee(): void
    {
        $host = $this->person();
        [$a, $b] = [$this->person(), $this->person()];
        $rows = $this->book($host, [$a, $b]);

        $cancelled = $this->service()->cancel($rows->first(), $host, 'Something came up');
        $this->assertCount(2, $cancelled);
        $row = Meeting::findOrFail($rows->first()->id);
        $this->assertSame('cancelled', $row->status);
        $this->assertSame($host->id, (int) $row->cancelled_by);
        $this->assertSame('Something came up', $row->cancel_reason);
        $this->assertFalse($this->service()->countsAgainstInvitee($row));
        $this->assertStringContainsString('Reason: Something came up', (string) $this->noticesTo($a)->last());
        $this->refused(fn () => $this->service()->cancel($row, $host), 'cancelled');

        // One invitee cancelling only their own row counts against them, and the host is told
        $rows = $this->book($host, [$a, $b], ['time' => '12:00']);
        $mine = $rows->firstWhere('client_id', $a->id);
        $this->service()->cancel($mine, $a, null, true);
        $this->assertTrue($this->service()->countsAgainstInvitee(Meeting::findOrFail($mine->id)));
        $this->assertSame('pending', Meeting::where('group_key', $mine->group_key)->where('client_id', $b->id)->value('status'));
        $this->assertStringContainsString('Meeting cancelled', (string) $this->noticesTo($host)->last());
    }

    public function test_attendance_is_the_hosts_after_the_start_and_missed_is_told(): void
    {
        $host = $this->person();
        $guest = $this->person();
        $rows = $this->book($host, [$guest], ['status' => 'accepted']);
        $row = $rows->first();

        $this->refused(fn () => $this->service()->markAttendance($row, $host, 'attended'), 'too_early');
        $this->travelTo(\Carbon\Carbon::parse('2027-01-05 07:10:00', 'UTC'));
        $this->refused(fn () => $this->service()->markAttendance($row, $guest, 'attended'), 'not_allowed');
        $this->refused(fn () => $this->service()->markAttendance($row, $host, 'late'), 'invalid_attendance');

        $marked = $this->service()->markAttendance($row, $host, 'missed', 'Did not join');
        $this->assertSame('missed', $marked->attendance);
        $this->assertSame('Did not join', $marked->attendance_note);
        $this->assertSame($host->id, (int) $marked->attendance_marked_by);
        $this->assertTrue($this->service()->countsAgainstInvitee($marked));
        $this->assertStringContainsString('Marked as missed', (string) $this->noticesTo($guest)->last());

        $this->service()->markAttendance($marked, $host, 'attended');
        $this->assertFalse($this->service()->countsAgainstInvitee(Meeting::findOrFail($row->id)));

        $this->travelTo(\Carbon\Carbon::parse('2027-01-04 08:00:00', 'UTC'));
        $other = $this->book($host, [$guest], ['time' => '16:00'])->first();
        $this->service()->cancel($other, $host);
        $this->travelTo(\Carbon\Carbon::parse('2027-01-06 08:00:00', 'UTC'));
        $this->refused(fn () => $this->service()->markAttendance(Meeting::findOrFail($other->id), $host, 'attended'), 'cancelled');
    }

    public function test_a_linked_booking_takes_the_records_organization_and_is_audited_by_name(): void
    {
        $officer = $this->member('editor');
        $rows = $this->book($officer, [$this->applicantUser], [
            'linkable_type' => 'deal_room', 'linkable_id' => $this->application->id, 'status' => 'accepted',
        ]);
        $row = Meeting::findOrFail($rows->first()->id);
        $this->assertSame((int) $this->organization->id, (int) $row->organization_id);
        $this->assertSame((int) $this->program->id, (int) $row->program_id);
        $this->assertSame((int) $this->application->id, (int) $row->application_id);
        $this->assertSame('accepted', $row->status);

        $this->actingAs($officer, 'sanctum');
        $this->service()->change($row, ['time' => '11:00'], $officer);
        $this->service()->cancel($row, $officer, 'Moved to email');

        $actions = OrganizationAuditLog::where('organization_id', $this->organization->id)->where('subject_type', 'meeting')->orderBy('id')->pluck('action')->all();
        $this->assertSame(['meeting_set', 'meeting_changed', 'meeting_cancelled'], $actions);
        $changed = OrganizationAuditLog::where('action', 'meeting_changed')->firstOrFail();
        $this->assertSame('10:00', $changed->changes['time']['old']);
        $this->assertSame('11:00', $changed->changes['time']['new']);
        // The generic row log is not written twice
        $this->assertSame(0, OrganizationAuditLog::where('subject_type', 'meeting')->whereIn('action', ['created', 'updated'])->count());

        $this->assertCount(1, $this->service()->forLinkable('deal_room', (int) $this->application->id));
        $this->assertCount(0, $this->service()->forLinkable('deal_room', 999999));
    }

    public function test_unknown_linked_records_are_refused_and_modules_can_register_their_own(): void
    {
        $host = $this->person();
        $this->refused(fn () => $this->book($host, [$this->person()], ['linkable_type' => 'spaceship', 'linkable_id' => 1]), 'invalid_linkable');
        $this->refused(fn () => $this->book($host, [$this->person()], ['linkable_type' => 'deal_room', 'linkable_id' => 999999]), 'invalid_linkable');

        Linkables::register('test_record', new class implements LinkableResolver {
            public function anchors(int $id): ?array { return $id === 7 ? ['organization_id' => 55, 'program_id' => 66, 'application_id' => null] : null; }
            public function canView(User $user, int $id): bool { return false; }
            public function summary(int $id): ?array { return ['title' => 'Record 7']; }
            public function route(int $id, ?User $viewer = null): ?array { return null; }
        });
        $rows = $this->book($host, [$this->person()], ['linkable_type' => 'test_record', 'linkable_id' => 7]);
        $this->assertSame(55, (int) Meeting::findOrFail($rows->first()->id)->organization_id);
        Linkables::forget('test_record');
    }

    public function test_with_the_switch_off_booking_is_exactly_todays(): void
    {
        $this->moduleOff('meetings');
        $host = $this->person();
        $guest = $this->person();

        // No new checks (even a time in the past and an odd length), today's columns only
        $rows = $this->book($host, [$guest], ['date' => '2027-01-01', 'duration_minutes' => 45]);
        $row = Meeting::findOrFail($rows->first()->id);
        $this->assertNull($row->group_key);
        $this->assertSame(30, (int) $row->duration_minutes);
        $this->assertNull($row->booked_by);
        $this->assertFalse(MeetingsModule::active());
        $this->assertCount(1, $this->service()->rowsOf($row));
    }
}
