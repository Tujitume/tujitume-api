<?php

namespace App\Modules\Surveys\Support;

use App\Models\Auth\User;
use App\Models\Programs\ProgramApplication;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Surveys\Models\Survey;
use Illuminate\Support\Carbon;

/**
 * The groups a response is compared in (cohort and demographic comparisons), from data the program already holds:
 * the respondent's program and cohort, the session, their gender and age band (account), and their business's sector,
 * stage and location (their application). Saved with the response, never the person.
 */
final class Segments
{
    /** Dimensions results can be grouped by */
    public const DIMENSIONS = ['cohort', 'program', 'session', 'gender', 'age_band', 'sector', 'stage', 'location', 'language'];

    public const AGE_BANDS = ['under_25', '25_34', '35_44', '45_54', '55_plus'];

    /** @return array{application_id:?int, program_id:?int, cohort_id:?int, gender:?string, age_band:?string, sector:?string, stage:?string, location:?string} */
    public static function of(Survey $survey, User $user): array
    {
        $organizationId = (int) $survey->organization_id;
        $applications = ProgramApplication::where('user_id', $user->id)->whereNotIn('status', ['draft', 'withdrawn']);
        $application = $survey->program_id
            ? (clone $applications)->where('program_id', $survey->program_id)->latest('id')->first()
            : (clone $applications)->whereIn('program_id', OrganizationRecords::programIds($organizationId) ?: [0])->latest('id')->first();
        $programId = $survey->program_id ? (int) $survey->program_id : ($application ? (int) $application->program_id : null);

        $cohortId = null;
        $cohortIds = CohortDirectory::cohortIdsOf((int) $user->id, $organizationId);
        if ($cohortIds) {
            $cohortId = Cohort::whereIn('id', $cohortIds)->when($programId, fn ($q) => $q->where('program_id', $programId))->orderBy('id')->value('id');
            $cohortId = $cohortId ? (int) $cohortId : null;
        }

        return [
            'application_id' => $application ? (int) $application->id : null,
            'program_id' => $programId,
            'cohort_id' => $cohortId,
            'gender' => self::gender($user->gender ?? null),
            'age_band' => self::ageBand($user->dob ?? null),
            'sector' => self::short($application?->sector),
            'stage' => self::short($application?->stage),
            'location' => self::short($application?->headquarters_location),
        ];
    }

    public static function gender(?string $value): ?string
    {
        $value = strtolower(trim((string) $value));
        if ($value === '' || $value === 'null') {
            return null;
        }

        return match (true) {
            str_starts_with($value, 'f') || str_starts_with($value, 'w') => 'female',
            str_starts_with($value, 'm') => 'male',
            default => 'other',
        };
    }

    public static function ageBand(?string $dob): ?string
    {
        if (! $dob || trim($dob) === '' || $dob === 'null') {
            return null;
        }
        try {
            $age = Carbon::parse($dob)->age;
        } catch (\Throwable $e) {
            return null;
        }
        if ($age < 10 || $age > 110) {
            return null;
        }

        return match (true) {
            $age < 25 => 'under_25',
            $age < 35 => '25_34',
            $age < 45 => '35_44',
            $age < 55 => '45_54',
            default => '55_plus',
        };
    }

    private static function short(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : substr($value, 0, 100);
    }
}
