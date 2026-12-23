<?php

namespace App\Modules\Calendar\Support;

use App\Models\Auth\User;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionParticipant;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who on the team reaches which session. AccessEngine::can answers for the organization, the role's programs and
 * "own" (the session's creator); the calendar adds its own reach:
 *   assigned  the session's facilitator (a Trainer role given "assigned": their sessions and attendance);
 *   cohorts   a session that invites one of the role's cohorts.
 * A Business Coach without another calendar role reaches only their own sessions and never exports (CoachLimit).
 */
final class CalendarAccess
{
    public static function can(User $user, string $permission, CalendarSession $session): bool
    {
        if (CoachLimit::applies($user) && ($permission === 'calendar.export' || ! CoachLimit::reaches($user, $session))) {
            return false;
        }
        if (AccessEngine::can($user, $permission, $session)) {
            return true;
        }
        if (! AccessEngine::sameOrganization($user, $session)) {
            return false;
        }
        $scope = AccessEngine::scopeOf($user, $permission);
        if ($scope['none']) {
            return false;
        }
        if ($scope['assigned'] && $session->facilitator_user_id && (int) $session->facilitator_user_id === (int) $user->id) {
            return true;
        }

        return $scope['cohorts'] && array_intersect($scope['cohorts'], $session->cohortIds()) !== [];
    }

    public static function need(User $user, string $permission, CalendarSession $session): void
    {
        if (! self::can($user, $permission, $session)) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => $permission]);
        }
    }

    /** Limits a sessions query to what the person's scope for the permission reaches (organization already applied) */
    public static function filter(Builder $query, User $user, string $permission): Builder
    {
        $scope = AccessEngine::scopeOf($user, $permission);
        if ($scope['none']) {
            return $query->whereRaw('1 = 0');
        }
        if (CoachLimit::applies($user)) {
            $permission === 'calendar.export' ? $query->whereRaw('1 = 0') : CoachLimit::scope($query, $user);
        }
        if ($scope['all']) {
            return $query;
        }
        $programIds = $scope['programs']; // the organization is applied by the caller

        return $query->where(function (Builder $q) use ($scope, $programIds, $user) {
            $q->whereRaw('1 = 0');
            if ($programIds) {
                $q->orWhereIn('program_id', $programIds);
            }
            if ($scope['cohorts']) {
                $q->orWhereIn('id', SessionParticipant::where('kind', 'cohort')->whereIn('cohort_id', $scope['cohorts'])->select('session_id'));
            }
            if ($scope['assigned']) {
                $q->orWhere('facilitator_user_id', $user->id);
            }
            if ($scope['own']) {
                $q->orWhere('created_by', $user->id);
            }
        });
    }

    /** The session inside this organization, or 404 */
    public static function find(int $organizationId, $id): CalendarSession
    {
        $session = is_numeric($id) ? CalendarSession::where('organization_id', $organizationId)->find((int) $id) : null;
        if (! $session) {
            throw new AccessRefused('Session not found.', 'not_found', 404);
        }

        return $session;
    }
}
