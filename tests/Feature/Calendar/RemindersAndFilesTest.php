<?php

namespace Tests\Feature\Calendar;

use App\Modules\Calendar\Models\SessionAttendee;
use App\Modules\Calendar\Models\SessionReminder;
use App\Modules\Calendar\Support\Ics;
use App\Modules\Cohorts\Events\CohortMembershipChanged;
use App\Modules\Cohorts\Models\CohortMember;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;

/** Reminders (idempotent, again after a reschedule), the calendar file format, and cohort members joining and leaving. */
class RemindersAndFilesTest extends CalendarTestCase
{
    public function test_reminders_go_once_per_offset_and_again_after_a_reschedule(): void
    {
        $session = $this->publishedSession(['reminders' => [1440, 60]]);
        Mail::getSymfonyTransport()->flush();

        // Not due yet
        Artisan::call('calendar:send-reminders');
        $this->assertSame(0, SessionReminder::count());

        $this->travelTo(\Carbon\Carbon::parse('2027-01-10 06:05:00', 'UTC')); // a day before
        Artisan::call('calendar:send-reminders');
        Artisan::call('calendar:send-reminders');
        $this->assertSame(1, SessionReminder::where('offset_minutes', 1440)->count());
        $this->assertCount(1, $this->mailsTo($this->applicantUser->email));
        $this->assertSame('Reminder: Financial literacy workshop', $this->mailsTo('wanjiru@example.com')->first()->getSubject());
        $this->assertSame(2, (int) SessionReminder::first()->recipients);

        $this->travelTo(\Carbon\Carbon::parse('2027-01-11 05:01:00', 'UTC')); // an hour before
        Artisan::call('calendar:send-reminders');
        $this->assertSame(2, SessionReminder::count());

        // Moved to the next day: the reminders go again for the new time
        $this->as($this->orgUser)->postJson("/api/v1/calendar/sessions/{$session->id}/reschedule", ['date' => '2027-01-12', 'start_time' => '09:00'])->assertOk();
        $this->travelTo(\Carbon\Carbon::parse('2027-01-11 06:10:00', 'UTC'));
        Artisan::call('calendar:send-reminders');
        $this->assertSame(1, SessionReminder::where('sequence', 1)->count());

        // The module off: nothing is sent
        $this->moduleOff('calendar');
        $this->travelTo(\Carbon\Carbon::parse('2027-01-12 05:01:00', 'UTC'));
        Artisan::call('calendar:send-reminders');
        $this->assertSame(0, SessionReminder::where('sequence', 1)->where('offset_minutes', 60)->count());
    }

    public function test_the_calendar_file_escapes_text_and_folds_long_lines(): void
    {
        $session = $this->createSession(['title' => 'Pitch day; finals, Nairobi', 'format' => 'hybrid', 'virtual_url' => 'https://meet.example.com/abc',
            'instructions' => str_repeat('Prepare a five minute pitch. ', 10)]);
        $ics = Ics::forSession($session, Ics::REQUEST, 'p@example.com', 'Pat');
        $this->assertStringContainsString("SUMMARY:Pitch day\\; finals\\, Nairobi\r\n", $ics);
        $this->assertStringContainsString('URL:https://meet.example.com/abc', $ics);
        $this->assertStringContainsString('GEO:-1.2921;36.8219', $ics);
        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
        }
        $this->assertStringContainsString("\r\n ", $ics, 'long lines are folded');
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $ics);
        $this->assertSame('pitch-day-finals-nairobi.ics', Ics::filename($session));
    }

    public function test_a_cohort_member_who_joins_or_leaves_is_added_to_or_removed_from_upcoming_sessions(): void
    {
        $first = $this->applicant();
        $cohort = $this->cohort([$first]);
        $session = $this->createSession(['capacity' => 2, 'participants' => [['type' => 'cohort', 'id' => $cohort->id]]]);
        $this->postJson("/api/v1/calendar/sessions/{$session->id}/publish")->assertOk();
        Mail::getSymfonyTransport()->flush();

        $newcomer = $this->applicant();
        CohortMember::create(['cohort_id' => $cohort->id, 'organization_id' => $this->organization->id, 'program_id' => $this->program->id, 'user_id' => $newcomer->id, 'joined_at' => now()]);
        event(new CohortMembershipChanged((int) $this->organization->id, (int) $this->program->id, (int) $cohort->id, (int) $newcomer->id, null, CohortMembershipChanged::JOINED));
        $this->assertTrue(SessionAttendee::where('session_id', $session->id)->where('user_id', $newcomer->id)->exists());
        $this->assertSame('Invitation: Financial literacy workshop', $this->mailsTo($newcomer->email)->first()->getSubject());

        // Full: the next one is not added and the creator is told
        $third = $this->applicant();
        CohortMember::create(['cohort_id' => $cohort->id, 'organization_id' => $this->organization->id, 'program_id' => $this->program->id, 'user_id' => $third->id, 'joined_at' => now()]);
        event(new CohortMembershipChanged((int) $this->organization->id, (int) $this->program->id, (int) $cohort->id, (int) $third->id, null, CohortMembershipChanged::JOINED));
        $this->assertFalse(SessionAttendee::where('session_id', $session->id)->where('user_id', $third->id)->exists());
        $this->assertTrue(\App\Models\Communication\Notifications::where('receiver_id', $this->orgUser->id)->where('text', 'like', '%is full%')->exists());

        CohortMember::where('user_id', $newcomer->id)->update(['left_at' => now()]);
        event(new CohortMembershipChanged((int) $this->organization->id, (int) $this->program->id, (int) $cohort->id, (int) $newcomer->id, null, CohortMembershipChanged::LEFT));
        $this->assertFalse(SessionAttendee::where('session_id', $session->id)->where('user_id', $newcomer->id)->exists());
        $this->assertSame('No longer invited: Financial literacy workshop', $this->mailsTo($newcomer->email)->last()->getSubject());
    }
}
