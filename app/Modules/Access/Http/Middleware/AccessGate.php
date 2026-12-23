<?php

namespace App\Modules\Access\Http\Middleware;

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
 */
class AccessGate
{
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
        if (RouteMap::isCategory($entry) || AccessEngine::holds($user, $entry)) {
            return null;
        }

        $module = Catalog::moduleOf($entry);
        if (Catalog::isMoney($entry) || in_array($module, ['roles', 'team'], true)) {
            AccessAudit::refused($user, $entry, (string) RouteMap::keyOf($request));
        }

        return OrganizationPermission::denied();
    }
}
