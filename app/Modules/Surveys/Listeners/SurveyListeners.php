<?php

namespace App\Modules\Surveys\Listeners;

use App\Modules\Surveys\Services\SurveyRunner;
use App\Service\Misc\ErrorLogService;

/**
 * Reactions to other modules: a cohort's members changed (Cohorts), a training session ended (Calendar). A failure
 * here is logged and never breaks the change that caused it.
 */
class SurveyListeners
{
    public function __construct(private SurveyRunner $runner)
    {
    }

    /** @param \App\Modules\Cohorts\Events\CohortMembershipChanged $event */
    public function cohortChanged($event): void
    {
        try {
            $this->runner->cohortChanged((int) $event->organizationId, (int) $event->cohortId);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['surveys' => 'cohort_changed', 'cohort_id' => $event->cohortId ?? null]);
        }
    }

    /** @param object $event App\Modules\Calendar\Events\SessionCompleted (organizationId, programId, sessionId, cohortIds, attendeeUserIds) */
    public function sessionCompleted($event): void
    {
        try {
            $this->runner->sessionCompleted((int) $event->organizationId, $event->programId !== null ? (int) $event->programId : null,
                (int) $event->sessionId, (array) ($event->attendeeUserIds ?? []));
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['surveys' => 'session_completed', 'session_id' => $event->sessionId ?? null]);
        }
    }
}
