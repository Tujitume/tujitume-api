<?php

namespace Tests\Feature\Calendar;

use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionAttendee;
use App\Models\Communication\Notifications;
use Illuminate\Support\Facades\Mail;

/**
 * Sessions on the organization's calendar (PHASE4_DESIGN.md): the module switch, permissions (Q-16), tenant isolation,
 * validation and each rule, conflicts with override, the life cycle with its notices, calendar files, the audit trail.
 */
class SessionApiTest extends CalendarTestCase
{
    public function test_guests_get_401_and_the_routes_answer_404_while_the_module_or_engine_is_off(): void
    {
        $this->getJson('/api/v1/calendar/sessions')->assertUnauthorized();
        $this->getJson('/api/v1/my/calendar/sessions')->assertUnauthorized();

        $this->moduleOff('calendar');
        $this->as($this->orgUser)->getJson('/api/v1/calendar/sessions')->assertNotFound()->assertJsonPath('errors.code', 'module_off');
        $this->as($this->applicantUser)->getJson('/api/v1/my/calendar/sessions')->assertNotFound();

        $this->moduleOn('calendar');
        $this->engineOff();
        $this->as($this->orgUser)->getJson('/api/v1/calendar/sessions')->assertNotFound();
    }

    public function test_the_owner_creates_a_session_and_reads_it_back_with_its_times_in_utc_and_in_its_own_zone(): void
    {
        $this->as($this->orgUser);
        $response = $this->postJson('/api/v1/calendar/sessions', $this->body([
            'instructions' => 'Bring your last three months of sales records.',
            'capacity' => 30,
            'reminders' => [60, 1440],
            'materials' => [
                ['phase' => 'before', 'kind' => 'link', 'title' => 'Cash flow basics', 'url' => 'https://example.com/cashflow'],
            ],
        ]))->assertCreated()
            ->assertJsonPath('data.title', 'Financial literacy workshop')
            ->assertJsonPath('data.status.value', 'draft')
            ->assertJsonPath('data.starts_at', '2027-01-11T06:00:00+00:00')
            ->assertJsonPath('data.ends_at', '2027-01-11T08:00:00+00:00')
            ->assertJsonPath('data.local_start', '2027-01-11T09:00')
            ->assertJsonPath('data.timezone', 'Africa/Nairobi')
            ->assertJsonPath('data.venue.name', 'iHub Nairobi')
            ->assertJsonPath('data.virtual', null)
            ->assertJsonPath('data.capacity', 30)
            ->assertJsonPath('data.reminders', [1440, 60])
            ->assertJsonPath('data.materials.0.title', 'Cash flow basics')
            ->assertJsonPath('data.program.id', $this->program->id)
            ->assertJsonPath('data.counts.invited', 0);
        $id = $response->json('data.id');
        $this->assertArrayNotHasKey('checkin_nonce', $response->json('data'));

        $log = $this->auditRow('session_created');
        $this->assertSame('calendar_session', $log->subject_type);
        $this->assertSame((int) $id, (int) $log->subject_id);
        $this->assertSame(['old' => null, 'new' => 'Financial literacy workshop'], $log->changes['title']);
        $this->assertSame(['old' => null, 'new' => 'draft'], $log->changes['status']);
        $this->assertArrayNotHasKey('checkin_nonce', $log->changes);

        $this->getJson('/api/v1/calendar/sessions?from=2027-01-10&to=2027-01-12')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $id);
        $this->getJson('/api/v1/calendar/sessions?from=2027-02-01&to=2027-02-28')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson('/api/v1/calendar/sessions?program_id='.$this->program->id)->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson('/api/v1/calendar/sessions?search=literacy')->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson('/api/v1/calendar/upcoming')->assertOk()->assertJsonPath('data.drafts', 1);
        $this->getJson('/api/v1/calendar/options')->assertOk()->assertJsonPath('data.integrations.google_sync', false)
            ->assertJsonCount(14, 'data.round_activity_types');
    }

    public function test_validation_and_place_rules(): void
    {
        $this->as($this->orgUser);
        $this->postJson('/api/v1/calendar/sessions', [])->assertUnprocessable()->assertJsonValidationErrors(['title', 'activity_type', 'date', 'start_time', 'duration_minutes', 'timezone', 'format']);
        $this->postJson('/api/v1/calendar/sessions', $this->body(['activity_type' => 'application_form']))->assertUnprocessable()->assertJsonValidationErrors(['activity_type']);
        $this->postJson('/api/v1/calendar/sessions', $this->body(['date' => '2027-01-03']))->assertUnprocessable()->assertJsonPath('errors.code', 'invalid')
            ->assertJsonPath('errors.date.0', 'The session must start in the future.');
        $this->postJson('/api/v1/calendar/sessions', $this->body(['venue_name' => null, 'venue_address' => null]))->assertUnprocessable()->assertJsonPath('errors.venue_name.0', 'Enter the venue for a physical or hybrid session.');
        $this->postJson('/api/v1/calendar/sessions', $this->body(['format' => 'virtual']))->assertUnprocessable()->assertJsonPath('errors.virtual_url.0', 'Enter the meeting link for a virtual or hybrid session.');
        $this->postJson('/api/v1/calendar/sessions', $this->body(['format' => 'virtual', 'virtual_url' => 'http://meet.example.com/x']))->assertUnprocessable()->assertJsonValidationErrors(['virtual_url']);
        $this->postJson('/api/v1/calendar/sessions', $this->body(['timezone' => 'Mars/Olympus']))->assertUnprocessable()->assertJsonValidationErrors(['timezone']);
        $this->postJson('/api/v1/calendar/sessions', $this->body(['duration_minutes' => 2]))->assertUnprocessable()->assertJsonValidationErrors(['duration_minutes']);
        $this->postJson('/api/v1/calendar/sessions', $this->body(['facilitator_user_id' => $this->applicantUser->id]))->assertUnprocessable()->assertJsonValidationErrors(['facilitator_user_id']);
        $this->postJson('/api/v1/calendar/sessions', $this->body(['materials' => [['phase' => 'before', 'kind' => 'library_item', 'id' => 99]]]))->assertUnprocessable()->assertJsonPath('errors.code', 'not_available');
        $this->postJson('/api/v1/calendar/sessions', $this->body(['feedback_survey_id' => 5]))->assertUnprocessable()->assertJsonPath('errors.code', 'not_available');

        // A hybrid session with both a venue and an https link is fine
        $this->postJson('/api/v1/calendar/sessions', $this->body(['format' => 'hybrid', 'virtual_url' => 'https://meet.example.com/abc']))->assertCreated()
            ->assertJsonPath('data.virtual.url', 'https://meet.example.com/abc')->assertJsonPath('data.venue.name', 'iHub Nairobi');
    }

    public function test_other_organizations_records_are_not_found(): void
    {
        $session = $this->createSession();
        [$otherOwner, $otherOrg, $otherProgram] = $this->otherOrganization();
        $this->moduleOn('calendar', $otherOrg);

        $this->as($otherOwner)->getJson("/api/v1/calendar/sessions/{$session->id}")->assertNotFound()->assertJsonPath('errors.code', 'not_found');
        $this->patchJson("/api/v1/calendar/sessions/{$session->id}", ['title' => 'Mine'])->assertNotFound();
        $this->deleteJson("/api/v1/calendar/sessions/{$session->id}")->assertNotFound();
        $this->getJson('/api/v1/calendar/sessions')->assertOk()->assertJsonCount(0, 'data.items');
        // Their program cannot be used here, ours not there
        $this->as($this->orgUser)->postJson('/api/v1/calendar/sessions', $this->body(['program_id' => $otherProgram->id]))->assertUnprocessable()->assertJsonValidationErrors(['program_id']);
        $this->assertSame('Financial literacy workshop', $session->fresh()->title);
    }

    public function test_system_roles_follow_q16_and_a_program_role_sees_only_its_program(): void
    {
        $session = $this->createSession();
        $viewer = $this->member('viewer');
        $editor = $this->member('editor');

        $this->as($viewer)->getJson("/api/v1/calendar/sessions/{$session->id}")->assertOk();
        $this->postJson('/api/v1/calendar/sessions', $this->body())->assertForbidden();
        $this->patchJson("/api/v1/calendar/sessions/{$session->id}", ['title' => 'x'])->assertForbidden();

        $this->as($editor)->postJson('/api/v1/calendar/sessions', $this->body(['title' => 'Editor session', 'date' => '2027-01-20']))->assertCreated();
        $this->patchJson("/api/v1/calendar/sessions/{$session->id}", ['title' => 'Renamed'])->assertOk()->assertJsonPath('data.title', 'Renamed');
        // Editors do not delete (Q-16)
        $this->deleteJson("/api/v1/calendar/sessions/{$session->id}")->assertForbidden();

        $second = $this->secondProgram();
        $other = $this->createSession(['title' => 'Second program session', 'program_id' => $second->id, 'date' => '2027-01-21']);
        $role2 = $this->customRole(['calendar.view' => 'assignment', 'calendar.edit' => 'assignment', 'calendar.create' => 'assignment'], 'Program Manager');
        $scoped = $this->member('internal_reviewer');
        $this->give($scoped, $role2, 'programs', [(int) $second->id]);
        // A Business Coach holds calendar.view for the organization from today's events (G3-4.2), so revoke it for this check
        $coachRole = $this->systemRole('business_coach');
        $coachRole->permissions()->whereIn('permission', ['calendar.view', 'calendar.export'])->delete();
        \App\Modules\Access\AccessEngine::forgetMemo();
        \Illuminate\Support\Facades\Cache::flush();

        $this->as($scoped)->getJson('/api/v1/calendar/sessions?from=2027-01-01&to=2027-01-31')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $other->id);
        $this->getJson("/api/v1/calendar/sessions/{$session->id}")->assertForbidden();
        $this->patchJson("/api/v1/calendar/sessions/{$other->id}", ['title' => 'Scoped rename'])->assertOk();
        $this->postJson('/api/v1/calendar/sessions', $this->body(['date' => '2027-01-25']))->assertForbidden();
        $this->postJson('/api/v1/calendar/sessions', $this->body(['program_id' => $second->id, 'date' => '2027-01-25']))->assertCreated();
    }

    public function test_conflicts_warn_and_an_override_needs_a_reason_that_is_audited(): void
    {
        $facilitator = $this->member('editor');
        $first = $this->createSession(['facilitator_user_id' => $facilitator->id]);

        $this->as($this->orgUser);
        $clash = $this->body(['title' => 'Clashing session', 'start_time' => '10:00', 'facilitator_user_id' => $facilitator->id]);
        $refused = $this->postJson('/api/v1/calendar/sessions', $clash)->assertStatus(409)->assertJsonPath('errors.code', 'conflicts');
        $types = collect($refused->json('errors.conflicts'))->pluck('type')->sort()->values()->all();
        $this->assertSame(['facilitator', 'venue'], $types);
        $this->assertSame($first->id, $refused->json('errors.conflicts.0.session_id'));

        // The editor's preview says the same, without saving
        $this->postJson('/api/v1/calendar/sessions/conflicts', ['date' => '2027-01-11', 'start_time' => '10:00', 'duration_minutes' => 60, 'timezone' => 'Africa/Nairobi',
            'venue_name' => ' ihub  nairobi ', 'format' => 'physical'])->assertOk()->assertJsonPath('data.conflicts.0.type', 'venue');
        $this->postJson('/api/v1/calendar/sessions/conflicts', ['date' => '2027-01-11', 'start_time' => '11:00', 'duration_minutes' => 60, 'timezone' => 'Africa/Nairobi',
            'venue_name' => 'iHub Nairobi'])->assertOk()->assertJsonCount(0, 'data.conflicts');

        $this->postJson('/api/v1/calendar/sessions', $clash + ['override_conflicts' => true])->assertUnprocessable()->assertJsonValidationErrors(['override_reason']);
        $id = $this->postJson('/api/v1/calendar/sessions', $clash + ['override_conflicts' => true, 'override_reason' => 'Two rooms at iHub'])->assertCreated()->json('data.id');
        $log = $this->auditRow('conflict_overridden');
        $this->assertSame((int) $id, (int) $log->subject_id);
        $this->assertSame('Two rooms at iHub', $log->changes['reason']['new']);
        $this->assertContains('venue:'.$first->id, $log->changes['conflicts']['new']);

        // A cohort clash
        $cohort = $this->cohort([$this->applicant()]);
        $this->postJson('/api/v1/calendar/sessions', $this->body(['title' => 'C1', 'date' => '2027-01-15', 'venue_name' => 'Room 1', 'participants' => [['type' => 'cohort', 'id' => $cohort->id]]]))->assertCreated();
        $this->postJson('/api/v1/calendar/sessions', $this->body(['title' => 'C2', 'date' => '2027-01-15', 'venue_name' => 'Room 2', 'participants' => [['type' => 'cohort', 'id' => $cohort->id]]]))
            ->assertStatus(409)->assertJsonPath('errors.conflicts.0.type', 'cohort')->assertJsonPath('errors.conflicts.0.cohort_ids', [$cohort->id]);
    }

    public function test_publish_sends_invitations_with_a_calendar_file_and_in_app_notices(): void
    {
        $provider = $this->provider();
        $session = $this->createSession(['facilitator_user_id' => $provider->id, 'participants' => [
            ['type' => 'user', 'id' => $this->applicantUser->id],
            ['type' => 'guest', 'name' => 'Wanjiru Guest', 'email' => 'wanjiru@example.com'],
        ]]);
        $this->assertSame('provider', $session->facilitator_kind);
        $this->assertSame(0, $this->sentMails()->count(), 'a draft tells nobody');

        $this->viewerCannotPublish($session);
        $this->as($this->orgUser)->postJson("/api/v1/calendar/sessions/{$session->id}/publish")->assertOk()->assertJsonPath('data.status.value', 'scheduled');
        $this->postJson("/api/v1/calendar/sessions/{$session->id}/publish")->assertUnprocessable()->assertJsonPath('errors.code', 'invalid_status');

        $applicantMail = $this->mailsTo($this->applicantUser->email)->first();
        $this->assertNotNull($applicantMail);
        $this->assertSame('Invitation: Financial literacy workshop', $applicantMail->getSubject());
        $ics = $this->icsOf($applicantMail);
        $this->assertStringContainsString('METHOD:REQUEST', $ics);
        $this->assertStringContainsString('SEQUENCE:0', $ics);
        $this->assertStringContainsString('DTSTART:20270111T060000Z', $ics);
        $this->assertStringContainsString('UID:'.$session->uid, $ics);

        $guestMail = $this->mailsTo('wanjiru@example.com')->first();
        $this->assertNotNull($guestMail);
        $this->assertStringContainsString('/calendar/check-in/g', (string) $guestMail->getHtmlBody(), 'a guest gets a personal check-in link');
        $this->assertSame('You are facilitating: Financial literacy workshop', $this->mailsTo($provider->email)->first()->getSubject());

        $this->assertTrue(Notifications::where('receiver_id', $this->applicantUser->id)->where('link', 'dashboard.entrepreneur.mySessions')->exists());
        $this->assertTrue(Notifications::where('receiver_id', $provider->id)->where('link', 'dashboard.serviceProvider.mySessions')->exists());
        $this->assertSame(['old' => 'draft', 'new' => 'scheduled'], $this->auditRow('session_published')->changes['status']);
    }

    private function viewerCannotPublish(CalendarSession $session): void
    {
        $this->as($this->member('viewer'))->postJson("/api/v1/calendar/sessions/{$session->id}/publish")->assertForbidden();
    }

    public function test_changes_to_a_published_session_raise_the_sequence_and_tell_everyone(): void
    {
        $session = $this->publishedSession();
        Mail::getSymfonyTransport()->flush();

        // Time changes of a published session go through reschedule
        $this->as($this->orgUser)->patchJson("/api/v1/calendar/sessions/{$session->id}", ['start_time' => '11:00'])->assertUnprocessable()->assertJsonPath('errors.code', 'use_reschedule');

        $this->patchJson("/api/v1/calendar/sessions/{$session->id}", ['venue_name' => 'Nailab', 'capacity' => 40])->assertOk()->assertJsonPath('data.sequence', 1);
        $ics = $this->icsOf($this->mailsTo($this->applicantUser->email)->first());
        $this->assertStringContainsString('SEQUENCE:1', $ics);
        $this->assertStringContainsString('LOCATION:Nailab\, Senteu Plaza\, Ngong Road', $ics);
        $this->assertSame(['old' => 'iHub Nairobi', 'new' => 'Nailab'], $this->auditRow('session_updated')->changes['venue_name']);

        Mail::getSymfonyTransport()->flush();
        $this->patchJson("/api/v1/calendar/sessions/{$session->id}", ['capacity' => 50])->assertOk()->assertJsonPath('data.sequence', 1);
        $this->assertSame(0, $this->sentMails()->count(), 'capacity is not news for the invitees');

        $this->postJson("/api/v1/calendar/sessions/{$session->id}/reschedule", ['date' => '2027-01-12', 'start_time' => '14:00', 'reason' => 'Venue booked'])
            ->assertOk()->assertJsonPath('data.starts_at', '2027-01-12T11:00:00+00:00')->assertJsonPath('data.sequence', 2);
        $mail = $this->mailsTo($this->applicantUser->email)->last();
        $this->assertSame('Rescheduled: Financial literacy workshop', $mail->getSubject());
        $this->assertStringContainsString('SEQUENCE:2', $this->icsOf($mail));
        $log = $this->auditRow('session_rescheduled');
        $this->assertSame('2027-01-11T06:00:00+00:00', $log->changes['starts_at']['old']);
        $this->assertSame('2027-01-12T11:00:00+00:00', $log->changes['starts_at']['new']);
        $this->assertSame('Venue booked', $log->changes['reason']['new']);
        $this->assertTrue(Notifications::where('receiver_id', $this->applicantUser->id)->where('text', 'like', '%has moved to%')->exists());

        Mail::getSymfonyTransport()->flush();
        $this->postJson("/api/v1/calendar/sessions/{$session->id}/cancel", [])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->postJson("/api/v1/calendar/sessions/{$session->id}/cancel", ['reason' => 'Trainer unwell'])->assertOk()->assertJsonPath('data.status.value', 'cancelled');
        $cancel = $this->mailsTo('wanjiru@example.com')->first();
        $this->assertSame('Cancelled: Financial literacy workshop', $cancel->getSubject());
        $ics = $this->icsOf($cancel);
        $this->assertStringContainsString('METHOD:CANCEL', $ics);
        $this->assertStringContainsString('STATUS:CANCELLED', $ics);
        $this->assertStringContainsString('SEQUENCE:3', $ics);
        $this->assertSame(['old' => 'scheduled', 'new' => 'cancelled'], $this->auditRow('session_cancelled')->changes['status']);

        $this->patchJson("/api/v1/calendar/sessions/{$session->id}", ['title' => 'Back'])->assertUnprocessable()->assertJsonPath('errors.code', 'session_closed');
    }

    public function test_participants_added_and_removed_later_are_told_and_the_facilitator_change_too(): void
    {
        $session = $this->publishedSession();
        $newcomer = $this->applicant();
        \App\Models\Programs\ProgramApplication::factory()->create(['program_id' => $this->program->id, 'user_id' => $newcomer->id, 'program_owner_id' => $this->orgUser->id]);
        Mail::getSymfonyTransport()->flush();

        $this->as($this->orgUser)->putJson("/api/v1/calendar/sessions/{$session->id}/participants", ['participants' => [
            ['type' => 'user', 'id' => $newcomer->id],
            ['type' => 'guest', 'name' => 'Wanjiru Guest', 'email' => 'wanjiru@example.com'],
        ]])->assertOk()->assertJsonPath('data.counts.invited', 2);
        $this->assertSame('Invitation: Financial literacy workshop', $this->mailsTo($newcomer->email)->first()->getSubject());
        $removed = $this->mailsTo($this->applicantUser->email)->first();
        $this->assertSame('No longer invited: Financial literacy workshop', $removed->getSubject());
        $this->assertStringContainsString('METHOD:CANCEL', $this->icsOf($removed));
        $this->assertCount(0, $this->mailsTo('wanjiru@example.com'), 'unchanged invitees are not told');
        $this->assertSame(['old' => 2, 'new' => 2], $this->auditRow('participants_changed')->changes['attendees']);

        $facilitator = $this->member('editor');
        $this->patchJson("/api/v1/calendar/sessions/{$session->id}", ['facilitator_user_id' => $facilitator->id])->assertOk()->assertJsonPath('data.facilitator.kind', 'team');
        $this->assertSame('You are facilitating: Financial literacy workshop', $this->mailsTo($facilitator->email)->first()->getSubject());
        $this->assertTrue(Notifications::where('receiver_id', $facilitator->id)->where('link', 'dashboard.programOrg.mySessions')->exists());

        // A viewer cannot change who is invited (calendar.assign)
        $this->as($this->member('viewer'))->putJson("/api/v1/calendar/sessions/{$session->id}/participants", ['participants' => []])->assertForbidden();
    }

    public function test_capacity_is_a_hard_limit_on_the_invited_people(): void
    {
        $this->as($this->orgUser);
        $this->postJson('/api/v1/calendar/sessions', $this->body(['capacity' => 1, 'participants' => [
            ['type' => 'user', 'id' => $this->applicantUser->id],
            ['type' => 'guest', 'name' => 'Guest', 'email' => 'g@example.com'],
        ]]))->assertUnprocessable()->assertJsonPath('errors.code', 'over_capacity')->assertJsonPath('errors.capacity', 1);
        $this->assertSame(0, CalendarSession::count());

        $session = $this->createSession(['capacity' => 2, 'participants' => [['type' => 'user', 'id' => $this->applicantUser->id], ['type' => 'guest', 'name' => 'Guest', 'email' => 'g@example.com']]]);
        $this->patchJson("/api/v1/calendar/sessions/{$session->id}", ['capacity' => 1])->assertUnprocessable()->assertJsonPath('errors.code', 'over_capacity');
        $this->assertSame(2, $session->fresh()->capacity);
    }

    public function test_choices_are_checked_inside_the_organization(): void
    {
        [$otherOwner, $otherOrg, $otherProgram] = $this->otherOrganization();
        $foreignApplication = \App\Models\Programs\ProgramApplication::factory()->create(['program_id' => $otherProgram->id, 'user_id' => $this->applicant()->id, 'program_owner_id' => $otherOwner->id]);
        $stranger = $this->applicant();

        $this->as($this->orgUser);
        $this->postJson('/api/v1/calendar/sessions', $this->body(['participants' => [['type' => 'application', 'id' => $foreignApplication->id]]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['participants.0.id']);
        $this->postJson('/api/v1/calendar/sessions', $this->body(['participants' => [['type' => 'user', 'id' => $stranger->id]]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['participants.0.id']);
        $this->postJson('/api/v1/calendar/sessions', $this->body(['participants' => [['type' => 'cohort', 'id' => 999]]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['participants.0.id']);
        $this->postJson('/api/v1/calendar/sessions', $this->body(['participants' => [['type' => 'guest', 'name' => 'X', 'email' => 'not-an-email']]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['participants.0.email']);

        // A round's current applicants, an application and a cohort resolve to one row per person
        $member = $this->applicant();
        $cohort = $this->cohort([$member, $this->applicantUser]);
        $session = $this->createSession(['participants' => [
            ['type' => 'round', 'id' => $this->round->id],
            ['type' => 'application', 'id' => $this->application->id],
            ['type' => 'cohort', 'id' => $cohort->id],
        ]]);
        $people = SessionAttendee::where('session_id', $session->id)->get();
        $this->assertCount(2, $people);
        $this->assertEqualsCanonicalizing([$member->id, $this->applicantUser->id], $people->pluck('user_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_delete_only_a_draft_or_cancelled_session_and_the_calendar_file_downloads(): void
    {
        $draft = $this->createSession();
        $published = $this->publishedSession(['title' => 'Kept', 'date' => '2027-01-20']);

        $ics = $this->as($this->orgUser)->get("/api/v1/calendar/sessions/{$published->id}/ics")->assertOk();
        $this->assertStringContainsString('text/calendar', $ics->headers->get('Content-Type'));
        $this->assertStringContainsString('SUMMARY:Kept', $ics->getContent());

        $this->deleteJson("/api/v1/calendar/sessions/{$published->id}")->assertUnprocessable()->assertJsonPath('errors.code', 'invalid_status');
        $this->deleteJson("/api/v1/calendar/sessions/{$draft->id}")->assertOk();
        $this->assertSoftDeleted('calendar_sessions', ['id' => $draft->id]);
        $this->assertSame(['old' => 'draft', 'new' => 'deleted'], $this->auditRow('session_deleted')->changes['status']);
        $this->getJson("/api/v1/calendar/sessions/{$draft->id}")->assertNotFound();
    }

    public function test_facilitators_list_the_team_and_linked_providers(): void
    {
        $editor = $this->member('editor');
        $provider = $this->provider();
        $items = collect($this->as($this->orgUser)->getJson('/api/v1/calendar/facilitators')->assertOk()->json('data.items'));
        $this->assertSame('team', $items->firstWhere('id', $editor->id)['kind']);
        $this->assertSame('provider', $items->firstWhere('id', $provider->id)['kind']);
        $this->assertNull($items->firstWhere('id', $this->applicantUser->id));
    }
}
