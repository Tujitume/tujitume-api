<?php

namespace App\Modules\Calendar\Support;

use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionAttendee;
use Illuminate\Support\Str;

/**
 * Signed check-in tokens (never stored, never logged):
 *   session token  "{sessionId}.{signature}": the QR shown at the session; a signed-in invitee checks in with it.
 *   guest token    "g{attendeeId}.{signature}": a guest invitee's (no account) personal link, for check-in only (Q-03).
 * Both are signed with the app key and the session's nonce: rotating the nonce makes every old token useless.
 */
final class CheckinToken
{
    public static function newNonce(): string
    {
        return Str::random(40);
    }

    public static function forSession(CalendarSession $session): string
    {
        return $session->id.'.'.self::sign('session|'.$session->id.'|'.$session->checkin_nonce);
    }

    public static function forGuest(CalendarSession $session, SessionAttendee $attendee): string
    {
        return 'g'.$attendee->id.'.'.self::sign('guest|'.$session->id.'|'.$attendee->id.'|'.$session->checkin_nonce);
    }

    /** The session id the token claims (checked with verifySession once the session is loaded) */
    public static function sessionIdOf(string $token): ?int
    {
        return preg_match('/^(\d{1,12})\.[A-Za-z0-9_-]{20,}$/', $token, $m) ? (int) $m[1] : null;
    }

    public static function attendeeIdOf(string $token): ?int
    {
        return preg_match('/^g(\d{1,12})\.[A-Za-z0-9_-]{20,}$/', $token, $m) ? (int) $m[1] : null;
    }

    public static function verifySession(CalendarSession $session, string $token): bool
    {
        return hash_equals(self::forSession($session), $token);
    }

    public static function verifyGuest(CalendarSession $session, SessionAttendee $attendee, string $token): bool
    {
        return hash_equals(self::forGuest($session, $attendee), $token);
    }

    private static function sign(string $payload): string
    {
        $key = (string) config('app.key');

        return rtrim(strtr(base64_encode(hash_hmac('sha256', 'calendar-checkin|'.$payload, $key, true)), '+/', '-_'), '=');
    }
}
