<?php

namespace App\Modules\Cohorts\Support;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Modules\Access\AccessEngine;
use App\Modules\Cohorts\Models\Cohort;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who reaches which cohort, and the module's rules in one place (PHASE3_DESIGN.md section 3).
 *   ELIGIBLE   application statuses that may join a cohort: selected (approved) or in the deal room
 *   DEAL_ROOM  application statuses whose deal room workspace exists
 *   OPEN       cohort statuses that take new members
 */
final class CohortAccess
{
    public const ELIGIBLE = ['approved', 'awarded', 'in_monitoring', 'completed'];

    public const DEAL_ROOM = ['awarded', 'in_monitoring', 'completed'];

    public const OPEN = ['draft', 'active'];

    /** Limit a cohort query to the cohorts the permission reaches: the organization, its programs, its cohorts, own */
    public static function scope(Builder $query, User $user, int $organizationId, string $permission): Builder
    {
        $query->where('cohorts.organization_id', $organizationId);
        $scope = AccessEngine::scopeOf($user, $permission);
        if ($scope['none']) {
            return $query->whereRaw('1 = 0');
        }
        if ($scope['all']) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($scope, $user) {
            $q->whereRaw('1 = 0');
            if ($scope['programs']) {
                $q->orWhereIn('cohorts.program_id', $scope['programs']);
            }
            if ($scope['cohorts']) {
                $q->orWhereIn('cohorts.id', $scope['cohorts']);
            }
            if ($scope['own']) {
                $q->orWhere('cohorts.created_by', $user->id);
            }
        });
    }

    /**
     * The programs whose cohorts the person may see (the program picker), or null for every program of the
     * organization.
     *
     * @return list<int>|null
     */
    public static function programIds(User $user, int $organizationId): ?array
    {
        $scope = AccessEngine::scopeOf($user, 'cohorts.view');
        if ($scope['all']) {
            return null;
        }
        $ids = array_merge($scope['programs'], AccessEngine::cohortProgramIds($user, 'cohorts.view'));
        if ($scope['own']) {
            $ids = array_merge($ids,
                Program::where('user_id', $user->id)->pluck('id')->map(fn ($id) => (int) $id)->all(),
                Cohort::where('organization_id', $organizationId)->where('created_by', $user->id)->pluck('program_id')->map(fn ($id) => (int) $id)->all());
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** What the person may do with this cohort (the browser shows the buttons; the server checks again) */
    public static function abilities(User $user, Cohort $cohort): array
    {
        $open = ! in_array($cohort->status, ['archived'], true);

        return [
            'edit' => $open && AccessEngine::can($user, 'cohorts.edit', $cohort),
            'delete' => AccessEngine::can($user, 'cohorts.delete', $cohort),
            'export' => AccessEngine::can($user, 'cohorts.export', $cohort),
            'assign' => $open && AccessEngine::can($user, 'cohorts.assign', $cohort),
            'add_members' => in_array($cohort->status, self::OPEN, true) && AccessEngine::can($user, 'cohorts.edit', $cohort),
        ];
    }

    public static function personName(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->display_name ?: (string) $user->email);
    }
}
