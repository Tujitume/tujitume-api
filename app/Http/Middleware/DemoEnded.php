<?php

namespace App\Http\Middleware;

use App\Models\Organizations\Organization;
use Closure;
use Illuminate\Http\Request;

/**
 * Once a 7-day demo has reached its end (organizations.trial_expires_at), its people can do nothing more: every API call
 * is refused with code "demo_ended", at the exact moment, whether or not the cleanup (demo-trials:sweep, every 5 min)
 * has run yet, and also while the demo is kept for an open full-access sign-up link. Signing out and reading the demo's
 * status still work, so the app can say why. Public routes (sign-in, sign-up with the full-access link) are not affected.
 */
class DemoEnded
{
    public const CODE = 'demo_ended';
    public const MESSAGE = 'Your demo has ended, so it can no longer be used. Everything in it is being deleted. To keep using Tujitume, request a proposal or start a pilot from our website, or use the sign-up link we emailed you.';

    private const ALLOWED = ['api/v1/logout', 'api/v1/logout-all', 'api/v1/trial/status'];

    public function handle(Request $request, Closure $next)
    {
        // Only signed-in routes: public ones (sign-up with the full-access link, sign-in) work as for anyone, even
        // while the browser still sends the old demo token
        $signedIn = collect($request->route()?->gatherMiddleware() ?? [])->contains(fn ($m) => is_string($m) && str_starts_with($m, 'auth:sanctum'));
        // A demo whose customer paid for the full account is closed at once (the full account is made from the invoice page)
        if ($signedIn && ! in_array(trim($request->path(), '/'), self::ALLOWED, true) && ($paid = \App\Modules\Commercial\Intake\DemoPaid::invoiceFor($this->user($request)))) {
            return response()->json(\App\Modules\Commercial\Intake\DemoPaid::response($paid), 403);
        }

        if ($signedIn && ! in_array(trim($request->path(), '/'), self::ALLOWED, true) && self::endedFor($this->user($request))) {
            return response()->json(['message' => self::MESSAGE, 'code' => self::CODE,
                'proposal_access_token' => \App\Modules\Commercial\Intake\ExpiredDemoAccess::issue($this->user($request)),
                'request_type' => \App\Modules\Commercial\Intake\ExpiredDemoAccess::requestType($this->user($request))], 403);
        }

        // An account opened by a request, before its first invoice is paid (or after its 7-day trial ended unpaid): no
        // dashboard API (only its request)
        if ($signedIn && ! in_array(trim($request->path(), '/'), self::ALLOWED, true) && \App\Modules\Commercial\Intake\RequestOnly::forUser($this->user($request))) {
            $user = $this->user($request);

            return response()->json(['message' => \App\Modules\Commercial\Intake\RequestOnly::messageFor($user), 'code' => \App\Modules\Commercial\Intake\RequestOnly::CODE,
                'proposal_access_token' => \App\Modules\Commercial\Intake\ExpiredDemoAccess::issue($user),
                'request_type' => \App\Modules\Commercial\Intake\ExpiredDemoAccess::requestType($user) ?? 'proposal'], 403);
        }

        return $next($request);
    }

    /** True when the person belongs to a demo organization whose end has passed (or that no longer exists as a demo end). */
    public static function endedFor($user): bool
    {
        if (! $user || ! $user->organization_id) return false;
        $org = Organization::query()->select(['id', 'is_trial', 'trial_expires_at'])->whereKey($user->organization_id)->first();

        return $org && $org->is_trial && $org->trial_expires_at && now()->gte($org->trial_expires_at);
    }

    private function user(Request $request)
    {
        try {
            return $request->user() ?? auth('sanctum')->user();
        } catch (\Throwable) {
            return null;
        }
    }
}
