<?php

namespace App\Modules\Commercial\Intake;

use App\Http\Middleware\DemoEnded;
use App\Models\Auth\User;
use App\Modules\Commercial\Support\OrgAccess;
use Illuminate\Support\Facades\Crypt;

/**
 * Short-lived access to the commercial request form only; it is never a dashboard/session token. For an ended demo, and
 * for an account opened by a request until its first invoice is paid (RequestOnly).
 */
class ExpiredDemoAccess
{
    private const HOURS = 24;

    public static function issue(?User $user): ?string
    {
        if (! $user || ! self::allowed($user) || ! OrgAccess::isAccountAdmin($user)) {
            return null;
        }

        return Crypt::encryptString(json_encode([
            'user_id' => $user->id,
            'organization_id' => $user->organization_id,
            'expires_at' => now()->addHours(self::HOURS)->timestamp,
            'purpose' => 'expired-demo-commercial-request',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The request the person was working on (pilot or proposal), newest first, so signing in takes them straight back
     * to it, outside the dashboard (owner, 2026-12-08). Null when they never started one.
     */
    public static function requestType(?User $user): ?string
    {
        if (! $user) return null;
        $lead = \App\Modules\Commercial\Models\Lead::where('account_user_id', $user->id)
            ->whereIn('source', array_values(RequestForm::SOURCES))->orderByDesc('updated_at')->orderByDesc('id')->first();

        return $lead ? RequestForm::typeOf($lead->source) : null;
    }

    public static function user(?string $token): ?User
    {
        if (! $token) {
            return null;
        }
        try {
            $data = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        if (($data['purpose'] ?? null) !== 'expired-demo-commercial-request'
            || (int) ($data['expires_at'] ?? 0) < now()->timestamp) {
            return null;
        }

        $user = User::find($data['user_id'] ?? 0);
        if (! $user || (int) $user->organization_id !== (int) ($data['organization_id'] ?? 0)
            || ! self::allowed($user) || ! OrgAccess::isAccountAdmin($user)) {
            return null;
        }

        return $user;
    }

    /** Who gets the request-only access: an ended demo, or an account opened by a request that has not paid yet */
    public static function allowed(User $user): bool
    {
        return DemoEnded::endedFor($user) || RequestOnly::forUser($user);
    }
}
