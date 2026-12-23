<?php

namespace App\Modules\Calendar\Contracts;

/**
 * The Surveys module (Phase 8) answers whether a survey exists in an organization, for a session's feedback survey.
 * The shipped binding (TableLookup) reads the surveys table read-only; the Surveys module may bind its own.
 */
interface SurveyLookup
{
    /** The module is installed and on (for this organization, when given) */
    public function available(?int $organizationId = null): bool;

    /** The survey's title when it exists in this organization, else null */
    public function titleOf(int $organizationId, int $surveyId): ?string;
}
