<?php

namespace App\Modules\Access\Http\Middleware;

use App\Modules\Access\Features;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * access.enabled: the access engine's own routes (roles, units, profiles, offboarding, ownership transfer) answer 404
 * unless the engine is on for the person's organization, so nothing new is reachable while the switch is off.
 */
class EnsureAccessEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Features::onFor($request->user())) {
            return response()->json(['success' => false, 'message' => 'Not found.'], 404);
        }

        return $next($request);
    }
}
