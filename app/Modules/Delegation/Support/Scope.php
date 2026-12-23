<?php

namespace App\Modules\Delegation\Support;

use App\Models\Programs\Program;
use App\Modules\Access\Models\AccessRoleAssignment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where a delegation reaches and whether it stays inside what the delegator holds. Scopes nest: the organization holds
 * every program, a program holds its cohorts. A delegation never reaches further than the role it passes on.
 */
final class Scope
{
    private static ?bool $cohortsReady = null;

    public static function cohortsReady(): bool
    {
        return self::$cohortsReady ??= Schema::hasTable('cohorts');
    }

    /** @return array<int, object{id:int, name:string, program_id:int}> the organization's cohorts with these ids, by id */
    public static function cohortsOf(int $organizationId, array $ids): array
    {
        if (! $ids || ! self::cohortsReady()) {
            return [];
        }
        $query = DB::table('cohorts')->where('organization_id', $organizationId)->whereIn('id', $ids);
        if (Schema::hasColumn('cohorts', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->get(['id', 'name', 'program_id'])->keyBy('id')->all();
    }

    /** @return list<int> the programs of these cohorts */
    public static function programsOfCohorts(array $cohortIds): array
    {
        if (! $cohortIds || ! self::cohortsReady()) {
            return [];
        }

        return DB::table('cohorts')->whereIn('id', $cohortIds)->pluck('program_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** @return list<array{id:int, title:string}> */
    public static function programLabels(array $ids): array
    {
        return $ids ? Program::whereIn('id', $ids)->orderBy('id')->get(['id', 'program_title'])
            ->map(fn ($p) => ['id' => (int) $p->id, 'title' => (string) $p->program_title])->values()->all() : [];
    }

    /** @return list<array{id:int, name:string, program_id:int}> */
    public static function cohortLabels(int $organizationId, array $ids): array
    {
        return array_values(array_map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name, 'program_id' => (int) $c->program_id], self::cohortsOf($organizationId, $ids)));
    }

    /**
     * Does the delegator's assignment reach everything a delegation of this scope would pass on?
     *   organization assignment: any scope; programs assignment: some of its programs, or cohorts of them;
     *   cohorts assignment: some of its cohorts.
     */
    public static function covers(AccessRoleAssignment $assignment, string $scopeType, array $targets): bool
    {
        $held = $assignment->targetIds();
        switch ((string) $assignment->scope_type) {
            case 'organization':
                return true;
            case 'programs':
                if ($scopeType === 'programs') {
                    return $targets !== [] && array_diff($targets, $held) === [];
                }
                if ($scopeType === 'cohorts') {
                    return $targets !== [] && array_diff(self::programsOfCohorts($targets), $held) === [];
                }

                return false;
            case 'cohorts':
                return $scopeType === 'cohorts' && $targets !== [] && array_diff($targets, $held) === [];
        }

        return false;
    }

    /** Does a delegation of this scope reach the program (approval tasks)? null: organization-wide work, only the organization scope reaches it */
    public static function reachesProgram(string $scopeType, array $targets, ?int $programId): bool
    {
        if ($scopeType === 'organization') {
            return true;
        }
        if (! $programId) {
            return false;
        }
        if ($scopeType === 'programs') {
            return in_array($programId, $targets, true);
        }

        return $scopeType === 'cohorts' && in_array($programId, self::programsOfCohorts($targets), true);
    }

    /** "organization", "programs: A, B" or "cohorts: Cohort A" (audit values) */
    public static function label(int $organizationId, string $scopeType, array $targets): string
    {
        if ($scopeType === 'programs') {
            return 'programs: '.implode(', ', array_column(self::programLabels($targets), 'title'));
        }
        if ($scopeType === 'cohorts') {
            return 'cohorts: '.implode(', ', array_column(self::cohortLabels($organizationId, $targets), 'name'));
        }

        return 'organization';
    }
}
