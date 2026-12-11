<?php

namespace App\Service\Account;

use App\Models\Auth\User;
use App\Service\DemoRequests\DemoAccountHandoff;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * One sign-in for tujitume.com and business.tujitume.com (owner, 2026-12-11). The two sites are separate addresses,
 * so each keeps its own session; when one of them opens without a session it asks the other (a hidden page on that
 * address) and, if the person is signed in there, gets a one-time code for a session of its own.
 *
 *  issue()   a one-time code, good for one minute, from a signed-in session
 *  redeem()  the code becomes a new session of the same account, in the same "family" as the one that issued it
 *
 * A family is one sign-in spread over the two sites: the first session (from the password) and every session handed
 * on from it. Signing out on either site ends the whole family, so the person is signed out of both.
 */
class SignInHandoff
{
    public const CODE_SECONDS = 60;

    /** Name of a session handed on from session #<family>: "site:<family>". A password sign-in is named "main". */
    public const FAMILY_PREFIX = 'site:';

    /** @return string|null the code, or null when this session may not be handed on (an admin looking at a demo) */
    public function issue(PersonalAccessToken $token): ?string
    {
        if (str_starts_with((string) $token->name, DemoAccountHandoff::TOKEN_PREFIX)) {
            return null;
        }

        $code = Str::random(64);
        Cache::put(self::key($code), [
            'user_id' => $token->tokenable_id,
            'family' => self::familyOf($token),
        ], now()->addSeconds(self::CODE_SECONDS));

        return $code;
    }

    /** @return array{user: User, family: int}|null once per code */
    public function redeem(?string $code): ?array
    {
        if (! is_string($code) || strlen($code) !== 64) {
            return null;
        }

        $grant = Cache::pull(self::key($code));
        if (! is_array($grant)) {
            return null;
        }

        // The session it came from must still exist: a code issued just before signing out is worthless
        $origin = PersonalAccessToken::find($grant['family'] ?? 0);
        $user = User::find($grant['user_id'] ?? 0);
        if (! $user || ! $origin || (int) $origin->tokenable_id !== (int) $user->id) {
            return null;
        }

        return ['user' => $user, 'family' => (int) $grant['family']];
    }

    public function sessionFor(User $user, int $family): string
    {
        return $user->createToken(self::FAMILY_PREFIX.$family)->plainTextToken;
    }

    /** The first session of this token's family (its own id for a password sign-in) */
    public static function familyOf(PersonalAccessToken $token): int
    {
        $name = (string) $token->name;

        return str_starts_with($name, self::FAMILY_PREFIX) ? (int) substr($name, strlen(self::FAMILY_PREFIX)) : (int) $token->id;
    }

    /** Signing out: this session and every session of its family, on both sites. */
    public static function endFamily(PersonalAccessToken $token): void
    {
        $family = self::familyOf($token);

        PersonalAccessToken::query()
            ->where('tokenable_type', $token->tokenable_type)
            ->where('tokenable_id', $token->tokenable_id)
            ->where(fn ($q) => $q->whereKey($family)->orWhere('name', self::FAMILY_PREFIX.$family))
            ->delete();
        $token->delete();
    }

    private static function key(string $code): string
    {
        return 'sign_in_handoff:'.hash('sha256', $code);
    }
}
