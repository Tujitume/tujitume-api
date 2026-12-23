<?php

namespace App\Modules\Trainers\Support;

use App\Models\Auth\User;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\SystemRoles;

/**
 * Who counts as staff of the trainers module (Q-16, D-054). A person whose only role is the Business Coach system role
 * keeps `providers.view` for the existing provider routes, but is not staff here: the trainer list, profiles,
 * assignments, performance and exports answer 403. Owners, Viewers, Editors, Admins and anyone with another role
 * (a custom role, a delegated role) are unaffected; each route still checks its own permission.
 */
final class TrainerStaff
{
    public static function coachOnly(User $user): bool
    {
        $held = AccessEngine::entitlements($user);
        if ($held['__owner'] ?? false) {
            return false;
        }
        $roles = array_keys(array_filter($held['__roles'] ?? []));

        return $roles === [SystemRoles::BUSINESS_COACH];
    }

    public static function assert(?User $user): void
    {
        if ($user && self::coachOnly($user)) {
            throw new AccessRefused('Business Coaches do not manage trainers.', 'forbidden', 403);
        }
    }
}
