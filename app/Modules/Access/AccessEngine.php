<?php

namespace App\Modules\Access;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Service\Organization\OrganizationPermission;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * The one answer to "may this person do this?" while the access engine is on for their organization
 * (Features::onFor). Callers ask Features first; with the engine off the old code decides.
 *
 * A person's entitlements are the union of their base role (today's team role, as a locked system role) and their extra
 * roles, each permission with where it reaches:
 *   organization  everything in the organization
 *   programs      only these programs (a "programs" assignment)
 *   cohorts       only these cohorts (Phase 3, while Cohort Management is on): the cohort, its members' records, and
 *                 its program for views only (never the program's other records or program-wide lists)
 *   assigned      only work given to them by name
 *   own           only records they created
 * The owner holds everything. A member whose membership ended holds nothing, extra roles included.
 * Order of a record check: tenant first (another organization's record is "not found"), then the scope.
 */
final class AccessEngine
{
    /** @var array<string,array> per-request memo: "userId:version" => entitlements */
    private static array $memo = [];

    // ── Who ────────────────────────────────────────────────────────────────────────────────────────────

    /** owner | super_admin | editor | viewer | internal_reviewer | none | null (today's team role) */
    public static function baseRole(User $user): ?string
    {
        return OrganizationPermission::roleOf($user);
    }

    public static function isOwner(User $user): bool
    {
        return self::baseRole($user) === OrganizationPermission::OWNER;
    }

    /** The owner or an active Super Admin (base role or the system role given as an extra role) */
    public static function isSuperAdmin(User $user): bool
    {
        if (self::isOwner($user)) {
            return true;
        }
        $held = self::entitlements($user);

        return ($held['__roles'][SystemRoles::SUPER_ADMIN] ?? false) === true;
    }

    // ── Entitlements ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @return array<string, array{organization:bool, programs:list<int>, cohorts:list<int>, assigned:bool, own:bool}>
     *   plus '__owner' => bool and '__roles' => [role key => true]
     */
    public static function entitlements(User $user): array
    {
        $key = self::cacheKey($user);

        return self::$memo[$key] ??= Cache::remember('access:entitlements:'.$key, now()->addHour(), fn () => self::compute($user));
    }

    public static function forgetMemo(): void
    {
        self::$memo = [];
    }

    private static ?string $definitions = null;

    /**
     * The person's version (raised by every engine change), their membership row (older code changes it with query
     * builder updates that fire no events) and the system roles' definitions (changed by a deploy): any change gives a
     * new key, so a cached copy is never stale.
     */
    private static function cacheKey(User $user): string
    {
        self::$definitions ??= substr(md5(json_encode(SystemRoles::all())), 0, 12);
        $membership = \Illuminate\Support\Facades\DB::table('organization_user_roles')->where('user_id', $user->id)
            ->orderByDesc('id')->first(['organization_id', 'role_id', 'status', 'updated_at']);
        $owner = $user->organization_id ? (int) \Illuminate\Support\Facades\DB::table('organizations')->where('id', $user->organization_id)->value('owner_user_id') : 0;
        $fingerprint = substr(md5(json_encode([$membership, $owner, $user->organization_id, $user->user_type_id])), 0, 12);
        // Roles held for a while (a delegation): their source says when its answer changes
        $sources = self::$roleSources ? ':'.substr(md5(implode('|', array_map(fn ($s) => (string) ($s['key'])($user), self::$roleSources))), 0, 12) : '';

        return $user->id.':'.Versions::current((int) $user->id).':'.$fingerprint.':'.self::$definitions.$sources;
    }

    private static function compute(User $user): array
    {
        $organizationId = Features::organizationOf($user);
        $base = self::baseRole($user);
        $held = ['__owner' => false, '__roles' => []];

        if (! $organizationId || $base === null || $base === OrganizationPermission::NONE) {
            return $held; // not on a program organization's team, or their membership ended: nothing
        }

        if ($base === OrganizationPermission::OWNER) {
            $held['__owner'] = true;
            foreach (Catalog::permissions() as $permission) {
                self::add($held, $permission, Catalog::SCOPE_ORGANIZATION, 'organization', []);
            }

            return $held;
        }

        $systemKey = SystemRoles::forLegacy($base) ?? SystemRoles::VIEWER; // an unknown role gets the least access
        $baseRole = AccessRole::whereNull('organization_id')->where('key', $systemKey)->with('permissions')->first();
        if ($baseRole) {
            $held['__roles'][$systemKey] = true;
            foreach ($baseRole->permissions as $p) {
                self::add($held, $p->permission, $p->scope, 'organization', []);
            }
        }

        $assignments = AccessRoleAssignment::query()
            ->where('organization_id', $organizationId)->where('user_id', $user->id)
            ->with(['targets', 'role' => fn ($q) => $q->with('permissions')])
            ->get();
        foreach ($assignments as $assignment) {
            $role = $assignment->role;
            // An inactive custom role (Phase 10A) gives nothing; the person keeps the assignment for when it is back on
            if (! $role || $role->trashed() || ! $role->isActive() || ($role->organization_id !== null && (int) $role->organization_id !== $organizationId)) {
                continue;
            }
            $held['__roles'][$role->is_system ? $role->key : 'custom:'.$role->id] = true;
            foreach ($role->permissions as $p) {
                self::add($held, $p->permission, $p->scope, (string) $assignment->scope_type, $assignment->targetIds());
            }
        }

        // Roles held for a while from elsewhere (Phase 9: a delegation), added exactly like extra roles
        foreach (self::$roleSources as $source) {
            foreach (($source['roles'])($user, $organizationId) as $extra) {
                $role = $extra['role'] ?? null;
                if (! $role instanceof AccessRole || $role->trashed() || ! $role->isActive() || ($role->organization_id !== null && (int) $role->organization_id !== $organizationId)) {
                    continue;
                }
                $held['__roles'][$role->is_system ? $role->key : 'custom:'.$role->id] = true;
                foreach ($role->permissions as $p) {
                    self::add($held, $p->permission, $p->scope, (string) ($extra['scope_type'] ?? 'organization'), array_map('intval', $extra['targets'] ?? []));
                }
            }
        }

        return $held;
    }

    /** @var array<string, array{roles: callable, key: callable, holders: ?callable}> roles held for a while from elsewhere, by source name */
    private static array $roleSources = [];

    /**
     * A module adds roles a person holds for a while (Phase 9: the roles a colleague delegated to them, for some
     * programs or cohorts, until a date). $roles: fn (User $user, int $organizationId): list<array{role: AccessRole,
     * scope_type: string, targets: list<int>}>. $key: fn (User $user): string, which must change whenever $roles would
     * answer differently (it is part of the cache key, so a role that starts or ends is seen at once). $holders
     * (optional, Phase 10A): fn (AccessRole $role): list<int>, the people who hold the role through this source now, so
     * a change to the role (switched off or on) refreshes them too. Registering the same name again replaces it.
     */
    public static function addRoleSource(string $name, callable $roles, callable $key, ?callable $holders = null): void
    {
        self::$roleSources[$name] = ['roles' => $roles, 'key' => $key, 'holders' => $holders];
        self::$memo = [];
    }

    /** @return list<int> the people holding this role through a role source (a delegation), for refreshes and notices */
    public static function sourceHolders(AccessRole $role): array
    {
        $ids = [];
        foreach (self::$roleSources as $source) {
            if (! empty($source['holders'])) {
                $ids = array_merge($ids, array_map('intval', (array) ($source['holders'])($role)));
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }

    private static function add(array &$held, string $permission, string $scope, string $assignmentScope, array $targets): void
    {
        if (! Catalog::exists($permission)) {
            return;
        }
        $g = $held[$permission] ?? ['organization' => false, 'programs' => [], 'cohorts' => [], 'assigned' => false, 'own' => false];
        $programModule = in_array(Catalog::moduleOf($permission), Catalog::PROGRAM_MODULES, true);

        switch ($scope) {
            case Catalog::SCOPE_ORGANIZATION:
                $g['organization'] = true;
                break;
            case Catalog::SCOPE_ASSIGNMENT:
                if ($assignmentScope === 'organization') {
                    $g['organization'] = true;
                } elseif ($programModule && $assignmentScope === 'programs') {
                    $g['programs'] = array_values(array_unique(array_merge($g['programs'], $targets)));
                } elseif ($programModule && $assignmentScope === 'cohorts') {
                    $g['cohorts'] = array_values(array_unique(array_merge($g['cohorts'], $targets)));
                }
                // An organization-wide module (team, wallet, billing...) given for some programs reaches nothing
                break;
            case Catalog::SCOPE_ASSIGNED:
                $g['assigned'] = true;
                break;
            case Catalog::SCOPE_OWN:
                $g['own'] = true;
                break;
        }

        if ($g['organization'] || $g['programs'] || $g['cohorts'] || $g['assigned'] || $g['own']) {
            $held[$permission] = $g;
        }
    }

    // ── Questions ──────────────────────────────────────────────────────────────────────────────────────

    /** Holds the permission somewhere (the route check; the record check follows in the controller) */
    public static function holds(User $user, string $permission): bool
    {
        $g = self::entitlements($user)[$permission] ?? null;
        if (! $g) {
            return false;
        }
        // Held only for some cohorts: nothing while Cohort Management is off
        return $g['organization'] || $g['programs'] || $g['assigned'] || $g['own'] || self::liveCohorts($user, $g) !== [];
    }

    /** The cohorts a permission reaches: none while Cohort Management is off for the person's organization */
    private static function liveCohorts(User $user, array $g): array
    {
        if (! $g['cohorts'] || ! Modules::on('cohorts', Features::organizationOf($user))) {
            return [];
        }

        return $g['cohorts'];
    }

    /**
     * Does the permission reach this record through one of the person's cohorts (Phase 3)? The cohort itself, its
     * member rows and the members' applications (with their milestones and records); a cohort's program for views
     * only. ProgramAccess asks it for the deal room workspace of a cohort's member.
     */
    public static function reachesThroughCohort(User $user, string $permission, Model $record): bool
    {
        $g = self::entitlements($user)[$permission] ?? null;
        $cohorts = $g ? self::liveCohorts($user, $g) : [];
        if (! $cohorts || ! self::sameOrganization($user, $record)) {
            return false;
        }
        if (array_intersect(Anchors::cohortIdsOf($record), $cohorts)) {
            return true;
        }

        return $record instanceof Program && Catalog::actionOf($permission) === 'view'
            && array_intersect(CohortDirectory::cohortIdsOfProgram((int) $record->id), $cohorts) !== [];
    }

    /** @return list<int> the programs of the cohorts a permission reaches (for a cohort list's program picker) */
    public static function cohortProgramIds(User $user, string $permission): array
    {
        $g = self::entitlements($user)[$permission] ?? null;

        return $g ? CohortDirectory::programIdsOf(self::liveCohorts($user, $g)) : [];
    }

    /** May the person do this to this record? Another organization's record: never. */
    public static function can(User $user, string $permission, ?Model $record = null): bool
    {
        $g = self::entitlements($user)[$permission] ?? null;
        if (! $g) {
            return false;
        }
        if ($record === null) {
            return self::holds($user, $permission);
        }
        if (! self::sameOrganization($user, $record)) {
            return false;
        }
        if ($g['organization']) {
            return true;
        }
        $programId = Anchors::programIdOf($record);
        if ($programId && in_array($programId, $g['programs'], true)) {
            return true;
        }
        if ($g['assigned'] && Anchors::isAssigned($record, $user)) {
            return true;
        }
        if ($g['own'] && Anchors::creatorOf($record) === (int) $user->id) {
            return true;
        }

        return $g['cohorts'] && self::reachesThroughCohort($user, $permission, $record);
    }

    public static function sameOrganization(User $user, Model $record): bool
    {
        $mine = Features::organizationOf($user);
        $theirs = Anchors::organizationOf($record);

        return $mine && $theirs && $mine === $theirs;
    }

    /**
     * Is the person on this program's team (ProgramAccess::owns with the engine on)? Any program-work permission that
     * reaches the program through the organization, its programs list, or as its creator. Work given by name
     * ("assigned", a Business Coach) does not make someone part of the team.
     */
    public static function onTeamOf(User $user, Program $program): bool
    {
        if (! self::sameOrganization($user, $program)) {
            return false;
        }
        $held = self::entitlements($user);
        if ($held['__owner']) {
            return true;
        }
        foreach ($held as $permission => $g) {
            if (str_starts_with($permission, '__') || ! in_array(Catalog::moduleOf($permission), Catalog::TEAM_MODULES, true)) {
                continue;
            }
            if ($g['organization'] || in_array((int) $program->id, $g['programs'], true)
                || ($g['own'] && (int) $program->user_id === (int) $user->id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a list may show for a permission: ['all' => true] or the programs, assigned and own parts, to filter in SQL.
     *
     * @return array{all:bool, programs:list<int>, cohorts:list<int>, assigned:bool, own:bool, none:bool}
     */
    public static function scopeOf(User $user, string $permission): array
    {
        $g = self::entitlements($user)[$permission] ?? null;
        if (! $g) {
            return ['all' => false, 'programs' => [], 'cohorts' => [], 'assigned' => false, 'own' => false, 'none' => true];
        }

        $cohorts = self::liveCohorts($user, $g);
        $none = ! $g['organization'] && ! $g['programs'] && ! $g['assigned'] && ! $g['own'] && ! $cohorts;

        return ['all' => $g['organization'], 'programs' => $g['programs'], 'cohorts' => $cohorts, 'assigned' => $g['assigned'], 'own' => $g['own'], 'none' => $none];
    }

    /** The program ids a program-scoped list may show, or null for every program of the organization */
    public static function programIds(User $user, string $permission): ?array
    {
        $scope = self::scopeOf($user, $permission);
        if ($scope['all']) {
            return null;
        }
        $ids = $scope['programs'];
        $organizationId = Features::organizationOf($user);
        if ($scope['own']) {
            $ids = array_merge($ids, Program::where('user_id', $user->id)->pluck('id')->map(fn ($id) => (int) $id)->all());
        }
        if ($scope['assigned']) {
            $ids = array_merge($ids, Program::whereIn('id', \App\Models\Programs\Rounds\ProgramRound::whereIn('id',
                \App\Models\Programs\Rounds\RoundReviewer::where('user_id', $user->id)->where('acceptance_status', 'accepted')->select('round_id'))
                ->select('program_id'))->pluck('id')->map(fn ($id) => (int) $id)->all());
        }
        // Only programs of the person's own organization, whatever the targets say
        return Program::whereIn('id', array_unique($ids))->get()->filter(fn (Program $p) => $p->organizationId() === $organizationId)
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * The programs the person works on, for the organization's program lists (Program::ofOrganization): null when any
     * program-work permission reaches the whole organization, else the programs its scopes reach (given programs,
     * programs they created, programs where they are an accepted Business Coach).
     *
     * @return list<int>|null
     */
    public static function teamProgramIds(User $user): ?array
    {
        $held = self::entitlements($user);
        if ($held['__owner'] ?? false) {
            return null;
        }
        $ids = [];
        $own = false;
        $assigned = false;
        foreach ($held as $permission => $g) {
            if (str_starts_with($permission, '__') || ! in_array(Catalog::moduleOf($permission), Catalog::TEAM_MODULES, true)) {
                continue;
            }
            if ($g['organization']) {
                return null;
            }
            $ids = array_merge($ids, $g['programs']);
            $own = $own || $g['own'];
            $assigned = $assigned || $g['assigned'];
        }
        if ($own) {
            $ids = array_merge($ids, Program::where('user_id', $user->id)->pluck('id')->map(fn ($id) => (int) $id)->all());
        }
        if ($assigned) {
            $ids = array_merge($ids, \App\Models\Programs\Rounds\ProgramRound::whereIn('id',
                \App\Models\Programs\Rounds\RoundReviewer::where('user_id', $user->id)->where('acceptance_status', 'accepted')->select('round_id'))
                ->pluck('program_id')->map(fn ($id) => (int) $id)->all());
        }

        return array_values(array_unique($ids));
    }

    /** The browser's copy: permission => where it reaches (it only hides; the server decides) */
    public static function forBrowser(User $user): array
    {
        $out = [];
        foreach (self::entitlements($user) as $permission => $g) {
            if (str_starts_with($permission, '__') || ! self::holds($user, $permission)) {
                continue;
            }
            $out[$permission] = array_values(array_filter([
                $g['organization'] ? 'organization' : null,
                $g['programs'] ? 'programs' : null,
                self::liveCohorts($user, $g) ? 'cohorts' : null,
                $g['assigned'] ? 'assigned' : null,
                $g['own'] ? 'own' : null,
            ]));
        }
        ksort($out);

        return $out;
    }

    /** permission => program ids, for permissions given for some programs only (the browser hides them elsewhere) */
    public static function programsForBrowser(User $user): array
    {
        $out = [];
        foreach (self::entitlements($user) as $permission => $g) {
            if (! str_starts_with($permission, '__') && ! $g['organization'] && $g['programs']) {
                $out[$permission] = array_values(array_map('intval', $g['programs']));
            }
        }
        ksort($out);

        return $out;
    }

    /** permission => cohort ids, for permissions given for some cohorts only (while Cohort Management is on) */
    public static function cohortsForBrowser(User $user): array
    {
        $out = [];
        foreach (self::entitlements($user) as $permission => $g) {
            if (str_starts_with($permission, '__') || $g['organization']) {
                continue;
            }
            $cohorts = self::liveCohorts($user, $g);
            if ($cohorts) {
                $out[$permission] = array_values(array_map('intval', $cohorts));
            }
        }
        ksort($out);

        return $out;
    }
}
