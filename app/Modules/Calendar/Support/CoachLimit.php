<?php

namespace App\Modules\Calendar\Support;

use App\Models\Auth\User;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRolePermission;
use App\Modules\Access\SystemRoles;
use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionAttendee;
use Illuminate\Database\Eloquent\Builder;

/**
 * Business Coaches on the calendar's staff routes (G3-4.2, Q-16). The Business Coach system role keeps calendar.view
 * and calendar.export for today's events routes, so the calendar narrows them itself: a person whose only roles with
 * anything in the calendar are Business Coach (not the owner) is treated like an invitee there. They see the published
 * sessions they lead or are invited to, the register only of sessions they lead, and no reports, exports, completion
 * or facilitator list. Anyone holding another role with a calendar permission keeps full staff access.
 */
final class CoachLimit
{
    public static function applies(User $user): bool
    {
        $request = app()->bound('request') ? request() : null;
        $key = 'calendar.coach_limit.'.$user->id;
        if ($request && $request->attributes->has($key)) {
            return (bool) $request->attributes->get($key);
        }
        $limited = self::compute($user);
        $request?->attributes->set($key, $limited);

        return $limited;
    }

    /** A published session the person leads or is invited to */
    public static function reaches(User $user, CalendarSession $session): bool
    {
        if (! $session->published_at || ! in_array($session->status, ['scheduled', 'completed', 'cancelled'], true)) {
            return false;
        }

        return self::leads($user, $session)
            || SessionAttendee::where('session_id', $session->id)->where('user_id', $user->id)->exists();
    }

    public static function leads(User $user, CalendarSession $session): bool
    {
        return $session->facilitator_user_id && (int) $session->facilitator_user_id === (int) $user->id;
    }

    /** Limits a sessions query to the published sessions the person leads or is invited to */
    public static function scope(Builder $query, User $user): Builder
    {
        return $query->whereNotNull('published_at')->whereIn('status', ['scheduled', 'completed', 'cancelled'])
            ->where(fn (Builder $q) => $q->where('facilitator_user_id', $user->id)
                ->orWhereIn('id', SessionAttendee::where('user_id', $user->id)->select('session_id')));
    }

    /** Refuses an organization-wide answer (reports, exports, completion, the facilitator list) to a limited coach */
    public static function refuse(User $user, string $permission = 'calendar.view'): void
    {
        if (self::applies($user)) {
            throw new AccessRefused('You see only the sessions you lead or are invited to.', 'forbidden', 403, ['permission' => $permission]);
        }
    }

    private static function compute(User $user): bool
    {
        $held = AccessEngine::entitlements($user);
        if (($held['__owner'] ?? false) || ($held['__roles'][SystemRoles::BUSINESS_COACH] ?? false) !== true) {
            return false;
        }
        $system = [];
        $custom = [];
        foreach (array_keys($held['__roles']) as $role) {
            if ($role === SystemRoles::BUSINESS_COACH) {
                continue;
            }
            if (str_starts_with((string) $role, 'custom:')) {
                $custom[] = (int) substr((string) $role, 7);
            } else {
                $system[] = (string) $role;
            }
        }
        if ($system === [] && $custom === []) {
            return true;
        }
        $roles = AccessRole::query()->where(function ($q) use ($system, $custom) {
            $q->whereRaw('1 = 0');
            if ($system !== []) {
                $q->orWhere(fn ($w) => $w->whereNull('organization_id')->whereIn('key', $system));
            }
            if ($custom !== []) {
                $q->orWhereIn('id', $custom);
            }
        })->select('id');

        return ! AccessRolePermission::whereIn('access_role_id', $roles)->where('permission', 'like', 'calendar.%')->exists();
    }
}
