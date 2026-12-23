<?php

namespace App\Modules\Calendar\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A session was completed (its attendance is final: unmarked people became absent). Other modules listen: surveys can
 * send the feedback survey, trainers count the facilitator's delivered sessions, cohorts read completion.
 * $attendeeUserIds: the people (with an account) who attended (present or late). Dispatched after the commit.
 */
class SessionCompleted
{
    use Dispatchable;

    public function __construct(
        public int $organizationId,
        public ?int $programId,
        public int $sessionId,
        public array $cohortIds,
        public array $attendeeUserIds,
    ) {
    }
}
