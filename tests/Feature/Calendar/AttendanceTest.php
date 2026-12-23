<?php

namespace Tests\Feature\Calendar;

use App\Modules\Calendar\Events\SessionCompleted;
use App\Modules\Calendar\Models\SessionAttendee;
use App\Modules\Calendar\Support\CheckinToken;
use App\Modules\Calendar\Support\SessionDirectory;
use Illuminate\Support\Facades\Event;

/**
 * Attendance (PHASE4_DESIGN.md section 4): QR check-in by a signed-in invitee, the guest link, the register by hand,
 * completing a session (SessionCompleted), reports and the audited export, the requirement for completion per cohort.
 */
class AttendanceTest extends CalendarTestCase
{
    public function test_an_invitee_checks_in_with_the_session_qr_inside_the_window_present_then_late(): void
    {
        $session = $this->publishedSession();
        $code = $this->as($this->orgUser)->getJson("/api/v1/calendar/sessions/{$session->id}/checkin-code")->assertOk()->json('data');
        $this->assertStringContainsString('/calendar/check-in/'.$code['token'], $code['url']);
        $this->assertFalse($code['open_now']);

        // Too early (the window opens an hour before 06:00 UTC)
        $this->as($this->applicantUser)->postJson('/api/v1/my/calendar/check-in', ['token' => $code['token']])->assertUnprocessable()->assertJsonPath('errors.code', 'checkin_closed');

        $this->travelTo(\Carbon\Carbon::parse('2027-01-11 05:30:00', 'UTC'));
        $this->as($this->applicantUser)->postJson('/api/v1/my/calendar/check-in', ['token' => $code['token']])->assertOk()
            ->assertJsonPath('data.my_attendance.status.value', 'present')->assertJsonPath('data.my_attendance.method', 'qr');
        // Again: nothing changes
        $this->postJson('/api/v1/my/calendar/check-in', ['token' => $code['token']])->assertOk()->assertJsonPath('data.my_attendance.status.value', 'present');
        $log = $this->auditRow('checkin_recorded');
        $this->assertSame('qr', $log->changes['method']['new']);
        $this->assertStringNotContainsString($code['token'], json_encode($log->changes), 'the token is never logged');

        // Someone not invited, a forged code, a rotated code
        $this->as($this->applicant())->postJson('/api/v1/my/calendar/check-in', ['token' => $code['token']])->assertForbidden()->assertJsonPath('errors.code', 'not_invited');
        $this->postJson('/api/v1/my/calendar/check-in', ['token' => $session->id.'.AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'])->assertNotFound()->assertJsonPath('errors.code', 'invalid_code');
        $this->as($this->orgUser)->postJson("/api/v1/calendar/sessions/{$session->id}/checkin-code/rotate")->assertOk();
        $this->as($this->applicantUser)->postJson('/api/v1/my/calendar/check-in', ['token' => $code['token']])->assertNotFound();
        $this->assertNotNull($this->auditRow('checkin_code_rotated'));
    }

    public function test_late_after_ten_minutes_and_manual_only_sessions_refuse_the_qr(): void
    {
        $session = $this->publishedSession();
        $this->travelTo(\Carbon\Carbon::parse('2027-01-11 06:25:00', 'UTC'));
        $token = CheckinToken::forSession($session->fresh());
        $this->as($this->applicantUser)->postJson('/api/v1/my/calendar/check-in', ['token' => $token])->assertOk()
            ->assertJsonPath('message', 'Checked in (late).')->assertJsonPath('data.my_attendance.status.value', 'late');

        $manual = $this->publishedSession(['title' => 'Manual', 'date' => '2027-01-11', 'start_time' => '15:00', 'venue_name' => 'Room 9', 'checkin_method' => 'manual']);
        $this->as($this->orgUser)->getJson("/api/v1/calendar/sessions/{$manual->id}/checkin-code")->assertUnprocessable()->assertJsonPath('errors.code', 'manual_only');
    }

    public function test_a_guest_checks_in_with_their_personal_link_only(): void
    {
        $session = $this->publishedSession();
        $guest = SessionAttendee::where('session_id', $session->id)->whereNull('user_id')->firstOrFail();
        $token = CheckinToken::forGuest($session->fresh(), $guest);

        $this->getJson('/api/v1/calendar/guest-check-in/'.$token)->assertOk()
            ->assertJsonPath('data.session.title', 'Financial literacy workshop')
            ->assertJsonPath('data.guest.name', 'Wanjiru Guest')
            ->assertJsonPath('data.attendance.value', 'expected')
            ->assertJsonMissingPath('data.session.virtual')
            ->assertJsonMissingPath('data.materials');
        $this->postJson('/api/v1/calendar/guest-check-in/'.$token)->assertUnprocessable()->assertJsonPath('errors.code', 'checkin_closed');

        $this->travelTo(\Carbon\Carbon::parse('2027-01-11 06:05:00', 'UTC'));
        $this->postJson('/api/v1/calendar/guest-check-in/'.$token)->assertOk()->assertJsonPath('data.attendance.value', 'present');
        $this->assertSame('guest_link', $guest->fresh()->checkin_method);

        // A forged link, the session token used as a guest link, the module switched off
        $this->postJson('/api/v1/calendar/guest-check-in/g'.$guest->id.'.forgedforgedforgedforged')->assertNotFound();
        $this->postJson('/api/v1/calendar/guest-check-in/'.CheckinToken::forSession($session->fresh()))->assertNotFound();
        $this->moduleOff('calendar');
        $this->getJson('/api/v1/calendar/guest-check-in/'.$token)->assertNotFound();
    }

    public function test_the_register_by_hand_and_completing_a_session(): void
    {
        $session = $this->publishedSession();
        $ids = SessionAttendee::where('session_id', $session->id)->orderBy('id')->pluck('id')->all();
        $this->as($this->orgUser);
        $this->patchJson("/api/v1/calendar/sessions/{$session->id}/attendance", ['marks' => [['attendee_id' => $ids[0], 'status' => 'present']]])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'too_early');
        $this->postJson("/api/v1/calendar/sessions/{$session->id}/complete")->assertUnprocessable()->assertJsonPath('errors.code', 'not_started');

        $this->travelTo(\Carbon\Carbon::parse('2027-01-11 06:30:00', 'UTC'));
        $this->patchJson("/api/v1/calendar/sessions/{$session->id}/attendance", ['marks' => [['attendee_id' => 999999, 'status' => 'present']]])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'invalid');
        $this->patchJson("/api/v1/calendar/sessions/{$session->id}/attendance", ['marks' => [['attendee_id' => $ids[0], 'status' => 'nonsense']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['marks.0.status']);
        $this->patchJson("/api/v1/calendar/sessions/{$session->id}/attendance", ['marks' => [
            ['attendee_id' => $ids[0], 'status' => 'late', 'note' => 'Traffic on Mombasa Road'],
        ]])->assertOk()->assertJsonPath('data.changed', 1);
        $log = $this->auditRow('attendance_marked');
        $this->assertSame(['old' => 'expected', 'new' => 'late'], $log->changes['attendee:'.$ids[0]]);
        $this->assertStringNotContainsString('Traffic', json_encode($log->changes), 'notes are personal: not in the audit');

        $register = $this->getJson("/api/v1/calendar/sessions/{$session->id}/attendance")->assertOk()->json('data.items');
        $this->assertSame('Traffic on Mombasa Road', collect($register)->firstWhere('id', $ids[0])['note']);
        $this->assertNotNull(collect($register)->firstWhere('id', $ids[0])['email'], 'staff see emails');

        // A viewer reads the register but cannot mark it
        $this->as($this->member('viewer'))->getJson("/api/v1/calendar/sessions/{$session->id}/attendance")->assertOk();
        $this->patchJson("/api/v1/calendar/sessions/{$session->id}/attendance", ['marks' => [['attendee_id' => $ids[1], 'status' => 'present']]])->assertForbidden();

        Event::fake([SessionCompleted::class]);
        $this->as($this->orgUser)->postJson("/api/v1/calendar/sessions/{$session->id}/complete")->assertOk()->assertJsonPath('data.status.value', 'completed')
            ->assertJsonPath('data.counts.absent', 1)->assertJsonPath('data.counts.late', 1);
        Event::assertDispatched(SessionCompleted::class, fn (SessionCompleted $e) => $e->sessionId === (int) $session->id
            && $e->organizationId === (int) $this->organization->id && $e->programId === (int) $this->program->id
            && $e->attendeeUserIds === [(int) $this->applicantUser->id] && $e->cohortIds === []);
        $this->assertSame(['old' => 0, 'new' => 1], $this->auditRow('session_completed')->changes['marked_absent']);
        $this->assertSame([(int) $this->applicantUser->id => 'late'], SessionDirectory::attendanceOf((int) $session->id));

        // After completion: post-session materials only, and the register can still be corrected
        $this->patchJson("/api/v1/calendar/sessions/{$session->id}", ['materials' => [['phase' => 'after', 'kind' => 'recording', 'title' => 'Recording', 'url' => 'https://example.com/rec']]])
            ->assertOk()->assertJsonPath('data.materials.0.kind', 'recording');
        $this->patchJson("/api/v1/calendar/sessions/{$session->id}", ['title' => 'New title'])->assertUnprocessable()->assertJsonPath('errors.code', 'session_closed');
        $this->patchJson("/api/v1/calendar/sessions/{$session->id}/attendance", ['marks' => [['attendee_id' => $ids[1], 'status' => 'excused']]])->assertOk();
    }

    public function test_reports_and_the_export_follow_each_sessions_completion_rule_and_the_export_is_audited(): void
    {
        $session = $this->publishedSession(['completion_rule' => 'present_only']);
        $ids = SessionAttendee::where('session_id', $session->id)->orderBy('id')->pluck('id')->all();
        $this->travelTo(\Carbon\Carbon::parse('2027-01-11 07:00:00', 'UTC'));
        $this->as($this->orgUser)->patchJson("/api/v1/calendar/sessions/{$session->id}/attendance", ['marks' => [
            ['attendee_id' => $ids[0], 'status' => 'late'],
            ['attendee_id' => $ids[1], 'status' => 'present'],
        ]])->assertOk();
        $this->postJson("/api/v1/calendar/sessions/{$session->id}/complete")->assertOk();

        $report = $this->getJson('/api/v1/calendar/reports/attendance?from=2027-01-01&to=2027-01-31')->assertOk()->json('data');
        $this->assertSame(1, $report['totals']['completed_sessions']);
        $this->assertSame(1, $report['sessions'][0]['attended'], 'present only: late does not count');
        $this->assertEquals(50.0, $report['sessions'][0]['rate']);
        $this->assertEquals(50.0, $report['totals']['rate']);

        $csv = $this->get('/api/v1/calendar/reports/attendance/export?from=2027-01-01&to=2027-01-31')->assertOk();
        $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));
        $this->assertStringContainsString('wanjiru@example.com', $csv->getContent());
        $log = $this->auditRow('attendance_exported');
        $this->assertSame(2, $log->changes['rows']['new']);

        // Exports are calendar.export: a custom role with view only cannot
        $reader = $this->member('internal_reviewer');
        $coach = $this->systemRole('business_coach');
        $coach->permissions()->whereIn('permission', ['calendar.view', 'calendar.export'])->delete();
        $this->give($reader, $this->customRole(['calendar.view' => 'organization'], 'Calendar reader'));
        \Illuminate\Support\Facades\Cache::flush();
        $this->as($reader)->getJson('/api/v1/calendar/reports/attendance')->assertOk();
        $this->get('/api/v1/calendar/reports/attendance/export')->assertForbidden();
    }

    public function test_attendance_requirement_for_completion_per_cohort_member(): void
    {
        $alice = $this->applicant();
        $bob = $this->applicant();
        $cohort = $this->cohort([$alice, $bob]);
        $this->as($this->orgUser);
        $s1 = $this->createSession(['title' => 'Module 1', 'participants' => [['type' => 'cohort', 'id' => $cohort->id]]]);
        $s2 = $this->createSession(['title' => 'Module 2', 'date' => '2027-01-12', 'participants' => [['type' => 'cohort', 'id' => $cohort->id]]]);
        $optional = $this->createSession(['title' => 'Optional', 'date' => '2027-01-13', 'attendance_required' => false, 'participants' => [['type' => 'cohort', 'id' => $cohort->id]]]);
        foreach ([$s1, $s2, $optional] as $s) {
            $this->postJson("/api/v1/calendar/sessions/{$s->id}/publish")->assertOk();
        }
        $this->travelTo(\Carbon\Carbon::parse('2027-01-14 12:00:00', 'UTC'));
        $mark = function ($session, $user, $status) {
            $id = SessionAttendee::where('session_id', $session->id)->where('user_id', $user->id)->value('id');
            $this->patchJson("/api/v1/calendar/sessions/{$session->id}/attendance", ['marks' => [['attendee_id' => $id, 'status' => $status]]])->assertOk();
        };
        $mark($s1, $alice, 'present');
        $mark($s2, $alice, 'late');
        $mark($s1, $bob, 'present');
        foreach ([$s1, $s2, $optional] as $s) {
            $this->postJson("/api/v1/calendar/sessions/{$s->id}/complete")->assertOk();
        }

        $result = $this->getJson("/api/v1/calendar/cohorts/{$cohort->id}/completion")->assertOk()->json('data');
        $this->assertSame(80, $result['min_percent']);
        $this->assertSame('default', $result['source']);
        $this->assertSame(2, $result['sessions_required']);
        $byUser = collect($result['members'])->keyBy('user_id');
        $this->assertEquals(100.0, $byUser[$alice->id]['percent']);
        $this->assertTrue($byUser[$alice->id]['meets_requirement']);
        $this->assertEquals(50.0, $byUser[$bob->id]['percent']);
        $this->assertFalse($byUser[$bob->id]['meets_requirement']);

        $this->putJson('/api/v1/calendar/requirements', ['cohort_id' => $cohort->id, 'min_percent' => 50])->assertOk();
        $this->assertSame(['old' => null, 'new' => 50], $this->auditRow('attendance_requirement_changed')->changes['min_percent']);
        $again = $this->getJson("/api/v1/calendar/cohorts/{$cohort->id}/completion")->assertOk()->json('data');
        $this->assertSame('cohort', $again['source']);
        $this->assertTrue(collect($again['members'])->firstWhere('user_id', $bob->id)['meets_requirement']);
        $this->assertEquals(50.0, SessionDirectory::attendancePercent((int) $bob->id, (int) $cohort->id));
        $this->getJson('/api/v1/calendar/requirements')->assertOk()->assertJsonPath('data.items.0.min_percent', 50);

        [$otherOwner, $otherOrg] = $this->otherOrganization();
        $this->moduleOn('calendar', $otherOrg);
        $this->as($otherOwner)->getJson("/api/v1/calendar/cohorts/{$cohort->id}/completion")->assertNotFound();
        $this->putJson('/api/v1/calendar/requirements', ['cohort_id' => $cohort->id, 'min_percent' => 10])->assertUnprocessable();
    }
}
