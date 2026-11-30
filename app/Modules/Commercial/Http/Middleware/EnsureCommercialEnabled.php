<?php

namespace App\Modules\Commercial\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** commercial.enabled — every module route is a 404 while the module is switched off. */
class EnsureCommercialEnabled
{
    public function handle(Request $request, Closure $next)
    {
        if (! config('commercial.enabled')) abort(404);

        return $next($request);
    }
}
