<?php

namespace App\Service\Account;

use App\Models\Auth\User;

/**
 * A Tujitume platform admin: someone signed in to the admin panel (the `admin` guard), or an app account of the admin
 * type (user_types: 7). Organizations, their teams and applicants are never platform admins.
 */
class PlatformAdmin
{
    public const USER_TYPE_ID = 7;

    public static function check(?User $user = null): bool
    {
        if (auth('admin')->check()) {
            return true;
        }

        $user ??= auth()->user();

        return $user instanceof User && (int) $user->user_type_id === self::USER_TYPE_ID;
    }
}
