<?php

namespace App\Modules\Groups\Support;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundReviewer;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\Features;
use App\Modules\Access\Modules;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Groups\Models\MessageGroup;
use App\Modules\Groups\Models\MessageGroupMember;
use App\Service\Organization\OrganizationPermission;
use Illuminate\Support\Facades\DB;

/**
 * Who may be in a group, and is still. Every read and write asks liveMembership(): the member row must be open, the
 * group not deleted, the module on for the group's organization, and the reason the person is there must still
 * hold (an active team membership for staff, current cohort membership for channel members). So nothing leaks
 * between an access change and its event.
 */
final class GroupAccess
{
    /** The organization's owner or a team member whose membership has not ended */
    public static function isStaff(User $user, int $organizationId): bool
    {
        if (Features::organizationOf($user) !== $organizationId) {
            return false;
        }
        $base = AccessEngine::baseRole($user);

        return $base !== null && $base !== OrganizationPermission::NONE;
    }

    /**
     * How the person is connected to the organization: staff, participant (a cohort member, or an applicant to one of
     * its programs), coach (an accepted Business Coach of its rounds, or an external reviewer linked to it), trainer (a
     * service provider linked to it), or null (not connected: cannot be added).
     */
    public static function connectionOf(User $user, int $organizationId): ?string
    {
        if (self::isStaff($user, $organizationId)) {
            return 'staff';
        }
        if (in_array((int) $user->user_type_id, [4, 5], true)) {
            return null; // another organization's staff
        }
        $uid = (int) $user->id;
        $programIds = self::programIds($organizationId);
        if (CohortDirectory::cohortIdsOf($uid, $organizationId) !== []
            || ($programIds && ProgramApplication::where('user_id', $uid)->whereIn('program_id', $programIds)->where('status', '!=', 'draft')->exists())) {
            return 'participant';
        }
        if (((int) $user->user_type_id === 6 && (int) $user->organization_id === $organizationId)
            || ($programIds && RoundReviewer::where('user_id', $uid)->where('acceptance_status', 'accepted')
                ->whereIn('round_id', ProgramRound::whereIn('program_id', $programIds)->select('id'))->exists())) {
            return 'coach';
        }
        if (DB::table('organization_providers')->where('organization_id', $organizationId)->where('user_id', $uid)->exists()) {
            return 'trainer';
        }

        return null;
    }

    /** Can a person connected this way join a group for this audience? */
    public static function audienceTakes(string $audience, string $type): bool
    {
        return match ($audience) {
            'staff' => $type === 'staff',
            'participants' => in_array($type, ['staff', 'participant'], true),
            'trainers' => in_array($type, ['staff', 'coach', 'trainer'], true),
            default => true,
        };
    }

    /** @return list<int> the organization's programs (its own column, or made by its team before the column existed) */
    public static function programIds(int $organizationId): array
    {
        $members = User::where('organization_id', $organizationId)->pluck('id')
            ->push(Organization::whereKey($organizationId)->value('owner_user_id'))->filter()->unique()->values()->all();

        return Program::query()->where(fn ($q) => $q->where('organization_id', $organizationId)
            ->orWhere(fn ($n) => $n->whereNull('organization_id')->whereIn('user_id', $members ?: [0])))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public static function programBelongs(int $programId, int $organizationId): bool
    {
        $program = Program::find($programId);

        return $program !== null && $program->organizationId() === $organizationId;
    }

    /** The person's open, live row in the group, or null (then the group is "not found" for them) */
    public static function liveMembership(MessageGroup $group, User $user): ?MessageGroupMember
    {
        if ($group->trashed() || ! Modules::on('groups', (int) $group->organization_id)) {
            return null;
        }
        $row = MessageGroupMember::where('group_id', $group->id)->where('user_id', $user->id)->whereNull('left_at')->first();

        return $row && self::rowIsLive($row, $group, $user) ? $row : null;
    }

    /** The reason the person is in the group still holds */
    public static function rowIsLive(MessageGroupMember $row, MessageGroup $group, User $user): bool
    {
        if ($row->member_type === 'staff' && ! self::isStaff($user, (int) $group->organization_id)) {
            return false;
        }
        if ($row->source === 'cohort') {
            return $group->cohort_id && CohortDirectory::isMember((int) $group->cohort_id, (int) $user->id);
        }
        if ($row->source === 'program') {
            return $group->program_id && self::inProgramCohort((int) $user->id, (int) $group->program_id, (int) $group->organization_id);
        }

        return true;
    }

    public static function inProgramCohort(int $userId, int $programId, int $organizationId): bool
    {
        $mine = CohortDirectory::cohortIdsOf($userId, $organizationId);

        return $mine !== [] && array_intersect($mine, CohortDirectory::cohortIdsOfProgram($programId)) !== [];
    }

    /**
     * May a staff member do this to this group? The access engine's answer on the record (organization, the group's
     * program, own = created_by), plus the role's cohorts for a cohort's group.
     */
    public static function staffCan(User $user, string $permission, MessageGroup $group): bool
    {
        if (AccessEngine::can($user, $permission, $group)) {
            return true;
        }
        if ($group->cohort_id && AccessEngine::sameOrganization($user, $group)) {
            return in_array((int) $group->cohort_id, AccessEngine::scopeOf($user, $permission)['cohorts'], true);
        }

        return false;
    }

    /** Owners, moderators, and staff members of the group who hold messaging.edit on it */
    public static function moderates(MessageGroup $group, User $user, MessageGroupMember $row): bool
    {
        return $row->moderates() || ($row->member_type === 'staff' && self::staffCan($user, 'messaging.edit', $group));
    }

    /** Where the person's dashboard shows groups (notification links) */
    public static function pageFor(User $user): string
    {
        return match ((int) $user->user_type_id) {
            1 => 'dashboard.entrepreneur.groups',
            3 => 'dashboard.serviceProvider.groups',
            4 => 'dashboard.programOrg.groups',
            default => 'dashboard.businessCoach.groups',
        };
    }

    public static function personName(?User $user): string
    {
        if (! $user) {
            return '';
        }

        return $user->display_name ?: (trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: (string) $user->email);
    }
}
