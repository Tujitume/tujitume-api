<?php

namespace App\Modules\AvenzaPayments;

use App\Models\Auth\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checks Avenza's key, then lets this one request act as the account that is paid. No sign-in token is made, so the key opens
 * these two addresses and nothing else in that account.
 */
class AvenzaKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) config('avenza_payments.key');
        if (strlen($key) < 32) {
            return response()->json(['message' => 'Not found.'], 404);
        }
        if (! hash_equals($key, (string) $request->bearerToken())) {
            Log::warning('Avenza payments: wrong key', ['ip' => $request->ip()]);

            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $wallet = (string) config('avenza_payments.wallet');
        $user = $wallet === '' ? null : User::whereKey(config('avenza_payments.user_id'))->where('lipr_wallet', $wallet)->first();
        if (! $user) {
            Log::error('Avenza payments: no user has this id and wallet; no prompt was sent', ['user_id' => config('avenza_payments.user_id'), 'wallet' => $wallet]);

            // 403: Avenza reads it as "no prompt was sent"
            return response()->json(['message' => 'The account to pay is not set up.'], 403);
        }

        Auth::shouldUse('sanctum');
        Auth::guard('sanctum')->setUser($user);

        return $next($request);
    }
}
