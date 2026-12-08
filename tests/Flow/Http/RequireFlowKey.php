<?php

namespace Tests\Flow\Http;

use Closure;
use Illuminate\Http\Request;

/** The simulator routes answer only with the sandbox key (X-Flow-Key) when one is configured (FLOW_TEST_KEY). */
class RequireFlowKey
{
    public function handle(Request $request, Closure $next)
    {
        $key = (string) config('flow_test.key', '');
        if ($key !== '' && ! hash_equals($key, (string) $request->header('X-Flow-Key'))) {
            return response()->json(['message' => 'Flow sandbox key required (X-Flow-Key).'], 403);
        }

        return $next($request);
    }
}
