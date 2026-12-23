<?php

namespace App\Modules\Access;

/**
 * The locked system roles (Q-10). Super Admin, Editor, Viewer and Business Coach copy today's access
 * (PERMISSION_MATRIX.md section 4) with the changes approved at Gate 1:
 *   Q-09  Admin: everything a Super Admin can do, except withdrawing from the organization wallet and deleting programs
 *         (giving or taking Super Admin, editing Super Admins and ownership transfer are refused by the safeguards);
 *   Q-14  Business Coach: only the work assigned to them;
 *   Q-15  L1 viewers read round questions (rounds.view), L2 and L4 by the route map, L3 reviews.invite not for Editors;
 *   Q-16  the new modules: Editors everything but delete, Viewers view, Business Coaches nothing;
 *   D-014 exports follow view;
 *   section 13 (Phase 10): meetings (Editors book, change and cancel; Viewers view; coaches their own sessions) and
 *         mentorship (Editors everything but delete; Viewers view; coaches the milestones they coach). The new
 *         configure and duplicate actions go wherever the permission their routes used before was held.
 */
final class SystemRoles
{
    public const SUPER_ADMIN = 'super_admin';
    public const ADMIN = 'admin';
    public const EDITOR = 'editor';
    public const VIEWER = 'viewer';
    public const BUSINESS_COACH = 'business_coach';

    /** System role => today's team role it copies (organization_user_roles.role_id → roles.name) */
    public const LEGACY = [
        self::SUPER_ADMIN => 'super_admin',
        self::EDITOR => 'editor',
        self::VIEWER => 'viewer',
        self::BUSINESS_COACH => 'internal_reviewer',
    ];

    /** Roles only the owner and Super Admins may give, take, or change anyone holding them */
    public const PROTECTED = [self::SUPER_ADMIN];

    /** @return array<string, array{name:string, description:string, legacy:?string, permissions:array<string,string>}> */
    public static function all(): array
    {
        return [
            self::SUPER_ADMIN => [
                'name' => 'Super Admin',
                'description' => 'Everything in the organization, including the team, roles and money.',
                'legacy' => 'super_admin',
                'permissions' => self::organizationWide(Catalog::permissions()),
            ],
            self::ADMIN => [
                'name' => 'Admin',
                'description' => 'Everything a Super Admin can do, except Super Admin changes, ownership transfer, wallet withdrawals and deleting programs.',
                'legacy' => null,
                'permissions' => self::organizationWide(array_values(array_diff(Catalog::permissions(), ['wallet.withdraw', 'programs.delete']))),
            ],
            self::EDITOR => [
                'name' => 'Editor',
                'description' => 'Works on programs: view, create, edit, review and publish. Never deletes, and does not manage the team.',
                'legacy' => 'editor',
                'permissions' => self::organizationWide(self::withExports(self::editor())),
            ],
            self::VIEWER => [
                'name' => 'Viewer',
                'description' => 'Reads the organization\'s programs and their work. Changes nothing.',
                'legacy' => 'viewer',
                'permissions' => self::organizationWide(self::withExports(self::viewer())),
            ],
            self::BUSINESS_COACH => [
                'name' => 'Business Coach',
                'description' => 'Reviews and scores the applications assigned to them.',
                'legacy' => 'internal_reviewer',
                'permissions' => self::businessCoach(),
            ],
        ];
    }

    /** The system role of a team role name (super_admin, editor, viewer, internal_reviewer) */
    public static function forLegacy(?string $legacy): ?string
    {
        $key = array_search($legacy, self::LEGACY, true);

        return $key === false ? null : $key;
    }

    /**
     * The system role of a membership's role name as stored (roles.name), read the way the route check reads it:
     * "admin" and "superadmin" are Super Admins, an unknown name is a Viewer (the least access, never more).
     */
    public static function forMembershipRole(?string $name): string
    {
        $name = str_replace('-', '_', strtolower(trim((string) $name)));
        if ($name === 'admin' || $name === 'superadmin') {
            $name = 'super_admin';
        }

        return self::forLegacy($name) ?? self::VIEWER;
    }

    private static function editor(): array
    {
        return [
            'programs.view', 'programs.create', 'programs.edit', 'programs.publish', 'programs.configure', 'programs.duplicate',
            'rounds.view', 'rounds.create', 'rounds.edit', 'rounds.assign', 'rounds.publish', 'rounds.configure',
            'applications.view', 'applications.edit', 'applications.approve', 'applications.reject',
            'reviews.view', 'reviews.score', 'reviews.edit', 'reviews.assign', 'reviews.approve', 'reviews.reject',
            'cohorts.view', 'cohorts.create', 'cohorts.edit', 'cohorts.invite', 'cohorts.assign',
            'funding.view', 'funding.edit', 'funding.approve', 'funding.reject', 'funding.assign', 'funding.pay', 'funding.deposit', 'funding.configure',
            'mentorship.view', 'mentorship.create', 'mentorship.edit', 'mentorship.approve', 'mentorship.reject', 'mentorship.assign',
            'wallet.view',
            'monitoring.view', 'monitoring.create', 'monitoring.edit', 'monitoring.approve', 'monitoring.reject', 'monitoring.assign', 'monitoring.publish',
            'imports.view', 'imports.create', 'imports.edit',
            'suppliers.view', 'suppliers.create', 'suppliers.edit',
            'providers.view',
            'calendar.view', 'calendar.create', 'calendar.edit', 'calendar.publish', 'calendar.invite', 'calendar.assign',
            'meetings.view', 'meetings.create', 'meetings.edit',
            'library.view', 'library.create', 'library.edit', 'library.approve', 'library.reject', 'library.assign', 'library.publish',
            'messaging.view', 'messaging.create', 'messaging.edit',
            'surveys.view', 'surveys.create', 'surveys.edit', 'surveys.publish', 'surveys.duplicate',
            'reports.view',
            'settings.view',
            'billing.view',
        ];
    }

    private static function viewer(): array
    {
        return [
            'programs.view', 'rounds.view', 'applications.view', 'reviews.view', 'cohorts.view', 'funding.view', 'wallet.view',
            'mentorship.view', 'meetings.view',
            'monitoring.view', 'imports.view', 'suppliers.view', 'providers.view', 'calendar.view', 'library.view',
            'messaging.view', 'surveys.view', 'reports.view', 'settings.view', 'billing.view',
        ];
    }

    private static function businessCoach(): array
    {
        // Section 13: a coach sees the mentorship milestones they coach and books, changes and cancels their own sessions
        $assigned = ['programs.view', 'rounds.view', 'applications.view', 'reviews.view', 'reviews.export', 'reviews.score', 'monitoring.view', 'monitoring.export', 'mentorship.view', 'mentorship.export'];
        $organization = ['suppliers.view', 'suppliers.export', 'providers.view', 'providers.export', 'calendar.view', 'calendar.export', 'reports.view', 'reports.export', 'settings.view', 'billing.view', 'meetings.view', 'meetings.create', 'meetings.edit'];

        return array_fill_keys($assigned, Catalog::SCOPE_ASSIGNED) + array_fill_keys($organization, Catalog::SCOPE_ORGANIZATION);
    }

    /** D-014: any list a role can see, it can export */
    private static function withExports(array $permissions): array
    {
        foreach ($permissions as $permission) {
            $export = Catalog::moduleOf($permission).'.export';
            if (Catalog::actionOf($permission) === 'view' && Catalog::exists($export)) {
                $permissions[] = $export;
            }
        }

        return array_values(array_unique($permissions));
    }

    /** @return array<string,string> permission => organization */
    private static function organizationWide(array $permissions): array
    {
        return array_fill_keys($permissions, Catalog::SCOPE_ORGANIZATION);
    }
}
