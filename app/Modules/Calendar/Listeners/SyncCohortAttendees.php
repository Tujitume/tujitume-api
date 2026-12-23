<?php

namespace App\Modules\Calendar\Listeners;

use App\Modules\Access\AccessRefused;
use App\Modules\Access\Modules;
use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionParticipant;
use App\Modules\Calendar\Services\AttendeeService;
use App\Modules\Calendar\Services\SessionNotifier;
use App\Modules\Cohorts\Events\CohortMembershipChanged;
use App\Service\Misc\ErrorLogService;

/**
 * A participant joined or left a cohort: they are added to (or taken off) the cohort's upcoming sessions, and told
 * when the session is already published. A full session does not take them: its creator is told instead.
 */
class SyncCohortAttendees
{
    public function __construct(private AttendeeService $attendees, private SessionNotifier $notifier)
    {
    }

    public function handle(CohortMembershipChanged $event): void
    {
        if (! $event->userId || ! Modules::on('calendar', $event->organizationId)) {
            return;
        }
        try {
            $sessions = CalendarSession::where('organization_id', $event->organizationId)->whereIn('status', ['draft', 'scheduled'])
                ->where('starts_at', '>', now()->utc())
                ->whereIn('id', SessionParticipant::where('kind', 'cohort')->where('cohort_id', $event->cohortId)->select('session_id'))
                ->get();
            foreach ($sessions as $session) {
                if ($event->change === CohortMembershipChanged::JOINED) {
                    try {
                        $attendee = $this->attendees->addCohortMember($session, $event->cohortId, $event->userId);
                    } catch (AccessRefused $full) {
                        if ($session->created_by) {
                            $this->notifier->staffNotice($session, (int) $session->created_by, "\"{$session->title}\" is full: a new member of one of its cohorts was not added.");
                        }
                        continue;
                    }
                    if ($attendee && $session->status === 'scheduled') {
                        $this->notifier->send($session, 'invite', $this->notifier->recipients($session, [$attendee], false));
                    }
                } else {
                    $attendee = $this->attendees->removeCohortMember($session, $event->cohortId, $event->userId);
                    if ($attendee && $session->status === 'scheduled') {
                        $this->notifier->send($session, 'removed', $this->notifier->recipients($session, [$attendee], false));
                    }
                }
            }
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['calendar' => 'cohort_sync', 'cohort' => $event->cohortId]);
        }
    }
}
