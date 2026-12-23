<?php

namespace App\Modules\Access;

/**
 * Every permission there is: `module.action`, given by a role with a scope. The list is fixed in code (it changes only
 * with the app), so roles store plain permission keys. See docs/program-expansion/PERMISSION_MATRIX.md section 3.
 */
final class Catalog
{
    public const SCOPE_ORGANIZATION = 'organization';
    /** Follows the assignment: the whole organization, or only the programs / cohorts it names */
    public const SCOPE_ASSIGNMENT = 'assignment';
    /** Only work given to the person by name (a coach's applications, an inspector's visit) */
    public const SCOPE_ASSIGNED = 'assigned';
    /** Only records the person created */
    public const SCOPE_OWN = 'own';

    public const SCOPES = [self::SCOPE_ORGANIZATION, self::SCOPE_ASSIGNMENT, self::SCOPE_ASSIGNED, self::SCOPE_OWN];

    /** How wide each scope reaches, to compare them (no self-escalation: you give only what you hold as wide or wider) */
    public const SCOPE_WIDTH = [self::SCOPE_ORGANIZATION => 3, self::SCOPE_ASSIGNMENT => 2, self::SCOPE_ASSIGNED => 1, self::SCOPE_OWN => 1];

    public const ACTIONS = [
        'view', 'create', 'edit', 'delete', 'approve', 'reject', 'export', 'invite', 'assign', 'publish',
        'score', 'pay', 'deposit', 'transfer', 'withdraw', 'configure', 'duplicate',
    ];

    /** Money actions: never given by accident, always audited */
    public const MONEY_ACTIONS = ['pay', 'deposit', 'transfer', 'withdraw'];

    /** module => actions that exist for it (the grid, PERMISSION_MATRIX.md 3.4) */
    public const GRID = [
        'programs' => ['view', 'create', 'edit', 'delete', 'export', 'publish', 'configure', 'duplicate'],
        'rounds' => ['view', 'create', 'edit', 'delete', 'assign', 'publish', 'configure'],
        'applications' => ['view', 'edit', 'approve', 'reject', 'export'],
        'reviews' => ['view', 'edit', 'delete', 'approve', 'reject', 'export', 'invite', 'assign', 'score'],
        'cohorts' => ['view', 'create', 'edit', 'delete', 'export', 'invite', 'assign'],
        'funding' => ['view', 'edit', 'delete', 'approve', 'reject', 'export', 'assign', 'pay', 'deposit', 'configure'],
        // Mentorship milestones (guide section 13): coach sessions instead of money; approve/reject the completion
        'mentorship' => ['view', 'create', 'edit', 'delete', 'approve', 'reject', 'export', 'assign'],
        'wallet' => ['view', 'export', 'deposit', 'transfer', 'withdraw'],
        'monitoring' => ['view', 'create', 'edit', 'delete', 'approve', 'reject', 'export', 'assign', 'publish'],
        'imports' => ['view', 'create', 'edit', 'delete'],
        'suppliers' => ['view', 'create', 'edit', 'delete', 'export', 'invite'],
        'providers' => ['view', 'create', 'edit', 'delete', 'export', 'invite', 'assign'],
        'calendar' => ['view', 'create', 'edit', 'delete', 'export', 'invite', 'assign', 'publish'],
        // Meetings booked in the organization's work: create = book, edit = change or cancel (guide section 13)
        'meetings' => ['view', 'create', 'edit'],
        'library' => ['view', 'create', 'edit', 'delete', 'approve', 'reject', 'export', 'assign', 'publish'],
        'messaging' => ['view', 'create', 'edit', 'delete', 'export'],
        'surveys' => ['view', 'create', 'edit', 'delete', 'export', 'publish', 'duplicate'],
        'approvals' => ['view', 'create', 'edit', 'delete'],
        'delegation' => ['view', 'create', 'edit', 'delete'],
        'reports' => ['view', 'export'],
        'team' => ['view', 'edit', 'delete', 'export', 'invite', 'assign'],
        'roles' => ['view', 'create', 'edit', 'delete', 'duplicate'],
        'audit' => ['view', 'export'],
        'settings' => ['view', 'edit'],
        'billing' => ['view', 'edit', 'approve', 'reject', 'pay'],
    ];

    /** Listed by the guide, not built: shown in the catalog without permissions (none left since mentorship, section 13) */
    public const NOT_BUILT = [];

    /**
     * Modules whose records sit inside a program (a program-scoped role reaches them only in its programs). The rest are
     * organization-wide (team, roles, audit, settings, billing, wallet, suppliers, providers, reports, approvals,
     * delegation): a "programs" assignment gives them nowhere, unless the permission's scope is "organization".
     */
    public const PROGRAM_MODULES = ['programs', 'rounds', 'applications', 'reviews', 'cohorts', 'funding', 'mentorship', 'monitoring', 'imports', 'calendar', 'library', 'messaging', 'surveys'];

    /** The permissions that make someone part of a program's team (ProgramAccess::owns with the engine on) */
    public const TEAM_MODULES = ['programs', 'rounds', 'applications', 'reviews', 'cohorts', 'funding', 'mentorship', 'monitoring'];

    /** Links between modules: giving roles to people needs the list of roles to choose from */
    public const LINKS = ['team.assign' => ['roles.view']];

    /**
     * What a permission needs to be usable: its module's "view" (nobody edits what they cannot see) and the links above.
     *
     * @return list<string>
     */
    public static function requires(string $permission): array
    {
        $needs = [];
        $view = self::moduleOf($permission).'.view';
        if ($permission !== $view && self::exists($view)) {
            $needs[] = $view;
        }

        return array_values(array_unique(array_merge($needs, self::LINKS[$permission] ?? [])));
    }

    /** @return list<string> every permission key, 147 */
    public static function permissions(): array
    {
        $all = [];
        foreach (self::GRID as $module => $actions) {
            foreach ($actions as $action) {
                $all[] = "{$module}.{$action}";
            }
        }

        return $all;
    }

    public static function exists(string $permission): bool
    {
        [$module, $action] = array_pad(explode('.', $permission, 2), 2, '');

        return in_array($action, self::GRID[$module] ?? [], true);
    }

    public static function moduleOf(string $permission): string
    {
        return explode('.', $permission, 2)[0];
    }

    public static function actionOf(string $permission): string
    {
        return explode('.', $permission, 2)[1] ?? '';
    }

    public static function isMoney(string $permission): bool
    {
        return in_array(self::actionOf($permission), self::MONEY_ACTIONS, true);
    }

    /** The catalog as the app shows it (labels are translated in the app by key) */
    public static function describe(): array
    {
        $modules = [];
        foreach (self::GRID as $module => $actions) {
            $modules[] = ['key' => $module, 'actions' => $actions, 'built' => true, 'program_module' => in_array($module, self::PROGRAM_MODULES, true)];
        }
        foreach (self::NOT_BUILT as $module) {
            $modules[] = ['key' => $module, 'actions' => [], 'built' => false, 'program_module' => false];
        }

        return [
            'modules' => $modules,
            'actions' => self::ACTIONS,
            'money_actions' => self::MONEY_ACTIONS,
            'scopes' => self::SCOPES,
            'requires' => array_filter(array_combine(self::permissions(), array_map([self::class, 'requires'], self::permissions()))),
            'permission_count' => count(self::permissions()),
        ];
    }
}
