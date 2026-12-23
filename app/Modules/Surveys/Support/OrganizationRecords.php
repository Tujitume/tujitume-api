<?php

namespace App\Modules\Surveys\Support;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundReviewer;
use App\Modules\Cohorts\Support\CohortDirectory;
use Illuminate\Support\Facades\DB;

/**
 * The organization's own records, the way surveys need them: its programs (programs.organization_id, or created by a
 * member while the column is empty, as Program::scopeOfOrganization), and whether a person is connected to it.
 */
final class OrganizationRecords
{
    /** @return list<int> */
    public static function memberIds(int $organizationId): array
    {
        return User::where('organization_id', $organizationId)->pluck('id')
            ->push(Organization::whereKey($organizationId)->value('owner_user_id'))
            ->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public static function programsQuery(int $organizationId)
    {
        $members = self::memberIds($organizationId);

        return Program::query()->where(fn ($q) => $q->where('programs.organization_id', $organizationId)
            ->orWhere(fn ($n) => $n->whereNull('programs.organization_id')->whereIn('programs.user_id', $members ?: [0])));
    }

    /** @return list<int> */
    public static function programIds(int $organizationId): array
    {
        return self::programsQuery($organizationId)->pluck('programs.id')->map(fn ($id) => (int) $id)->all();
    }

    /** The program, inside this organization only (another organization's program: null) */
    public static function program(int $organizationId, $programId): ?Program
    {
        if (! is_numeric($programId)) {
            return null;
        }
        $program = Program::find((int) $programId);

        return $program && $program->organizationId() === $organizationId ? $program : null;
    }

    /** An active team member or the owner */
    public static function isTeamMember(int $organizationId, int $userId): bool
    {
        return (int) Organization::whereKey($organizationId)->value('owner_user_id') === $userId
            || OrganizationUserRole::where('organization_id', $organizationId)->where('user_id', $userId)->where('status', 'active')->exists();
    }

    /**
     * Is the person connected to the organization: on its team, an applicant or participant of one of its programs, a
     * member of one of its cohorts, a Business Coach of one of its rounds, or one of its service providers?
     */
    public static function isConnected(int $organizationId, int $userId): bool
    {
        if (self::isTeamMember($organizationId, $userId)) {
            return true;
        }
        $programIds = self::programIds($organizationId) ?: [0];
        if (ProgramApplication::whereIn('program_id', $programIds)->where('user_id', $userId)->exists()) {
            return true;
        }
        if (CohortDirectory::cohortIdsOf($userId, $organizationId)) {
            return true;
        }
        if (RoundReviewer::where('user_id', $userId)->whereIn('round_id', ProgramRound::whereIn('program_id', $programIds)->select('id'))->exists()) {
            return true;
        }

        return DB::table('organization_providers')->where('organization_id', $organizationId)->where('user_id', $userId)->exists();
    }

    public static function personName(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->display_name ?: (string) $user->email);
    }
}
