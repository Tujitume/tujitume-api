<?php

namespace App\Modules\Cohorts\Support;

use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Models\CohortMember;
use Illuminate\Support\Facades\Schema;

/**
 * Who is in which cohort: the questions other modules ask (calendar, library, groups, surveys, trainers, delegation).
 * Only current members count (left_at null), and only cohorts that are not deleted.
 */
final class CohortDirectory
{
    private static ?bool $ready = null;

    /** The cohorts tables exist (the migrations may still be waiting to run on a server) */
    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('cohorts') && Schema::hasTable('cohort_members');
    }

    /** @return list<int> user ids of the cohort's current members (participants with an account) */
    public static function memberUserIds(int $cohortId): array
    {
        if (! self::ready()) {
            return [];
        }

        return CohortMember::where('cohort_id', $cohortId)->whereNull('left_at')->whereNotNull('user_id')
            ->whereHas('cohort')->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** @return list<int> ids of the cohorts the person is a current member of (in one organization, or anywhere) */
    public static function cohortIdsOf(int $userId, ?int $organizationId = null): array
    {
        if (! self::ready()) {
            return [];
        }

        return CohortMember::where('user_id', $userId)->whereNull('left_at')
            ->when($organizationId, fn ($q) => $q->where('organization_id', $organizationId))
            ->whereHas('cohort')->pluck('cohort_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public static function isMember(int $cohortId, int $userId): bool
    {
        return self::ready() && CohortMember::where('cohort_id', $cohortId)->where('user_id', $userId)->whereNull('left_at')->whereHas('cohort')->exists();
    }

    /** The cohort, inside this organization only (another organization's cohort: null) */
    public static function find(int $organizationId, $cohortId): ?Cohort
    {
        if (! self::ready() || ! is_numeric($cohortId)) {
            return null;
        }

        return Cohort::where('organization_id', $organizationId)->find((int) $cohortId);
    }

    /** @return list<int> ids of the program's cohorts */
    public static function cohortIdsOfProgram(int $programId): array
    {
        if (! self::ready()) {
            return [];
        }

        return Cohort::where('program_id', $programId)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<int> ids of the cohorts an application is a current member of (one per program, by the rules) */
    public static function cohortIdsOfApplication(int $applicationId): array
    {
        if (! self::ready()) {
            return [];
        }

        return CohortMember::where('application_id', $applicationId)->whereNull('left_at')->whereHas('cohort')
            ->pluck('cohort_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** @return list<int> ids of the programs these cohorts belong to */
    public static function programIdsOf(array $cohortIds): array
    {
        if (! self::ready() || ! $cohortIds) {
            return [];
        }

        return Cohort::whereIn('id', $cohortIds)->pluck('program_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public static function forget(): void
    {
        self::$ready = null;
    }
}
