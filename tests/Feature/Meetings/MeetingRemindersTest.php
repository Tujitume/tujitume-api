<?php

namespace Tests\Feature\Meetings;

use App\Models\Communication\Meeting;

/** meetings:send-reminders (24 hours and 1 hour before, once each) and the meeting email. */
class MeetingRemindersTest extends MeetingsTestCase
{
    private function reminders($user)
    {
        return $this->noticesTo($user)->filter(fn ($t) => str_starts_with((string) $t, 'Meeting reminder'))->values();
    }

    public function test_each_reminder_goes_once_to_everyone_still_in_the_meeting(): void
    {
        $host = $this->person();
        [$a, $b] = [$this->person(), $this->person()];
        // Tuesday 2027-01-05 10:00 Nairobi = 07:00 UTC; now is Monday 08:00 UTC
        $rows = $this->book($host, [$a, $b]);
        Meeting::where('client_id', $b->id)->update(['status' => 'declined']);

        // 23 hours before: inside the 24-hour window (it opened at 07:00 UTC Monday)
        $this->artisan('meetings:send-reminders')->assertSuccessful();
        $this->assertCount(1, $this->reminders($host));
        $this->assertCount(1, $this->reminders($a));
        $this->assertCount(0, $this->reminders($b));
        $this->assertStringContainsString('starts tomorrow', (string) $this->reminders($a)->first());
        $this->assertSame(1, (int) Meeting::find($rows->firstWhere('client_id', $a->id)->id)->reminders_sent);
        $this->artisan('meetings:send-reminders')->assertSuccessful();
        $this->assertCount(1, $this->reminders($a));

        // 45 minutes before: the hour reminder, once
        $this->travelTo(\Carbon\Carbon::parse('2027-01-05 06:15:00', 'UTC'));
        $this->artisan('meetings:send-reminders')->assertSuccessful();
        $this->artisan('meetings:send-reminders')->assertSuccessful();
        $this->assertCount(2, $this->reminders($a));
        $this->assertCount(2, $this->reminders($host));
        $this->assertStringContainsString('in about an hour', (string) $this->reminders($a)->last());
        $this->assertSame(3, (int) Meeting::find($rows->firstWhere('client_id', $a->id)->id)->reminders_sent);
        $this->assertGreaterThanOrEqual(2, $this->mailsTo($a->email)->filter(fn ($m) => str_contains((string) $m->getSubject(), 'meeting'))->count());
    }

    public function test_late_cancelled_and_switched_off_meetings_get_no_reminders(): void
    {
        $host = $this->person();
        $guest = $this->person();
        // Booked 3 hours before: the day reminder is not sent late
        $soon = $this->book($host, [$guest], ['date' => '2027-01-04', 'time' => '14:00']); // 11:00 UTC
        $this->artisan('meetings:send-reminders')->assertSuccessful();
        $this->assertCount(0, $this->reminders($guest));

        $cancelled = $this->book($host, [$guest], ['time' => '10:30']);
        $this->service()->cancel($cancelled->first(), $host);
        $this->artisan('meetings:send-reminders')->assertSuccessful();
        $this->assertCount(0, $this->reminders($guest));

        // A changed meeting reminds again
        $moved = $this->book($host, [$guest], ['time' => '10:00']);
        $this->artisan('meetings:send-reminders')->assertSuccessful();
        $this->assertCount(1, $this->reminders($guest));
        $this->service()->change($moved->first(), ['time' => '10:15'], $host);
        $this->travelTo(\Carbon\Carbon::parse('2027-01-04 08:20:00', 'UTC'));
        $this->artisan('meetings:send-reminders')->assertSuccessful();
        $this->assertCount(2, $this->reminders($guest));

        $this->moduleOff('meetings');
        $this->travelTo(\Carbon\Carbon::parse('2027-01-04 10:10:00', 'UTC'));
        $this->artisan('meetings:send-reminders')->assertSuccessful();
        $this->assertCount(2, $this->reminders($guest));
        $this->assertSame(0, (int) Meeting::find($soon->first()->id)->reminders_sent);
    }

    public function test_the_email_shows_length_place_and_reason_only_with_the_switch_on(): void
    {
        $host = $this->person();
        $guest = $this->person();
        $rows = $this->book($host, [$guest], ['duration_minutes' => 90, 'place_type' => 'in_person', 'location_address' => 'Ngong Road', 'location_lat' => 1, 'location_lng' => 2]);
        $this->service()->cancel($rows->first(), $host, 'Rain');

        $bodies = $this->mailsTo($guest->email)->map(fn ($m) => (string) $m->getHtmlBody());
        $this->assertStringContainsString('1 hour 30 minutes', $bodies[0]);
        $this->assertStringContainsString('In person, Ngong Road', $bodies[0]);
        $this->assertStringContainsString('Open the map', $bodies[0]);
        $this->assertStringNotContainsString('Join Meeting', $bodies[0]);
        $this->assertStringContainsString('Rain', $bodies[1]);

        // Switch off: today's email (no length or place lines)
        $this->moduleOff('meetings');
        $other = $this->person();
        $this->book($host, [$other], ['time' => '16:00']);
        $today = (string) $this->mailsTo($other->email)->first()->getHtmlBody();
        $this->assertStringContainsString('Join Meeting', $today);
        $this->assertStringNotContainsString('Length:', $today);
    }
}
