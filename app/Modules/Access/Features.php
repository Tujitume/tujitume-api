<?php

namespace App\Modules\Access;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Access\Models\OrganizationFeature;
use Illuminate\Support\Facades\Schema;

/**
 * Is the access engine on for this organization? Only when the platform switch (ACCESS_ENGINE_ENABLED) is on, and the
 * organization was switched on by a platform admin, or every organization is (ACCESS_ENGINE_ALL_ORGANIZATIONS).
 * Off: the old access code runs exactly as before.
 */
final class Features
{
    public const ACCESS = 'access';

    /** @var array<int,bool> per-request memo (cleared on every switch) */
    private static array $memo = [];

    private static ?bool $tablesReady = null;

    public static function platformOn(): bool
    {
        return (bool) config('access.enabled');
    }

    public static function on(?int $organizationId): bool
    {
        if (! self::platformOn() || ! $organizationId || ! self::tablesReady()) {
            return false;
        }
        if (config('access.all_organizations')) {
            return true;
        }

        return self::$memo[$organizationId] ??= OrganizationFeature::where('organization_id', $organizationId)->where('feature', self::ACCESS)->exists();
    }

    /** The engine applies to this person: a program organization's owner or team member, in an organization switched on */
    public static function onFor(?User $user): bool
    {
        if (! $user || ! self::platformOn()) {
            return false;
        }

        return self::on(self::organizationOf($user));
    }

    /** The organization whose team the person belongs to (program organizations only; capital teams keep the old code) */
    public static function organizationOf(User $user): ?int
    {
        if ((int) $user->user_type_id !== 4) {
            return null;
        }
        if ($user->organization_id) {
            return (int) $user->organization_id;
        }
        $owned = Organization::where('owner_user_id', $user->id)->value('id');

        return $owned ? (int) $owned : null;
    }

    public static function switch(int $organizationId, bool $on, ?int $byUserId): void
    {
        if ($on) {
            OrganizationFeature::firstOrCreate(['organization_id' => $organizationId, 'feature' => self::ACCESS], ['enabled_by' => $byUserId]);
        } else {
            OrganizationFeature::where('organization_id', $organizationId)->where('feature', self::ACCESS)->delete();
        }
        self::forget();
    }

    public static function forget(): void
    {
        self::$memo = [];
    }

    /** Never break a request while the migrations are still to run on a server */
    private static function tablesReady(): bool
    {
        return self::$tablesReady ??= Schema::hasTable('organization_features') && Schema::hasTable('access_roles');
    }
}
