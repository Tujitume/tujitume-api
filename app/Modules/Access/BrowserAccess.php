<?php

namespace App\Modules\Access;

use App\Models\Auth\User;

/**
 * A4: what the browser is told about the person's access (GET users/me gains `access`; GET access/me returns it
 * alone). The browser only hides what the person cannot use; the server decides every request.
 */
final class BrowserAccess
{
    /**
     * permissions: permission => where it reaches ("organization", "programs", "cohorts", "assigned", "own");
     * programs: permission => program ids, for permissions given for some programs only;
     * cohorts: permission => cohort ids, for permissions given for some cohorts only.
     *
     * @return array{enabled:bool, version:int, owner:bool, base_role:?string, roles:list<string>, permissions:object, programs:object, cohorts:object, modules:list<string>}
     */
    public static function for(User $user): array
    {
        if (! Features::onFor($user)) {
            return ['enabled' => false, 'version' => 0, 'owner' => false, 'base_role' => null, 'roles' => [], 'permissions' => (object) [], 'programs' => (object) [], 'cohorts' => (object) [], 'modules' => []];
        }
        $held = AccessEngine::entitlements($user);
        $base = AccessEngine::baseRole($user);

        return [
            'enabled' => true,
            'version' => Versions::current((int) $user->id),
            'owner' => (bool) ($held['__owner'] ?? false),
            'base_role' => $base === null ? null : ($base === 'owner' || $base === 'none' ? $base : (SystemRoles::forLegacy($base) ?? SystemRoles::VIEWER)),
            'roles' => array_keys($held['__roles'] ?? []),
            'permissions' => (object) AccessEngine::forBrowser($user),
            'programs' => (object) AccessEngine::programsForBrowser($user),
            // Phase 3: permission => cohort ids, for permissions given for some cohorts only (Cohort Management on)
            'cohorts' => (object) AccessEngine::cohortsForBrowser($user),
            // The program expansion modules switched on for the organization (approvals, cohorts, library...)
            'modules' => Modules::enabledFor(Features::organizationOf($user)),
        ];
    }
}
