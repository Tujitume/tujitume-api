<?php

namespace App\Modules\Access;

use App\Models\Auth\User;
use App\Modules\Access\Models\OrganizationFeature;

/**
 * The switch of each program expansion module (approvals, cohorts, calendar, trainers, library, groups, surveys,
 * delegation, governance, meetings, mentorship). A module is on for an organization only when its platform switch is on
 * (config/program_modules.php), the access engine is on for the organization, and the module was switched on for it
 * (a row in organization_features with the module's key) or for every organization.
 */
final class Modules
{
    public const ALL = ['approvals', 'cohorts', 'calendar', 'trainers', 'library', 'groups', 'surveys', 'delegation', 'governance', 'meetings', 'mentorship'];

    /** @var array<string,bool> "module:organization" => on (per request; cleared on every switch and every queued job) */
    private static array $memo = [];

    public static function exists(string $module): bool
    {
        return in_array($module, self::ALL, true);
    }

    /** The platform switch (and the access engine's): the module can be used somewhere */
    public static function platformOn(string $module): bool
    {
        return self::exists($module) && Features::platformOn() && (bool) config('program_modules.modules.'.$module, false);
    }

    public static function on(string $module, ?int $organizationId): bool
    {
        if (! $organizationId || ! self::platformOn($module) || ! Features::on($organizationId)) {
            return false;
        }
        if (config('program_modules.all_organizations')) {
            return true;
        }

        return self::$memo[$module.':'.$organizationId] ??= OrganizationFeature::where('organization_id', $organizationId)->where('feature', $module)->exists();
    }

    /** On for the organization whose team the person belongs to (program organizations only) */
    public static function onFor(?User $user, string $module): bool
    {
        return $user !== null && self::platformOn($module) && self::on($module, Features::organizationOf($user));
    }

    /** @return list<string> the modules on for this organization */
    public static function enabledFor(?int $organizationId): array
    {
        return array_values(array_filter(self::ALL, fn ($m) => self::on($m, $organizationId)));
    }

    /** @return list<string> the modules whose platform switch is on */
    public static function platformEnabled(): array
    {
        return array_values(array_filter(self::ALL, fn ($m) => self::platformOn($m)));
    }

    public static function switch(int $organizationId, string $module, bool $on, ?int $byUserId): void
    {
        if (! self::exists($module)) {
            throw new \InvalidArgumentException('Unknown module: '.$module);
        }
        if ($on) {
            OrganizationFeature::firstOrCreate(['organization_id' => $organizationId, 'feature' => $module], ['enabled_by' => $byUserId]);
        } else {
            OrganizationFeature::where('organization_id', $organizationId)->where('feature', $module)->delete();
        }
        self::forget();
    }

    public static function forget(): void
    {
        self::$memo = [];
    }
}
