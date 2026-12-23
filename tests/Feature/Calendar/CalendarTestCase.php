<?php

namespace Tests\Feature\Calendar;

use App\Models\Auth\User;
use App\Models\Organizations\OrganizationAuditLog;
use App\Models\Organizations\OrganizationProvider;
use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Support\RoundActivity;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Models\CohortMember;
use App\Modules\Cohorts\Support\CohortDirectory;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Access\AccessTestCase;

/**
 * The calendar module switched on for the fixture organization (AccessTestCase). Emails go to the array mailer and are
 * read back with sentMails(); time is fixed at 2027-01-04 08:00 UTC unless a test travels.
 */
abstract class CalendarTestCase extends AccessTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2027-01-04 08:00:00', 'UTC'));
        CohortDirectory::forget();
        RoundActivity::forget();
        $this->moduleOn('calendar');
    }

    /** A valid session body: a physical workshop on 2027-01-11 09:00 Nairobi time (06:00 UTC), 2 hours */
    protected function body(array $overrides = []): array
    {
        return $overrides + [
            'title' => 'Financial literacy workshop',
            'activity_type' => 'workshop',
            'program_id' => $this->program->id,
            'date' => '2027-01-11',
            'start_time' => '09:00',
            'duration_minutes' => 120,
            'timezone' => 'Africa/Nairobi',
            'format' => 'physical',
            'venue_name' => 'iHub Nairobi',
            'venue_address' => 'Senteu Plaza, Ngong Road',
            'latitude' => -1.2921,
            'longitude' => 36.8219,
        ];
    }

    protected function createSession(array $overrides = [], ?User $as = null): CalendarSession
    {
        $this->as($as ?? $this->orgUser);
        $id = $this->postJson('/api/v1/calendar/sessions', $this->body($overrides))->assertCreated()->json('data.id');

        return CalendarSession::findOrFail($id);
    }

    /** A published session inviting the applicant (by account) and a guest */
    protected function publishedSession(array $overrides = []): CalendarSession
    {
        $session = $this->createSession($overrides + ['participants' => [
            ['type' => 'user', 'id' => $this->applicantUser->id],
            ['type' => 'guest', 'name' => 'Wanjiru Guest', 'email' => 'wanjiru@example.com'],
        ]]);
        $this->postJson("/api/v1/calendar/sessions/{$session->id}/publish")->assertOk();

        return $session->fresh();
    }

    /** A cohort of the fixture program with the given accounts as current members */
    protected function cohort(array $users, string $name = 'Cohort A'): Cohort
    {
        $cohort = Cohort::create(['organization_id' => $this->organization->id, 'program_id' => $this->program->id, 'name' => $name, 'status' => 'active', 'created_by' => $this->orgUser->id]);
        foreach ($users as $user) {
            $application = \App\Models\Programs\ProgramApplication::factory()->create(['program_id' => $this->program->id, 'user_id' => $user->id,
                'program_owner_id' => $this->orgUser->id, 'status' => 'awarded']);
            CohortMember::create(['cohort_id' => $cohort->id, 'organization_id' => $this->organization->id, 'program_id' => $this->program->id,
                'application_id' => $application->id, 'user_id' => $user->id, 'joined_at' => now()]);
        }

        return $cohort;
    }

    protected function applicant(): User
    {
        return User::factory()->create(['user_type_id' => 1]);
    }

    /** A service provider linked to the organization (an external trainer, Q-03) */
    protected function provider(): User
    {
        $provider = User::factory()->create(['user_type_id' => 3]);
        OrganizationProvider::create(['organization_id' => $this->organization->id, 'user_id' => $provider->id]);

        return $provider;
    }

    protected function auditRow(string $action): OrganizationAuditLog
    {
        return OrganizationAuditLog::where('action', $action)->latest('id')->firstOrFail();
    }

    /** @return \Illuminate\Support\Collection<int, \Symfony\Component\Mime\Email> */
    protected function sentMails()
    {
        return collect(Mail::getSymfonyTransport()->messages())->map(fn ($m) => $m->getOriginalMessage());
    }

    protected function mailsTo(string $email)
    {
        return $this->sentMails()->filter(fn ($m) => $m->getTo()[0]->getAddress() === $email)->values();
    }

    /** The .ics attached to an email */
    protected function icsOf($email): string
    {
        foreach ($email->getAttachments() as $part) {
            if (str_contains((string) $part->getMediaType().'/'.$part->getMediaSubtype(), 'calendar')) {
                return (string) $part->getBody();
            }
        }

        return '';
    }
}
