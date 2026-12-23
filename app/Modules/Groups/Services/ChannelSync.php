<?php

namespace App\Modules\Groups\Services;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\Modules;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Groups\Events\GroupActivity;
use App\Modules\Groups\Models\MessageGroup;
use App\Modules\Groups\Models\MessageGroupMember;
use App\Modules\Groups\Models\MessageGroupSettings;
use App\Modules\Groups\Support\GroupAccess;
use Illuminate\Support\Facades\DB;

/**
 * Program and cohort channels follow membership: a cohort channel holds the cohort's current members, a program
 * channel the current members of any of the program's cohorts. Joining adds, leaving removes (the CohortMembershipChanged
 * listener); sync() fills or tidies everything at once and can run any number of times. A staff member whose team
 * membership ended loses their staff rows (the AccessChanged listener).
 */
class ChannelSync
{
    public function __construct(private GroupService $groups)
    {
    }

    public function enabledFor(int $organizationId): bool
    {
        return Modules::on('groups', $organizationId) && CohortDirectory::ready() && MessageGroupSettings::for($organizationId)->auto_channels;
    }

    public function cohortChannel(int $organizationId, int $programId, int $cohortId, ?User $by = null): ?MessageGroup
    {
        $cohort = CohortDirectory::find($organizationId, $cohortId);
        if (! $cohort || (int) $cohort->program_id !== $programId) {
            return null;
        }

        return $this->channel($organizationId, 'cohort', 'cohort:'.$cohortId, $programId, $cohortId, (string) $cohort->name, $by);
    }

    public function programChannel(int $organizationId, int $programId, ?User $by = null): ?MessageGroup
    {
        $program = Program::find($programId);
        if (! $program || $program->organizationId() !== $organizationId) {
            return null;
        }

        return $this->channel($organizationId, 'program', 'program:'.$programId, $programId, null, (string) $program->program_title, $by);
    }

    private function channel(int $organizationId, string $kind, string $key, int $programId, ?int $cohortId, string $name, ?User $by): MessageGroup
    {
        $existing = MessageGroup::withTrashed()->where('channel_key', $key)->first();
        if ($existing) {
            return $existing;
        }
        try {
            $group = MessageGroup::create([
                'organization_id' => $organizationId,
                'program_id' => $programId,
                'cohort_id' => $cohortId,
                'kind' => $kind,
                'channel_key' => $key,
                'audience' => 'participants',
                'posting' => 'everyone',
                'status' => 'active',
                'name' => \Illuminate\Support\Str::limit($name !== '' ? $name : ucfirst($kind), 120, ''),
                'created_by' => $by?->id,
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // Made at the same moment by another request
            return MessageGroup::withTrashed()->where('channel_key', $key)->firstOrFail();
        }
        AccessAudit::log($organizationId, $by, 'group_created', 'message_group', (int) $group->id, $group->name, [
            'name' => ['old' => null, 'new' => $group->name],
            'kind' => ['old' => null, 'new' => $kind],
            'program_id' => ['old' => null, 'new' => $programId],
            'cohort_id' => ['old' => null, 'new' => $cohortId],
        ]);

        return $group;
    }

    /** CohortMembershipChanged "joined": into the cohort's channel and the program's */
    public function joined(int $organizationId, int $programId, int $cohortId, int $userId): void
    {
        if (! $this->enabledFor($organizationId) || ! CohortDirectory::isMember($cohortId, $userId)) {
            return;
        }
        $user = User::find($userId);
        if (! $user) {
            return;
        }
        foreach ([[$this->cohortChannel($organizationId, $programId, $cohortId), 'cohort'], [$this->programChannel($organizationId, $programId), 'program']] as [$group, $source]) {
            if ($group && ! $group->trashed()) {
                $before = MessageGroupMember::where('group_id', $group->id)->where('user_id', $userId)->whereNull('left_at')->exists();
                $this->groups->open($group, $user, 'member', 'participant', $source, null, false);
                if (! $before) {
                    GroupActivity::send((int) $group->id, 'members_changed');
                }
            }
        }
    }

    /** CohortMembershipChanged "left": out of the cohort's channel, and the program's when in none of its cohorts */
    public function left(int $organizationId, int $programId, int $cohortId, int $userId): void
    {
        $rows = MessageGroupMember::query()->whereNull('left_at')->where('user_id', $userId)->whereIn('source', ['cohort', 'program'])
            ->whereIn('group_id', MessageGroup::withTrashed()->where('organization_id', $organizationId)
                ->whereIn('channel_key', ['cohort:'.$cohortId, 'program:'.$programId])->select('id'))
            ->get();
        foreach ($rows as $row) {
            $group = MessageGroup::withTrashed()->find($row->group_id);
            if (! $group) {
                continue;
            }
            $still = $row->source === 'cohort'
                ? CohortDirectory::isMember($cohortId, $userId)
                : GroupAccess::inProgramCohort($userId, $programId, $organizationId);
            if (! $still) {
                $this->groups->removeMember(null, $group, $row, 'left_cohort', false);
            }
        }
    }

    /**
     * Every cohort and program channel of the organization, and their members, made right. Idempotent.
     *
     * @return array{channels_created:int, members_added:int, members_removed:int}
     */
    public function sync(int $organizationId, ?User $by = null): array
    {
        $stats = ['channels_created' => 0, 'members_added' => 0, 'members_removed' => 0];
        if (! $this->enabledFor($organizationId)) {
            return $stats;
        }
        foreach (GroupAccess::programIds($organizationId) as $programId) {
            $cohortIds = CohortDirectory::cohortIdsOfProgram($programId);
            if ($cohortIds === []) {
                continue;
            }
            $programMembers = [];
            foreach ($cohortIds as $cohortId) {
                $existed = MessageGroup::withTrashed()->where('channel_key', 'cohort:'.$cohortId)->exists();
                $channel = $this->cohortChannel($organizationId, $programId, $cohortId, $by);
                if (! $channel) {
                    continue;
                }
                $stats['channels_created'] += $existed ? 0 : 1;
                $members = CohortDirectory::memberUserIds($cohortId);
                $programMembers = array_merge($programMembers, $members);
                $this->reconcile($channel, $members, 'cohort', $stats);
            }
            $existed = MessageGroup::withTrashed()->where('channel_key', 'program:'.$programId)->exists();
            $channel = $this->programChannel($organizationId, $programId, $by);
            if ($channel) {
                $stats['channels_created'] += $existed ? 0 : 1;
                $this->reconcile($channel, array_values(array_unique($programMembers)), 'program', $stats);
            }
        }
        if (array_sum($stats) > 0) {
            AccessAudit::log($organizationId, $by, 'group_channels_synced', 'message_group', null, 'Program and cohort channels', [
                'channels_created' => ['old' => null, 'new' => $stats['channels_created']],
                'members_added' => ['old' => null, 'new' => $stats['members_added']],
                'members_removed' => ['old' => null, 'new' => $stats['members_removed']],
            ]);
        }

        return $stats;
    }

    /** One summary audit row for a sync, not one per person */
    private function reconcile(MessageGroup $channel, array $userIds, string $source, array &$stats): void
    {
        if ($channel->trashed()) {
            return;
        }
        $open = MessageGroupMember::where('group_id', $channel->id)->whereNull('left_at')->where('source', $source)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $add = array_values(array_diff($userIds, $open));
        $drop = array_values(array_diff($open, $userIds));
        $users = User::whereIn('id', $add ?: [0])->get();
        DB::transaction(function () use ($channel, $users, $drop, $source, &$stats) {
            foreach ($users as $user) {
                $row = MessageGroupMember::where('group_id', $channel->id)->where('user_id', $user->id)->first();
                if ($row && $row->isOpen()) {
                    continue; // already in by hand (staff helping to run it)
                }
                $this->groups->open($channel, $user, 'member', 'participant', $source, null, false, false);
                $stats['members_added']++;
            }
            if ($drop) {
                $stats['members_removed'] += MessageGroupMember::where('group_id', $channel->id)->whereNull('left_at')->where('source', $source)
                    ->whereIn('user_id', $drop)->update(['left_at' => now(), 'left_reason' => 'left_cohort']);
            }
        });
        if ($users->isNotEmpty() || $drop) {
            GroupActivity::send((int) $channel->id, 'members_changed');
        }
    }

    /** AccessChanged: close the person's staff rows in every organization where they are no longer on the team */
    public function staffAccessChanged(int $userId): int
    {
        $user = User::find($userId);
        $rows = MessageGroupMember::whereNull('left_at')->where('user_id', $userId)->where('member_type', 'staff')->get();
        $closed = 0;
        $owned = [];
        foreach ($rows as $row) {
            if ($user && GroupAccess::isStaff($user, (int) $row->organization_id)) {
                continue;
            }
            $group = MessageGroup::withTrashed()->find($row->group_id);
            if (! $group) {
                continue;
            }
            $this->groups->closeForAccess($group, $row, $user);
            if ($row->role === 'owner') {
                $owned[$group->id] = $group;
            }
            $closed++;
        }
        // A group whose owner went passes to its longest-serving staff moderator, else the organization's owner
        foreach ($owned as $group) {
            $this->groups->ensureOwner($group);
        }

        return $closed;
    }
}
