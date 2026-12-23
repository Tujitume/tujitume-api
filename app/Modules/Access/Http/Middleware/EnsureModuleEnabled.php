<?php

namespace App\Modules\Access\Http\Middleware;

use App\Modules\Access\Modules;
use App\Modules\Access\RouteMap;
use App\Service\Misc\ErrorLogService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * program.module:{module}[,audience]
 *
 *   team      (default) the organization's staff routes: 404 unless the module is on for the person's organization.
 *   audience  routes for people the organization shares things with (participants, coaches, external trainers): 404
 *             unless the module's platform switch is on; the controller shows only records of organizations where the
 *             module is on (Modules::on) and that were shared with the person.
 *
 * Fail closed: every route behind this middleware must be in the route permission map (RouteMap), or it is refused.
 * Put it before access.gate, which then checks the route's permission.
 */
class EnsureModuleEnabled
{
    public function handle(Request $request, Closure $next, string $module, string $mode = 'team'): Response
    {
        $on = $mode === 'audience' ? Modules::platformOn($module) : Modules::onFor($request->user(), $module);
        if (! $on) {
            return response()->json(['success' => false, 'message' => 'Not found.', 'errors' => ['code' => 'module_off']], 404);
        }
        if (RouteMap::entryFor($request) === null) {
            ErrorLogService::report(new \RuntimeException('Unmapped module route: '.RouteMap::keyOf($request)), ['module' => $module]);

            return response()->json(['success' => false, 'message' => 'You do not have permission to do this.', 'errors' => ['code' => 'unmapped']], 403);
        }

        return $next($request);
    }
}
