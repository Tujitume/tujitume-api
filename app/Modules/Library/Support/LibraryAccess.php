<?php

namespace App\Modules\Library\Support;

use App\Models\Auth\User;
use App\Modules\Access\AccessEngine;
use App\Modules\Library\Models\LibraryFolder;
use App\Modules\Library\Models\LibraryItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Staff access to library records, on top of the engine: an item or folder sits in its organization, optionally in a
 * program (and an item in a cohort). A role given for some programs reaches only their records; given for cohorts,
 * the items placed in those cohorts; "own" reaches what the person created.
 */
final class LibraryAccess
{
    public static function can(User $user, string $permission, Model $record): bool
    {
        if (AccessEngine::can($user, $permission, $record)) {
            return true;
        }
        if ($record instanceof LibraryItem && $record->cohort_id && AccessEngine::sameOrganization($user, $record)) {
            return in_array((int) $record->cohort_id, AccessEngine::scopeOf($user, $permission)['cohorts'], true);
        }

        return false;
    }

    /** Limits a list of items (or folders) to what the permission reaches */
    public static function limit(Builder $query, User $user, string $permission, int $organizationId): Builder
    {
        $scope = AccessEngine::scopeOf($user, $permission);
        if ($scope['none']) {
            return $query->whereRaw('1 = 0');
        }
        if ($scope['all']) {
            return $query;
        }
        $table = $query->getModel()->getTable();
        $programs = array_values(array_intersect($scope['programs'], Audiences::programIdsOf($organizationId)));
        $cohorts = $scope['cohorts'];
        $own = $scope['own'];
        $isItem = $query->getModel() instanceof LibraryItem;

        return $query->where(function ($w) use ($table, $programs, $cohorts, $own, $user, $isItem) {
            $w->whereRaw('1 = 0');
            if ($programs) {
                $w->orWhereIn($table.'.program_id', $programs);
            }
            if ($cohorts && $isItem) {
                $w->orWhereIn($table.'.cohort_id', $cohorts);
            }
            if ($own) {
                $w->orWhere($table.'.created_by', $user->id);
            }
        });
    }

    /** May the person place a record at this spot (the organization, or one of its programs / cohorts)? */
    public static function canPlace(User $user, string $permission, int $organizationId, ?int $programId, ?int $cohortId = null): bool
    {
        $probe = new LibraryItem(['organization_id' => $organizationId, 'program_id' => $programId, 'cohort_id' => $cohortId, 'created_by' => $user->id]);
        if (AccessEngine::scopeOf($user, $permission)['all']) {
            return true;
        }
        // "own" alone may create anywhere it could later reach as its creator, inside the organization
        if (AccessEngine::scopeOf($user, $permission)['own']) {
            return true;
        }

        return self::can($user, $permission, $probe);
    }

    public static function folderVisible(User $user, LibraryFolder $folder): bool
    {
        return $folder->program_id === null || self::can($user, 'library.view', $folder);
    }
}
