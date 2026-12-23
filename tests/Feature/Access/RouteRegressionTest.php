<?php

namespace Tests\Feature\Access;

use App\Modules\Access\AccessEngine;
use App\Modules\Access\Catalog;
use App\Modules\Access\RouteMap;
use Illuminate\Routing\Route;

/**
 * Deny by default (every program-organization route has a permission in config/access_routes.php) and the role
 * regression: route by route, today's four roles pass the engine's route check exactly as they pass today's, except
 * the changes approved at Gate 1 and routes whose controller already refused them today.
 */
class RouteRegressionTest extends AccessTestCase
{
    private const CATEGORIES = ['@personal', '@applicant', '@assignee', '@public', '@shared', '@platform', '@other', '@test', '@dead', '@team'];

    /**
     * Route-level differences from today, each with its reason. "Refused in the controller" means the route check let
     * the role through today but the controller said no (PERMISSION_MATRIX.md / ROUTE_PERMISSIONS.md), so nobody
     * loses anything they could do.
     */
    private const EXPECTED = [
        'viewer GAINS GET api/v1/programs/rounds/{round}/questions' => 'Q-15 L1: viewers read round questions',
        'coach GAINS GET api/v1/programs/rounds/{round}/questions' => 'Q-15 L1, for rounds given to the coach (Q-14 b)',
        'editor GAINS DELETE api/v1/programs/rounds/{round}/questions/{question}' => 'Q-15 L2: both question deletes need rounds.edit',
        'editor GAINS DELETE api/v1/programs/{program}/email-templates/{event}' => 'Q-15 L4: resetting a template needs programs.edit',
        'editor LOSES POST api/v1/programs/imports/{import}/invite-coaches' => 'Q-15 L3: inviting coaches is reviews.invite',
        'editor LOSES POST api/v1/programs/organization-wallet/deposit' => 'refused in the controller today (Super Admins only)',
        'editor LOSES POST api/v1/programs/organization-wallet/deposit-status' => 'refused in the controller today (Super Admins only)',
        'editor LOSES POST api/v1/programs/organization-wallet/setup' => 'refused in the controller today (Super Admins only)',
        'editor LOSES POST api/v1/programs/organization-wallet/withdraw' => 'refused in the controller today (the owner only)',
        'editor LOSES POST api/v1/programs/organization-wallet/withdraw/code' => 'refused in the controller today (the owner only)',
        'editor LOSES POST api/v1/programs/wallets/{wallet}/move-back' => 'refused in the controller today (Super Admins only)',
        'editor LOSES POST api/v1/programs/wallets/{wallet}/transfer' => 'refused in the controller today (Super Admins only)',
        'editor LOSES POST api/v1/organizations/providers' => 'refused in the controller today (owner or Super Admin)',
        'editor LOSES GET api/v1/organizations/{organization}/reviewers' => 'refused in the controller today (Super Admin membership)',
        'viewer LOSES GET api/v1/organizations/{organization}/reviewers' => 'refused in the controller today (Super Admin membership)',
        'coach LOSES GET api/v1/organizations/{organization}/reviewers' => 'refused in the controller today (Super Admin membership)',
    ];

    /** Q-14 (b): a Business Coach keeps only work given to them; what goes is the organization's money, deal room and imports */
    private const COACH_LOSES_MODULES = ['funding', 'cohorts', 'imports', 'wallet'];

    /** Routes of the program organization: behind today's route check, the commercial organization group, or the engine's own */
    private function programOrganizationRoutes(): array
    {
        $keys = [];
        /** @var Route $route */
        foreach (app('router')->getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            $staff = in_array('program', $middleware, true) || in_array('commercial.org', $middleware, true)
                || collect($middleware)->contains(fn ($m) => is_string($m) && str_starts_with($m, 'org.role'))
                || str_starts_with($route->uri(), 'api/v1/access/')
                || collect($middleware)->contains(fn ($m) => is_string($m) && str_starts_with($m, 'program.module'));
            if (! $staff) {
                continue;
            }
            foreach ($route->methods() as $method) {
                if ($method !== 'HEAD') {
                    $keys[] = $method.' '.$route->uri();
                }
            }
        }

        return array_values(array_unique($keys));
    }

    public function test_every_program_organization_route_has_a_permission(): void
    {
        $routes = $this->programOrganizationRoutes();
        $this->assertGreaterThan(250, count($routes));
        $missing = array_values(array_filter($routes, fn ($key) => ! array_key_exists($key, RouteMap::all())));
        $this->assertSame([], $missing, 'Add these routes to config/access_routes.php (and ROUTE_PERMISSIONS.md)');
    }

    public function test_the_map_names_only_real_permissions(): void
    {
        foreach (RouteMap::all() as $route => $entry) {
            $this->assertTrue(Catalog::exists($entry) || in_array($entry, self::CATEGORIES, true), "{$route}: unknown permission {$entry}");
        }
    }

    public function test_todays_roles_keep_their_access_route_by_route(): void
    {
        $today = require __DIR__.'/fixtures/route_today.php';
        $people = [
            'viewer' => $this->member('viewer'),
            'editor' => $this->member('editor'),
            'coach' => $this->member('internal_reviewer'),
            'super_admin' => $this->member('super_admin'),
            'owner' => $this->orgUser,
        ];
        $passToday = [
            'all' => ['viewer', 'editor', 'coach', 'super_admin', 'owner'],
            'editor' => ['editor', 'super_admin', 'owner'],
            'review' => ['editor', 'coach', 'super_admin', 'owner'],
            'super_admin' => ['super_admin', 'owner'],
            'owner' => ['owner'],
        ];

        $differences = [];
        foreach ($today as $route => $level) {
            $entry = RouteMap::all()[$route] ?? null;
            $this->assertNotNull($entry, "{$route} is not in the map");
            if (RouteMap::isCategory($entry)) {
                continue; // the controller decides, as today
            }
            foreach ($people as $label => $user) {
                if ($level === 'owner' && $label !== 'owner') {
                    continue; // checked in the controller (their own account's KYC), whatever the route check says
                }
                $engine = AccessEngine::holds($user, $entry);
                $legacy = in_array($label, $passToday[$level], true);
                if ($engine !== $legacy) {
                    $differences[] = $label.' '.($engine ? 'GAINS' : 'LOSES').' '.$route;
                }
            }
        }

        $unexpected = array_values(array_filter($differences, function (string $d) {
            if (array_key_exists($d, self::EXPECTED)) {
                return false;
            }
            if (preg_match('/^coach LOSES (\S+ \S+)$/', $d, $m)) {
                return ! in_array(Catalog::moduleOf(RouteMap::all()[$m[1]]), self::COACH_LOSES_MODULES, true);
            }

            return true;
        }));
        $this->assertSame([], $unexpected, 'Differences from today that were not approved');

        // Nobody but the owner, Super Admins and Admins ever reaches the team, roles or audit routes
        foreach (['viewer', 'editor', 'coach'] as $label) {
            foreach (['team.view', 'team.assign', 'roles.create', 'audit.view', 'wallet.withdraw'] as $permission) {
                $this->assertFalse(AccessEngine::holds($people[$label], $permission), "{$label} holds {$permission}");
            }
        }
    }

    public function test_the_owner_holds_everything_and_an_ended_member_nothing(): void
    {
        foreach (Catalog::permissions() as $permission) {
            $this->assertTrue(AccessEngine::holds($this->orgUser, $permission), $permission);
        }
        $ended = $this->member('super_admin', 'revoked');
        $this->assertSame([], array_filter(array_keys(AccessEngine::entitlements($ended)), fn ($k) => ! str_starts_with($k, '__')));
    }
}
