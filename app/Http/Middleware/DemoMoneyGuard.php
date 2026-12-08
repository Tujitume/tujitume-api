<?php

namespace App\Http\Middleware;

use App\Service\Demo\DemoMoney;
use Closure;
use Illuminate\Http\Request;

/**
 * While a 7-day demo account is signed in, no payment provider can be reached for the whole request (DemoMoney::enter):
 * LIPR points nowhere, its token is a dummy and Stripe refuses every call. Its wallets run on test money instead.
 */
class DemoMoneyGuard
{
    public function handle(Request $request, Closure $next)
    {
        // Switched back after the response, so a long-running worker never carries it into the next request
        // An invoice paid from its emailed link is real money for a real invoice, whoever is signed in on that browser
        // (a demo customer paying the first invoice of their full account)
        if (str_starts_with(trim($request->path(), '/'), 'api/v1/public/commercial/invoices/')) return $next($request);

        return DemoMoney::active() ? DemoMoney::run(fn () => $next($request)) : $next($request);
    }
}
