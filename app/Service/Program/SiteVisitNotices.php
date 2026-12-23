<?php

namespace App\Service\Program;

use App\Models\Programs\Monitoring\MESiteVisit;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\ProgramNotificationService;

/**
 * The notices of online site visits (Phase 10D), in the app and by email. Nobody hears of a visit before its checkpoint
 * is sent. A visit's meeting tells its own people when it is moved or cancelled (Meetings' "changed" and "cancelled"
 * notices, with the new time, the link or the address), so these only cover what the meeting does not:
 *   planned    the applicant's "site visit planned" email when the meeting is booked (it is booked without a notice)
 *   moved      the officer, for a visit without a meeting (an in-person visit the applicant is not told about)
 *   cancelled  the officer (their assignment ends), and the applicant when they knew of a visit that had no meeting
 * An unannounced in-person visit stays unannounced. A notice never fails the request.
 */
class SiteVisitNotices
{
    public function __construct(private SiteVisitMeetings $meetings)
    {
    }

    /** What follows a sync of the visit's meeting ($result: booked, changed, cancelled or null) */
    public function afterSync(MESiteVisit $visit, ?string $result, bool $tellOfficer): void
    {
        if ($result === 'booked') {
            $this->planned($visit);
        }
        // A moved meeting tells the officer (its host) itself; otherwise the visit's own notice does
        if ($tellOfficer && $result !== 'changed') {
            $this->moved($visit);
        }
    }

    /** The applicant's "site visit planned" email, with the date, time, time zone and the link or address */
    public function planned(MESiteVisit $visit): void
    {
        $application = $visit->checkpoint?->application;
        if (! $application?->user || ! $visit->checkpoint?->sent_at) {
            return;
        }
        $this->send('applicant.site_visit_planned', [$application->user], $visit);
    }

    /** The officer: the visit has a new date, time, length or type */
    public function moved(MESiteVisit $visit): void
    {
        if ($visit->checkpoint?->sent_at && $visit->reviewer) {
            $this->send('site_visit.changed', [$visit->reviewer], $visit);
        }
    }

    public function cancelled(MESiteVisit $visit, string $reason, bool $hadMeeting): void
    {
        if (! $visit->checkpoint?->sent_at) {
            return;
        }
        $recipients = $visit->reviewer ? [$visit->reviewer] : [];
        $application = $visit->checkpoint->application;
        if (! $hadMeeting && $application?->user && (int) $application->user_id !== (int) $visit->reviewer_id
            && ($visit->isOnline() || (bool) $visit->checkpoint->should_notify_applicant)) {
            $recipients[] = $application->user;
        }
        $this->send('site_visit.cancelled', $recipients, $visit, ['reason' => $reason]);
    }

    private function send(string $event, array $recipients, MESiteVisit $visit, array $extra = []): void
    {
        $recipients = array_values(array_filter($recipients));
        if (! $recipients) {
            return;
        }
        try {
            $application = $visit->checkpoint->application;
            (new ProgramNotificationService())->send($event, $recipients, array_merge([
                'program_id' => $application->program_id,
                'program_title' => $application->program?->program_title,
                'app_id' => $application->id,
                'site_visit_id' => $visit->id,
                'checkpoint_name' => $visit->checkpoint->checkpoint_name,
            ], $this->meetings->details($visit), $extra));
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['site_visit_notice' => $event, 'site_visit_id' => $visit->id]);
        }
    }
}
