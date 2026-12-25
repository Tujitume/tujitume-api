<?php

namespace App\Modules\Access\Http\Middleware;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\ProgramMilestone;
use App\Models\Programs\Rounds\ProgramRound;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\Catalog;
use App\Modules\Access\Features;
use App\Modules\Access\RouteMap;
use App\Service\Organization\OrganizationPermission;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * access.gate (A1): while the access engine is on for the person's organization, every program-organization route
 * needs its permission (config/access_routes.php). Routes for the person's own account, their own application or work
 * assigned to them by name pass to the controller, which checks the person, as before. A member whose membership
 * ended is refused everything. People outside a program organization's team, and every organization with the engine
 * off, are not touched here.
 *
 * A permission held only for some programs or cohorts reaches only those: when the route names a program, round,
 * application or milestone, that record must be one of them (D-120). Without this, a role given for one program
 * worked in every program whenever the person could see the others (a Viewer base role, for example).
 */
class AccessGate
{
    /** Route parameters that name a program record, and their model */
    private const ROUTE_RECORDS = [
        'program' => Program::class, 'program_id' => Program::class,
        'round' => ProgramRound::class, 'round_id' => ProgramRound::class,
        'application' => ProgramApplication::class, 'application_id' => ProgramApplication::class,
        'milestone' => ProgramMilestone::class,
    ];

    public function handle(Request $request, Closure $next): Response
    {
        return self::verdict($request) ?? $next($request);
    }

    /**
     * null when the request may go on, else the refusal. Also asked by OrganizationPermission::check (the program and
     * org.role middleware), so a mapped route is checked the same way whichever runs.
     */
    public static function verdict(Request $request): ?Response
    {
        $user = $request->user();
        if (! $user || ! Features::onFor($user)) {
            return null;
        }

        $entry = RouteMap::entryFor($request);
        if ($entry === null) {
            return null; // not a program organization route (business, capital, admin...)
        }

        $base = AccessEngine::baseRole($user);
        if ($base === null) {
            return null; // not on the team (as today: the controller decides)
        }
        if ($base === OrganizationPermission::NONE) {
            return $entry === '@public' ? null : OrganizationPermission::denied('Your access to this organization has been deactivated.');
        }
        if (RouteMap::isCategory($entry)) {
            return null;
        }
        if (AccessEngine::holds($user, $entry) && self::reachesRouteRecords($request, $user, $entry)) {
            return null;
        }

        $module = Catalog::moduleOf($entry);
        if (Catalog::isMoney($entry) || in_array($module, ['roles', 'team'], true)) {
            AccessAudit::refused($user, $entry, (string) RouteMap::keyOf($request));
        }

        return OrganizationPermission::denied();
    }

    /**
     * Held across the organization, or for work given by name or made by the person: the controller decides, as before
     * (a Business Coach's work is checked there, invitations included). Held only for some programs or cohorts: each
     * program record the route names must be one of them.
     */
    private static function reachesRouteRecords(Request $request, User $user, string $permission): bool
    {
        $g = AccessEngine::entitlements($user)[$permission] ?? null;
        if (! $g || $g['organization'] || $g['assigned'] || $g['own']) {
            return true;
        }
        foreach ($request->route()?->parameters() ?? [] as $name => $value) {
            $class = self::ROUTE_RECORDS[$name] ?? null;
            if ($class === null) {
                continue;
            }
            $record = $value instanceof $class ? $value
                : (is_scalar($value) && ctype_digit((string) $value) ? $class::query()->find((int) $value) : null);
            if ($record && ! AccessEngine::can($user, $permission, $record)) {
                return false;
            }
        }

        return true;
    }
}
