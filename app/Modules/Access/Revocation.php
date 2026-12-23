<?php

namespace App\Modules\Access;

use App\Models\Auth\User;
use App\Modules\Access\Events\AccessChanged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A5: one place that ends or refreshes access. Ending it (deactivate, remove, offboard) deletes every sign-in token,
 * raises the version and tells the open browser to sign out. A smaller change (a role edited, a scope changed) raises
 * the version and tells the browser to reload its permissions.
 */
final class Revocation
{
    public static function end(User $user): void
    {
        DB::table('personal_access_tokens')->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->id)->delete();
        Versions::bump((int) $user->id);
        self::tell((int) $user->id, true);
    }

    /** @param iterable<int>|int $userIds */
    public static function refresh(iterable|int $userIds): void
    {
        $ids = collect(is_int($userIds) ? [$userIds] : $userIds)->map(fn ($id) => (int) $id)->filter()->unique();
        Versions::bump($ids->all());
        foreach ($ids as $id) {
            self::tell($id, false);
        }
    }

    private static function tell(int $userId, bool $signOut): void
    {
        try {
            event(new AccessChanged($userId, Versions::current($userId), $signOut));
        } catch (\Throwable $e) {
            Log::warning('Access change broadcast failed: '.$e->getMessage());
        }
    }
}
