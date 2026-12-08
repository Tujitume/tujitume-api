<?php

namespace App\Service\Demo;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use Illuminate\Database\Eloquent\Builder;

/**
 * A 7-day demo is "a dead universe" (owner, 2026-12-07): what is made in it is never seen outside it, and a demo does not
 * reach into the real world either. Models whose rows belong to a person (events, services) use within() as a global
 * scope:
 *  - someone outside a demo (any real account, admin lists, visitors) never sees rows of demo people;
 *  - a demo's own people see the rows of their demo; with $onlyOwn they see nothing else (services: a demo books only
 *    its own sample services, so no real provider ever gets a booking or money from a demo).
 */
class DemoWorld
{
    /** The demo organization of whoever is acting, or null when they are not in a demo. */
    public static function actingDemo(): ?int
    {
        try {
            $me = auth()->user() ?? auth('sanctum')->user();
        } catch (\Throwable) {
            return null;
        }

        return $me && DemoMoney::isDemoUser($me) ? (int) $me->organization_id : null;
    }

    public static function within(Builder $query, string $ownerColumn = 'user_id', bool $onlyOwn = false): void
    {
        $column = $query->qualifyColumn($ownerColumn);
        $demo = self::actingDemo();
        $peopleOf = fn (int $organizationId) => User::query()->select('id')->where('organization_id', $organizationId);

        if ($demo && $onlyOwn) {
            $query->whereIn($column, $peopleOf($demo));

            return;
        }

        $demoPeople = User::query()->select('id')->whereIn('organization_id',
            Organization::query()->select('id')->where('is_trial', true));
        $query->where(function ($q) use ($column, $demoPeople, $demo, $peopleOf) {
            $q->whereNotIn($column, $demoPeople);
            if ($demo) $q->orWhereIn($column, $peopleOf($demo));
        });
    }

    /**
     * A round of a demo's program. Its applicants are made-up people, so the AI never reviews them (no tokens are spent
     * on a demo); the sample scores were written when the demo was made (DemoApplicants).
     */
    public static function isDemoRound(?\App\Models\Programs\Rounds\ProgramRound $round): bool
    {
        if (! $round) return false;
        $organizationId = \App\Models\Programs\Program::query()->whereKey($round->program_id)->value('organization_id');

        return $organizationId !== null && Organization::query()->whereKey($organizationId)->where('is_trial', true)->exists();
    }

    /** Rounds of demo programs, for queries that must leave them out. */
    public static function demoRoundIds(): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Models\Programs\Rounds\ProgramRound::query()->select('id')->whereIn('program_id',
            \App\Models\Programs\Program::query()->select('id')->whereIn('organization_id', Organization::query()->select('id')->where('is_trial', true)));
    }
}
