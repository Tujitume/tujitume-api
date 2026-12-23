<?php

namespace Tests\Feature\Calendar;

use App\Models\Auth\User;

/**
 * G3-4.2 (Q-16): the Business Coach system role keeps calendar.view and calendar.export for today's events routes, but on
 * the calendar's staff routes a coach without another calendar role is treated like an invitee: their own published
 * sessions only, the register only of sessions they lead, and no reports, exports, completion or facilitator list.
 */
class CoachLimitTest extends CalendarTestCase
{
    /** @return array{0: User, 1: array<string,int>} the coach and the sessions: invited, leads, other, draft */
    private function fixture(): array
    {
        $coach = $this->member('internal_reviewer');
        $invited = $this->createSession(['title' => 'Coach invited', 'participants' => [
            ['type' => 'user', 'id' => $coach->id], ['type' => 'user', 'id' => $this->applicantUser->id],
        ]]);
        $this->postJson("/api/v1/calendar/sessions/{$invited->id}/publish")->assertOk();
        $leads = $this->createSession(['title' => 'Coach leads', 'date' => '2027-01-12', 'facilitator_user_id' => $coach->id,
            'participants' => [['type' => 'user', 'id' => $this->applicantUser->id]]]);
        $this->postJson("/api/v1/calendar/sessions/{$leads->id}/publish")->assertOk();
        $other = $this->createSession(['title' => 'Not the coach', 'date' => '2027-01-13', 'participants' => [['type' => 'user', 'id' => $this->applicantUser->id]]]);
        $this->postJson("/api/v1/calendar/sessions/{$other->id}/publish")->assertOk();
        $draft = $this->createSession(['title' => 'Draft inviting the coach', 'date' => '2027-01-14', 'participants' => [['type' => 'user', 'id' => $coach->id]]]);

        return [$coach, ['invited' => $invited->id, 'leads' => $leads->id, 'other' => $other->id, 'draft' => $draft->id]];
    }

    private function listed(): array
    {
        $titles = array_column($this->getJson('/api/v1/calendar/sessions?from=2027-01-01&to=2027-01-31')->assertOk()->json('data.items'), 'title');
        sort($titles);

        return $titles;
    }

    public function test_a_coach_only_sees_the_published_sessions_they_lead_or_are_invited_to(): void
    {
        [$coach, $ids] = $this->fixture();
        $this->as($coach);

        $this->assertSame(['Coach invited', 'Coach leads'], $this->listed());
        $this->getJson('/api/v1/calendar/options')->assertOk()->assertJsonPath('data.own_sessions_only', true);
        $upcoming = $this->getJson('/api/v1/calendar/upcoming')->assertOk()->json('data');
        $this->assertSame(['Coach invited', 'Coach leads'], array_column($upcoming['next'], 'title'));
        $this->assertSame(0, $upcoming['drafts']);

        // Invited: the session without the guest list, no register
        $invited = $this->getJson("/api/v1/calendar/sessions/{$ids['invited']}")->assertOk()->json('data');
        $this->assertSame([], $invited['participants']);
        $this->assertFalse($invited['register_visible']);
        $this->getJson("/api/v1/calendar/sessions/{$ids['invited']}/attendance")->assertForbidden();
        $this->get("/api/v1/calendar/sessions/{$ids['invited']}/ics")->assertOk();

        // Leads: the session with its invitees and the register
        $leads = $this->getJson("/api/v1/calendar/sessions/{$ids['leads']}")->assertOk()->json('data');
        $this->assertNotEmpty($leads['participants']);
        $this->assertTrue($leads['register_visible']);
        $this->assertCount(1, $this->getJson("/api/v1/calendar/sessions/{$ids['leads']}/attendance")->assertOk()->json('data.items'));

        // Anything else: refused
        $this->getJson("/api/v1/calendar/sessions/{$ids['other']}")->assertForbidden();
        $this->getJson("/api/v1/calendar/sessions/{$ids['draft']}")->assertForbidden();
        $this->getJson("/api/v1/calendar/sessions/{$ids['other']}/attendance")->assertForbidden();
        $this->getJson('/api/v1/calendar/facilitators')->assertForbidden();
    }

    public function test_a_coach_cannot_read_or_export_the_organizations_attendance(): void
    {
        [$coach] = $this->fixture();
        $cohort = $this->cohort([$this->applicant()]);
        $this->as($coach);

        $this->get('/api/v1/calendar/reports/attendance/export?from=2027-01-01&to=2027-01-31')->assertForbidden();
        $this->getJson('/api/v1/calendar/reports/attendance?from=2027-01-01&to=2027-01-31')->assertForbidden();
        $this->getJson("/api/v1/calendar/cohorts/{$cohort->id}/completion")->assertForbidden();
        $this->assertSame(0, \App\Models\Organizations\OrganizationAuditLog::where('action', 'attendance_exported')->count());

        // A role without anything in the calendar changes nothing
        $this->give($coach, $this->customRole(['cohorts.view' => 'organization'], 'Cohort reader'));
        $this->as($coach->fresh());
        $this->get('/api/v1/calendar/reports/attendance/export?from=2027-01-01&to=2027-01-31')->assertForbidden();
        $this->assertSame(['Coach invited', 'Coach leads'], $this->listed());
    }

    public function test_a_coach_who_also_holds_a_calendar_role_keeps_full_staff_access(): void
    {
        [$coach, $ids] = $this->fixture();
        $this->give($coach, $this->customRole(['calendar.view' => 'organization'], 'Calendar reader'));
        $this->as($coach->fresh());

        $this->assertSame(['Coach invited', 'Coach leads', 'Draft inviting the coach', 'Not the coach'], $this->listed());
        $this->getJson('/api/v1/calendar/options')->assertOk()->assertJsonPath('data.own_sessions_only', false);
        $other = $this->getJson("/api/v1/calendar/sessions/{$ids['other']}")->assertOk()->json('data');
        $this->assertNotEmpty($other['participants']);
        $this->assertTrue($other['register_visible']);
        $this->getJson("/api/v1/calendar/sessions/{$ids['other']}/attendance")->assertOk();
        $this->getJson('/api/v1/calendar/reports/attendance?from=2027-01-01&to=2027-01-31')->assertOk();
        $this->get('/api/v1/calendar/reports/attendance/export?from=2027-01-01&to=2027-01-31')->assertOk();

        // The other team roles are not touched: an Editor sees everything
        $this->as($this->member('editor'));
        $this->assertCount(4, $this->listed());
        $this->getJson('/api/v1/calendar/options')->assertOk()->assertJsonPath('data.own_sessions_only', false);
    }
}
