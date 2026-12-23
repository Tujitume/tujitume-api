<?php

namespace App\Modules\Mentorship\Support;

use App\Models\Auth\User;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundReviewer;
use Illuminate\Support\Collection;

/**
 * The coaches a mentorship milestone can name: the Business Coaches who accepted one of the program's rounds, internal
 * or external. A service provider (user type 3, added to a round as a third-party reviewer) is never a coach and never
 * opens the coach area.
 */
final class ProgramCoaches
{
    public const SERVICE_PROVIDER = 3;

    /** @return Collection<int, User> */
    public static function of(int $programId): Collection
    {
        $userIds = RoundReviewer::whereIn('round_id', ProgramRound::where('program_id', $programId)->select('id'))
            ->where('acceptance_status', 'accepted')
            ->distinct()->pluck('user_id');

        return User::whereIn('id', $userIds)
            ->where(fn ($q) => $q->whereNull('user_type_id')->orWhere('user_type_id', '!=', self::SERVICE_PROVIDER))
            ->orderBy('first_name')->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name', 'email', 'user_type_id', 'organization_id']);
    }

    public static function isCoachOf(int $programId, ?int $userId): bool
    {
        if (! $userId) {
            return false;
        }
        $user = User::find($userId);
        if (! $user || self::isServiceProvider($user)) {
            return false;
        }

        return RoundReviewer::whereIn('round_id', ProgramRound::where('program_id', $programId)->select('id'))
            ->where('user_id', $userId)->where('acceptance_status', 'accepted')->exists();
    }

    public static function isServiceProvider(?User $user): bool
    {
        return $user !== null && (int) $user->user_type_id === self::SERVICE_PROVIDER;
    }

    /** What the coach picker and the cards show */
    public static function summary(?User $user, ?int $programId = null): ?array
    {
        if (! $user) {
            return null;
        }

        return [
            'id' => (int) $user->id,
            'name' => MentorshipModule::personName($user),
            'email' => $user->email,
            'type' => (int) $user->user_type_id === 4 ? 'internal' : 'external',
        ];
    }
}
