<?php

namespace App\Modules\Access;

use App\Models\Auth\User;
use Illuminate\Database\Eloquent\Model;

/**
 * The seam the existing code calls (A2, A3): with the engine on for the person's organization, the engine answers;
 * otherwise the old check runs exactly as before.
 *
 *   Access::decide($user, 'team.view', fn () => $this->isOrganizationSuperAdmin($user))
 */
final class Access
{
    public static function on(?User $user): bool
    {
        return Features::onFor($user);
    }

    public static function decide(?User $user, string $permission, callable $legacy, ?Model $record = null): bool
    {
        if ($user && Features::onFor($user)) {
            return AccessEngine::can($user, $permission, $record);
        }

        return (bool) $legacy();
    }

    /** Engine on: the engine's answer for this permission; off: null (the caller keeps its own rule) */
    public static function answer(?User $user, string $permission, ?Model $record = null): ?bool
    {
        if (! $user || ! Features::onFor($user)) {
            return null;
        }

        return AccessEngine::can($user, $permission, $record);
    }
}
