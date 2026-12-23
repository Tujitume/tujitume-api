<?php

namespace App\Modules\Cohorts\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A participant joined or left a cohort (or the cohort was archived or deleted: one event per member who left).
 * Other modules listen: group messaging adds or removes the cohort channel, the library and surveys refresh who sees
 * what. Dispatched after the change is committed.
 */
class CohortMembershipChanged
{
    use Dispatchable;

    public const JOINED = 'joined';
    public const LEFT = 'left';

    public function __construct(
        public int $organizationId,
        public int $programId,
        public int $cohortId,
        public ?int $userId,
        public ?int $applicationId,
        public string $change,
    ) {
    }
}
