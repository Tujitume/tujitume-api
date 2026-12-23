<?php

namespace Tests\Feature\Programs\Monitoring;

use App\Models\Auth\User;
use App\Models\Auth\UserSetting;
use App\Models\Communication\Meeting;
use App\Models\Communication\Notifications;
use App\Models\Organizations\OrganizationAuditLog;
use App\Models\Programs\Monitoring\MESiteVisit;
use App\Models\ReviewerOrder;
use App\Modules\Meetings\Services\MeetingService;
use App\Modules\Meetings\Support\MeetingsModule;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Access\AccessTestCase;

/**
 * Online site visits (Phase 10D): a visit with a time books a meeting linked to it (officer hosts, the applicant is
 * invited, accepted), online with the officer's link or in person at the visit's location; moving or cancelling the
 * visit (new owner routes), or the officer declining, keeps the meeting in step; the officer sets the link; online
 * reports skip the GPS. All behind the meetings module of the program's organization. Time is fixed at Monday
 * 2027-01-04 08:00 UTC (11:00 in Nairobi).
 */
class SiteVisitMeetingsTest extends AccessTestCase
{
    private const BASE = '/api/v1/programs/monitoring';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-01-04 08:00:00', 'UTC'));
        MeetingsModule::forget();
        $this->moduleOn('meetings');
        UserSetting::query()->updateOrCreate(['user_id' => $this->orgUser->id], ['timezone' => 'Africa/Nairobi']);
    }

    private function checkpoint(bool $send = true, bool $notifyApplicant = true): int
    {
        return (int) $this->as($this->orgUser)->postJson(self::BASE."/applications/{$this->application->id}/checkpoints", [
            'checkpoint_name' => 'Farm visit', 'type' => 'monitoring', 'respondent' => 'site_visit_officer', 'send' => $send,
            'require_site_visit' => true, 'should_notify_applicant' => $notifyApplicant,
        ])->assertStatus(201)->json('data.id');
    }

    private function assign(int $checkpointId, array $extra = [], ?User $as = null)
    {
        return $this->as($as ?? $this->orgUser)->postJson(self::BASE."/checkpoints/$checkpointId/site-visit/assign", $extra + [
            'reviewer_id' => $this->reviewerUser->id, 'start_date' => '2027-01-12', 'assign_type' => 'internal',
        ]);
    }

    private function onlineVisit(array $extra = [], bool $send = true): MESiteVisit
    {
        $checkpoint = $this->checkpoint($send);
        $this->assign($checkpoint, $extra + [
            'visit_type' => 'online', 'start_time' => '10:00', 'timezone' => 'Africa/Nairobi', 'duration_minutes' => 90,
            'meeting_link' => 'https://meet.example.com/farm-visit',
        ])->assertStatus(201);

        return MESiteVisit::where('checkpoint_id', $checkpoint)->firstOrFail();
    }

    private function meetingsOf(MESiteVisit $visit)
    {
        return Meeting::where('linkable_type', 'site_visit')->where('linkable_id', $visit->id)->orderBy('id')->get();
    }

    private function mailsTo(string $email)
    {
        return collect(Mail::getSymfonyTransport()->messages())->map(fn ($m) => $m->getOriginalMessage())
            ->filter(fn ($m) => $m->getTo()[0]->getAddress() === $email)->values();
    }

    private function noticesTo(User $user)
    {
        return Notifications::where('receiver_id', $user->id)->orderBy('id')->pluck('text');
    }

    public function test_an_online_visit_books_a_linked_meeting_the_applicant_hears_of_with_the_link(): void
    {
        $visit = $this->onlineVisit();

        $this->assertSame('online', $visit->visit_type);
        $this->assertSame('10:00', $visit->start_time);
        $this->assertSame(90, (int) $visit->duration_minutes);
        $rows = $this->meetingsOf($visit);
        $this->assertCount(1, $rows);
        $meeting = $rows->first();
        $this->assertSame($visit->meeting_group_key, $meeting->group_key);
        $this->assertSame($this->reviewerUser->id, (int) $meeting->host_id);
        $this->assertSame($this->applicantUser->id, (int) $meeting->client_id);
        $this->assertSame('accepted', $meeting->status);
        $this->assertSame('online', $meeting->place_type);
        $this->assertSame('https://meet.example.com/farm-visit', $meeting->link);
        $this->assertSame(90, (int) $meeting->duration_minutes);
        $this->assertSame('2027-01-12 07:00:00', (string) $meeting->getRawOriginal('starts_at'));
        $this->assertSame((int) $this->organization->id, (int) $meeting->organization_id);
        $this->assertSame((int) $this->program->id, (int) $meeting->program_id);
        $this->assertSame((int) $this->application->id, (int) $meeting->application_id);
        $this->assertSame($this->orgUser->id, (int) $meeting->booked_by);

        // In both people's Meetings
        $this->as($this->applicantUser)->getJson('/api/v1/meetings')->assertOk()->assertSee('Site visit: Farm visit');
        $this->as($this->reviewerUser)->getJson('/api/v1/meetings')->assertOk()->assertSee('Site visit: Farm visit');

        // The applicant's email gives the date, time, time zone and the link (the first one came with the checkpoint)
        $mail = $this->mailsTo($this->applicantUser->email)->filter(fn ($m) => $m->getSubject() === 'A Site Visit Is Planned')->last();
        $this->assertNotNull($mail);
        $html = $mail->getHtmlBody();
        $this->assertStringContainsString('Tuesday, 12 January 2027', $html);
        $this->assertStringContainsString('10:00', $html);
        $this->assertStringContainsString('Africa/Nairobi', $html);
        $this->assertStringContainsString('https://meet.example.com/farm-visit', $html);
        $this->assertStringContainsString('1 hour 30 minutes', $html);
        $this->assertStringContainsString('Site Visit Planned', (string) $this->noticesTo($this->applicantUser)->last());

        // The visit shows its type, time and meeting to the officer and the applicant
        foreach ([$this->reviewerUser, $this->applicantUser, $this->orgUser] as $viewer) {
            $data = $this->as($viewer)->getJson(self::BASE."/site-visits/{$visit->id}")->assertOk()->json('data');
            $this->assertTrue($data['meetings_enabled']);
            $this->assertSame('online', $data['visit_type']);
            $this->assertSame('10:00', $data['start_time']);
            $this->assertSame('Africa/Nairobi', $data['timezone']);
            $this->assertSame('https://meet.example.com/farm-visit', $data['meeting_link']);
            $this->assertSame($meeting->id, $data['meeting']['id']);
            $this->assertSame('accepted', $data['meeting']['status']);
            $this->assertTrue($data['meeting_rules']['can_change']);
            $this->assertTrue($data['meeting_rules']['can_set_link']);
        }

        // The record lists its meetings for the people who may see the visit
        $this->as($this->applicantUser)->getJson("/api/v1/meetings/linked/site_visit/{$visit->id}")->assertOk();
        $stranger = User::factory()->create(['user_type_id' => 1]);
        $this->assertFalse(app(\App\Modules\Meetings\Linkables\SiteVisitLinkable::class)->canView($stranger, $visit->id));
    }

    public function test_an_in_person_visit_meets_at_the_visit_location(): void
    {
        $checkpoint = $this->checkpoint();
        $this->assign($checkpoint, [
            'visit_type' => 'in_person', 'start_time' => '14:30', 'location' => 'Plot 12, Ngong Road, Nairobi',
            'gps_lat' => -1.3, 'gps_lng' => 36.8, 'meeting_link' => 'https://ignored.example.com',
        ])->assertStatus(201);
        $visit = MESiteVisit::where('checkpoint_id', $checkpoint)->firstOrFail();

        $this->assertSame('in_person', $visit->visit_type);
        $this->assertNull($visit->meeting_link);
        $this->assertSame(60, (int) $visit->duration_minutes);
        $this->assertSame('Africa/Nairobi', $visit->timezone); // the owner's own time zone
        $meeting = $this->meetingsOf($visit)->first();
        $this->assertSame('in_person', $meeting->place_type);
        $this->assertSame('Plot 12, Ngong Road, Nairobi', $meeting->location_address);
        $this->assertSame('', (string) $meeting->link);

        $html = $this->mailsTo($this->applicantUser->email)->filter(fn ($m) => $m->getSubject() === 'A Site Visit Is Planned')->last()->getHtmlBody();
        $this->assertStringContainsString('Plot 12, Ngong Road, Nairobi', $html);
        $this->assertStringContainsString('14:30', $html);
        $this->assertStringNotContainsString('ignored.example.com', $html);
    }

    public function test_nothing_is_booked_before_the_checkpoint_is_sent_and_the_meeting_comes_with_the_send(): void
    {
        $visit = $this->onlineVisit([], false);

        $this->assertNull($visit->meeting_group_key);
        $this->assertCount(0, $this->meetingsOf($visit));
        $this->assertCount(0, $this->noticesTo($this->applicantUser));
        $this->assertCount(0, $this->noticesTo($this->reviewerUser));

        $this->as($this->orgUser)->postJson(self::BASE."/checkpoints/{$visit->checkpoint_id}/send")->assertOk();

        $this->assertCount(1, $this->meetingsOf($visit));
        $this->assertNotNull($visit->fresh()->meeting_group_key);
        $planned = $this->mailsTo($this->applicantUser->email)->filter(fn ($m) => $m->getSubject() === 'A Site Visit Is Planned');
        $this->assertCount(1, $planned);
        $this->assertStringContainsString('https://meet.example.com/farm-visit', $planned->first()->getHtmlBody());
        $this->assertStringContainsString('on Tuesday, 12 January 2027 at 10:00 (Africa/Nairobi)', (string) $this->noticesTo($this->applicantUser)->last());
        $this->assertCount(1, $this->noticesTo($this->reviewerUser)); // the assignment notice
    }

    public function test_an_unannounced_in_person_visit_gets_no_meeting_but_an_online_one_always_invites_the_applicant(): void
    {
        $quiet = $this->checkpoint(true, false);
        $this->assign($quiet, ['visit_type' => 'in_person', 'start_time' => '09:00', 'location' => 'Kisumu'])->assertStatus(201);
        $visit = MESiteVisit::where('checkpoint_id', $quiet)->firstOrFail();
        $this->assertCount(0, $this->meetingsOf($visit));
        $this->assertCount(0, $this->noticesTo($this->applicantUser));

        $online = $this->checkpoint(true, false);
        $this->assign($online, ['visit_type' => 'online', 'start_time' => '15:00'])->assertStatus(201);
        $visit = MESiteVisit::where('checkpoint_id', $online)->firstOrFail();
        $this->assertCount(1, $this->meetingsOf($visit));
        $this->assertSame('', (string) $this->meetingsOf($visit)->first()->link); // "link coming"
        $html = $this->mailsTo($this->applicantUser->email)->last()->getHtmlBody();
        $this->assertStringContainsString('The officer will add the link soon', $html);
    }

    public function test_online_needs_a_time_and_lengths_are_checked(): void
    {
        $checkpoint = $this->checkpoint();
        $this->assign($checkpoint, ['visit_type' => 'online'])->assertStatus(422);
        $this->assign($checkpoint, ['visit_type' => 'online', 'start_time' => '10:00', 'duration_minutes' => 45])->assertStatus(422);
        $this->assign($checkpoint, ['visit_type' => 'boat', 'start_time' => '10:00'])->assertStatus(422);
        $this->assign($checkpoint, ['visit_type' => 'online', 'start_time' => '10:00', 'meeting_link' => 'not a link'])->assertStatus(422);
        $this->assertSame(0, MESiteVisit::where('checkpoint_id', $checkpoint)->count());
    }

    public function test_a_clash_or_a_past_time_refuses_the_assignment_and_saves_nothing(): void
    {
        app(MeetingService::class)->book([
            'host' => $this->reviewerUser, 'invitees' => [User::factory()->create()], 'booked_by' => $this->reviewerUser,
            'date' => '2027-01-12', 'time' => '10:30', 'timezone' => 'Africa/Nairobi', 'duration_minutes' => 30,
            'title' => 'Another call', 'place_type' => 'online', 'link' => 'https://meet.example.com/other',
        ]);
        $checkpoint = $this->checkpoint();
        $this->assign($checkpoint, ['visit_type' => 'online', 'start_time' => '10:00'])
            ->assertStatus(422)->assertJsonPath('errors.code', 'clash');
        $this->assertSame(0, MESiteVisit::where('checkpoint_id', $checkpoint)->count());
        $this->assertSame(0, ReviewerOrder::where('order_type', 'site_visit')->count());

        $this->assign($checkpoint, ['visit_type' => 'online', 'start_time' => '10:00', 'start_date' => '2027-01-03'])
            ->assertStatus(422)->assertJsonPath('errors.code', 'in_past');
    }

    public function test_with_the_switch_off_assigning_and_showing_are_unchanged(): void
    {
        $this->moduleOff('meetings');
        $checkpoint = $this->checkpoint();
        $response = $this->assign($checkpoint, ['visit_type' => 'online', 'start_time' => '10:00', 'meeting_link' => 'https://meet.example.com/x'])
            ->assertStatus(201);
        $visit = MESiteVisit::where('checkpoint_id', $checkpoint)->firstOrFail();

        $this->assertSame('in_person', $visit->visit_type);
        $this->assertNull($visit->start_time);
        $this->assertNull($visit->meeting_link);
        $this->assertSame(0, Meeting::count());
        $today = ['id', 'inspector', 'start_date', 'location', 'gps_lat', 'gps_lng', 'confirm_location', 'objective', 'kpi_targets',
            'data_collection_fields', 'objectives_assessment', 'observed_actions', 'evidence_found', 'risk_notes',
            'recommendation_notes', 'visit_comments', 'status', 'assign_type', 'email', 'reviewer', 'checkpoint', 'files', 'order'];
        $this->assertSame($today, array_keys($response->json('data')));
        $this->assertSame($today, array_keys($this->as($this->reviewerUser)->getJson(self::BASE."/site-visits/{$visit->id}")->assertOk()->json('data')));

        // Today's applicant email (sent with the checkpoint) has no visit details
        $html = $this->mailsTo($this->applicantUser->email)->first()->getHtmlBody();
        $this->assertStringContainsString('Someone from the program team or a site visit officer will visit.', $html);

        // The new routes are not there
        $this->as($this->orgUser)->patchJson(self::BASE."/site-visits/{$visit->id}/schedule", ['start_date' => '2027-01-13', 'start_time' => '10:00'])->assertNotFound();
        $this->as($this->orgUser)->postJson(self::BASE."/site-visits/{$visit->id}/cancel")->assertNotFound();
        $this->as($this->reviewerUser)->patchJson(self::BASE."/site-visits/{$visit->id}/meeting-link", ['meeting_link' => 'https://meet.example.com/y'])->assertNotFound();

        // Declining still works as today
        $this->as($this->reviewerUser)->postJson(self::BASE."/site-visits/{$visit->id}/decline")->assertOk();
        $this->assertSame('cancelled', $visit->fresh()->status);
    }

    public function test_rescheduling_moves_the_meeting_and_is_audited(): void
    {
        $visit = $this->onlineVisit(['location' => 'Thika']);
        $meeting = $this->meetingsOf($visit)->first();

        $data = $this->as($this->orgUser)->patchJson(self::BASE."/site-visits/{$visit->id}/schedule", [
            'start_date' => '2027-01-14', 'start_time' => '11:30', 'duration_minutes' => 60,
        ])->assertOk()->json('data');

        $this->assertSame('11:30', $data['start_time']);
        $this->assertSame(60, $data['duration_minutes']);
        $moved = $meeting->fresh();
        $this->assertSame('2027-01-14 08:30:00', (string) $moved->getRawOriginal('starts_at'));
        $this->assertSame(60, (int) $moved->duration_minutes);
        $this->assertSame(1, (int) $moved->sequence);
        $this->assertSame('https://meet.example.com/farm-visit', $moved->link);
        $this->assertSame('2027-01-14', Carbon::parse(ReviewerOrder::where('site_visit_id', $visit->id)->value('deadline'))->toDateString());

        // The meeting tells both people (the owner moved it); no second notice from the visit
        $this->assertStringContainsString('Meeting changed', (string) $this->noticesTo($this->applicantUser)->last());
        $this->assertStringContainsString('Meeting changed', (string) $this->noticesTo($this->reviewerUser)->last());
        $this->assertSame(0, Notifications::where('receiver_id', $this->reviewerUser->id)->where('text', 'like', 'Site Visit Moved%')->count());

        $audit = OrganizationAuditLog::where('action', 'site_visit_rescheduled')->firstOrFail();
        $this->assertSame('site_visit', $audit->subject_type);
        $this->assertSame((int) $visit->id, (int) $audit->subject_id);
        $this->assertSame(['old' => '2027-01-12', 'new' => '2027-01-14'], $audit->changes['start_date']);
        $this->assertSame(['old' => '10:00', 'new' => '11:30'], $audit->changes['start_time']);
        $this->assertSame(['old' => 90, 'new' => 60], $audit->changes['duration_minutes']);

        // Online to in person: the meeting moves to the visit's location and drops the link
        $this->as($this->orgUser)->patchJson(self::BASE."/site-visits/{$visit->id}/schedule", [
            'start_date' => '2027-01-14', 'start_time' => '11:30', 'visit_type' => 'in_person',
        ])->assertOk();
        $this->assertSame('in_person', $meeting->fresh()->place_type);
        $this->assertSame('Thika', $meeting->fresh()->location_address);
        $this->assertSame('accepted', $meeting->fresh()->status);
        $this->assertNull($visit->fresh()->meeting_link);
    }

    public function test_a_visit_can_be_moved_after_acceptance_but_not_once_the_report_is_handed_in(): void
    {
        $visit = $this->onlineVisit();
        $this->as($this->reviewerUser)->postJson(self::BASE."/site-visits/{$visit->id}/accept")->assertOk();
        $this->as($this->orgUser)->patchJson(self::BASE."/site-visits/{$visit->id}/schedule", ['start_date' => '2027-01-15', 'start_time' => '10:00'])->assertOk();

        $this->as($this->reviewerUser)->postJson(self::BASE."/site-visits/{$visit->id}/submit", ['visit_comments' => 'Done'])->assertOk();
        $this->as($this->orgUser)->patchJson(self::BASE."/site-visits/{$visit->id}/schedule", ['start_date' => '2027-01-16', 'start_time' => '10:00'])
            ->assertStatus(422)->assertJsonPath('errors.code', 'not_changeable');
        $this->as($this->orgUser)->postJson(self::BASE."/site-visits/{$visit->id}/cancel")
            ->assertStatus(422)->assertJsonPath('errors.code', 'not_changeable');
        $this->as($this->reviewerUser)->patchJson(self::BASE."/site-visits/{$visit->id}/meeting-link", ['meeting_link' => 'https://meet.example.com/late'])
            ->assertStatus(422)->assertJsonPath('errors.code', 'link_not_allowed');
    }

    public function test_cancelling_a_visit_cancels_its_meeting_and_ends_the_assignment(): void
    {
        $visit = $this->onlineVisit();
        $this->as($this->reviewerUser)->postJson(self::BASE."/site-visits/{$visit->id}/accept")->assertOk();

        $this->as($this->orgUser)->postJson(self::BASE."/site-visits/{$visit->id}/cancel", ['reason' => 'The business moved.'])->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancel_reason', 'The business moved.')
            ->assertJsonPath('data.meeting_rules.can_change', false);

        $visit->refresh();
        $this->assertSame('cancelled', $visit->status);
        $this->assertNotNull($visit->cancelled_at);
        $this->assertSame($this->orgUser->id, (int) $visit->cancelled_by);
        $this->assertSame('The business moved.', $visit->cancel_reason);
        $order = ReviewerOrder::where('site_visit_id', $visit->id)->firstOrFail();
        $this->assertSame('rejected', $order->work_status);
        $meeting = $this->meetingsOf($visit)->first();
        $this->assertSame('cancelled', $meeting->status);
        $this->assertSame('The business moved.', $meeting->cancel_reason);

        // The officer hears the visit was cancelled; the applicant hears through the meeting
        $this->assertTrue($this->noticesTo($this->reviewerUser)->contains(fn ($t) => str_starts_with((string) $t, 'Site Visit Cancelled')));
        $this->assertStringContainsString('Meeting cancelled', (string) $this->noticesTo($this->applicantUser)->last());
        $this->assertSame(['old' => 'scheduled', 'new' => 'cancelled'], OrganizationAuditLog::where('action', 'site_visit_cancelled')->firstOrFail()->changes['status']);

        // Cancelled twice: refused; the visit can be planned again and gets a new meeting
        $this->as($this->orgUser)->postJson(self::BASE."/site-visits/{$visit->id}/cancel")->assertStatus(422);
        $this->assign($visit->checkpoint_id, ['visit_type' => 'online', 'start_time' => '12:00'])->assertStatus(201);
        $visit->refresh();
        $this->assertSame('scheduled', $visit->status);
        $this->assertNull($visit->cancelled_at);
        $this->assertSame(2, $this->meetingsOf($visit)->count());
        $this->assertSame('accepted', $this->meetingsOf($visit)->last()->status);
        $this->assertSame('pending', ReviewerOrder::where('site_visit_id', $visit->id)->value('acceptance_status'));
    }

    public function test_the_officer_cannot_answer_a_visit_the_program_cancelled(): void
    {
        $visit = $this->onlineVisit();
        $this->as($this->orgUser)->postJson(self::BASE."/site-visits/{$visit->id}/cancel")->assertOk();

        $this->as($this->reviewerUser)->postJson(self::BASE."/site-visits/{$visit->id}/accept")->assertStatus(422);
        $this->as($this->reviewerUser)->postJson(self::BASE."/site-visits/{$visit->id}/decline")->assertStatus(422);
        $this->as($this->reviewerUser)->postJson(self::BASE."/site-visits/{$visit->id}/propose-fee", ['proposed_fee' => 10])->assertStatus(422);
    }

    public function test_the_officer_declining_cancels_the_meeting(): void
    {
        $visit = $this->onlineVisit();
        $this->as($this->reviewerUser)->postJson(self::BASE."/site-visits/{$visit->id}/decline", ['reason' => 'Away that week'])->assertOk();

        $this->assertSame('cancelled', $visit->fresh()->status);
        $this->assertSame('cancelled', $this->meetingsOf($visit)->first()->status);
        $this->assertSame($this->reviewerUser->id, (int) $this->meetingsOf($visit)->first()->cancelled_by);
        $this->assertStringContainsString('Meeting cancelled', (string) $this->noticesTo($this->applicantUser)->last());
    }

    public function test_giving_the_visit_to_another_officer_moves_the_meeting_to_them(): void
    {
        $visit = $this->onlineVisit();
        $other = User::factory()->create(['user_type_id' => 6]);

        $this->assign($visit->checkpoint_id, ['reviewer_id' => $other->id, 'visit_type' => 'online', 'start_time' => '10:00'])->assertStatus(201);

        $rows = $this->meetingsOf($visit);
        $this->assertCount(2, $rows);
        $this->assertSame('cancelled', $rows->first()->status);
        $this->assertSame($other->id, (int) $rows->last()->host_id);
        $this->assertSame($rows->last()->group_key, $visit->fresh()->meeting_group_key);
    }

    public function test_the_officer_sets_the_link_of_an_online_visit(): void
    {
        $visit = $this->onlineVisit(['meeting_link' => null]);
        $meeting = $this->meetingsOf($visit)->first();
        $this->assertSame('', (string) $meeting->link);
        $this->assertNull($this->as($this->applicantUser)->getJson(self::BASE."/site-visits/{$visit->id}")->json('data.meeting.link'));

        $this->as($this->applicantUser)->patchJson(self::BASE."/site-visits/{$visit->id}/meeting-link", ['meeting_link' => 'https://meet.example.com/a'])->assertNotFound();
        $this->as($this->orgUser)->patchJson(self::BASE."/site-visits/{$visit->id}/meeting-link", ['meeting_link' => 'https://meet.example.com/a'])->assertForbidden();
        $this->as($this->reviewerUser)->patchJson(self::BASE."/site-visits/{$visit->id}/meeting-link", ['meeting_link' => 'nope'])->assertStatus(422);

        $data = $this->as($this->reviewerUser)->patchJson(self::BASE."/site-visits/{$visit->id}/meeting-link", ['meeting_link' => 'https://meet.example.com/live?pwd=secret'])
            ->assertOk()->json('data');
        $this->assertSame('https://meet.example.com/live?pwd=secret', $data['meeting_link']);
        $this->assertSame('https://meet.example.com/live?pwd=secret', $meeting->fresh()->link);
        $this->assertStringContainsString('Meeting changed', (string) $this->noticesTo($this->applicantUser)->last());
        // The audit keeps the link's site only (a link can carry its passcode)
        $audit = OrganizationAuditLog::where('action', 'site_visit_link_set')->firstOrFail();
        $this->assertSame(['old' => null, 'new' => 'meet.example.com'], $audit->changes['meeting_link']);

        // An in-person visit takes no link
        $checkpoint = $this->checkpoint();
        $this->assign($checkpoint, ['visit_type' => 'in_person', 'start_time' => '09:00', 'location' => 'Nakuru'])->assertStatus(201);
        $inPerson = MESiteVisit::where('checkpoint_id', $checkpoint)->firstOrFail();
        $this->as($this->reviewerUser)->patchJson(self::BASE."/site-visits/{$inPerson->id}/meeting-link", ['meeting_link' => 'https://meet.example.com/b'])
            ->assertStatus(422)->assertJsonPath('errors.code', 'link_not_allowed');
    }

    public function test_an_online_report_keeps_the_visit_location_and_an_in_person_report_records_the_gps(): void
    {
        $visit = $this->onlineVisit(['location' => 'Eldoret', 'gps_lat' => 0.5, 'gps_lng' => 35.2]);
        $this->as($this->reviewerUser)->postJson(self::BASE."/site-visits/{$visit->id}/accept")->assertOk();
        $this->as($this->reviewerUser)->postJson(self::BASE."/site-visits/{$visit->id}/submit", ['gps_lat' => -4.0, 'gps_lng' => 39.6, 'visit_comments' => 'Call went well'])->assertOk();
        $visit->refresh();
        $this->assertEqualsWithDelta(0.5, (float) $visit->gps_lat, 0.0001);
        $this->assertSame('completed', $visit->status);

        $checkpoint = $this->checkpoint();
        $this->assign($checkpoint, ['visit_type' => 'in_person', 'start_time' => '09:00', 'location' => 'Nakuru'])->assertStatus(201);
        $inPerson = MESiteVisit::where('checkpoint_id', $checkpoint)->firstOrFail();
        $this->as($this->reviewerUser)->postJson(self::BASE."/site-visits/{$inPerson->id}/accept")->assertOk();
        $this->as($this->reviewerUser)->postJson(self::BASE."/site-visits/{$inPerson->id}/submit", ['gps_lat' => -0.3, 'gps_lng' => 36.1])->assertOk();
        $this->assertEqualsWithDelta(-0.3, (float) $inPerson->fresh()->gps_lat, 0.0001);
    }

    public function test_deleting_the_checkpoint_cancels_the_visit_meeting(): void
    {
        $visit = $this->onlineVisit();
        $meetingId = $this->meetingsOf($visit)->first()->id;
        $this->as($this->orgUser)->deleteJson(self::BASE."/checkpoints/{$visit->checkpoint_id}")->assertOk();
        $this->assertSame('cancelled', Meeting::findOrFail($meetingId)->status);
    }

    public function test_only_the_program_team_that_sets_visits_may_move_or_cancel_them(): void
    {
        $visit = $this->onlineVisit();
        $move = ['start_date' => '2027-01-13', 'start_time' => '10:00'];

        $this->app['auth']->forgetGuards();
        $this->patchJson(self::BASE."/site-visits/{$visit->id}/schedule", $move)->assertUnauthorized();
        $this->as($this->member('viewer'))->patchJson(self::BASE."/site-visits/{$visit->id}/schedule", $move)->assertForbidden();
        $this->as($this->member('viewer'))->postJson(self::BASE."/site-visits/{$visit->id}/cancel")->assertForbidden();
        $this->as($this->reviewerUser)->patchJson(self::BASE."/site-visits/{$visit->id}/schedule", $move)->assertNotFound();
        $this->as($this->applicantUser)->postJson(self::BASE."/site-visits/{$visit->id}/cancel")->assertNotFound();

        [$otherOwner] = $this->otherOrganization();
        $this->as($otherOwner)->patchJson(self::BASE."/site-visits/{$visit->id}/schedule", $move)->assertNotFound();
        $this->as($otherOwner)->postJson(self::BASE."/site-visits/{$visit->id}/cancel")->assertNotFound();
        $this->as($otherOwner)->patchJson(self::BASE."/site-visits/{$visit->id}/meeting-link", ['meeting_link' => 'https://x.example.com'])->assertNotFound();

        // A custom role limited to another program cannot move this program's visits
        $role = $this->customRole(['monitoring.view' => 'assignment', 'monitoring.assign' => 'assignment'], 'Visits Elsewhere');
        $scoped = $this->member('viewer');
        $this->give($scoped, $role, 'programs', [$this->secondProgram()->id]);
        $this->as($scoped->fresh())->patchJson(self::BASE."/site-visits/{$visit->id}/schedule", $move)->assertForbidden();

        $this->as($this->member('editor'))->patchJson(self::BASE."/site-visits/{$visit->id}/schedule", $move)->assertOk();
        $this->assertSame('2027-01-13', Carbon::parse($visit->fresh()->start_date)->toDateString());
    }
}
