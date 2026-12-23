<?php

namespace App\Modules\Groups\Services;

use App\Models\Auth\User;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Groups\Events\GroupActivity;
use App\Modules\Groups\Models\MessageGroup;
use App\Modules\Groups\Models\MessageGroupMember;
use App\Modules\Groups\Models\MessageGroupSettings;
use App\Modules\Groups\Support\GroupAccess;
use App\Modules\Groups\Support\GroupNotifier;
use Illuminate\Support\Facades\DB;

/**
 * Managing groups: create, change, archive, restore, delete; members and their roles; the organization's settings.
 * Every change is audited with old and new values and the people it concerns are told.
 */
class GroupService
{
    private const FIELDS = ['name', 'description', 'audience', 'posting', 'program_id'];

    /**
     * @param array{name:string, description?:?string, audience?:string, posting?:string, program_id?:?int} $data
     * @param list<int> $memberIds
     * @param list<int> $moderatorIds
     */
    public function create(User $actor, int $organizationId, array $data, array $memberIds = [], array $moderatorIds = []): MessageGroup
    {
        $audience = $data['audience'] ?? 'mixed';
        // Check everyone before anything is written
        $people = $this->candidates($organizationId, $audience, array_merge($memberIds, $moderatorIds), [(int) $actor->id]);
        foreach ($moderatorIds as $id) {
            $this->assertCanModerate($people[(int) $id]['type'] ?? null, 'moderator_ids');
        }

        return DB::transaction(function () use ($actor, $organizationId, $data, $audience, $people, $moderatorIds) {
            $group = MessageGroup::create([
                'organization_id' => $organizationId,
                'program_id' => $data['program_id'] ?? null,
                'kind' => 'private',
                'audience' => $audience,
                'posting' => $data['posting'] ?? 'everyone',
                'status' => 'active',
                'name' => trim($data['name']),
                'description' => isset($data['description']) ? (trim((string) $data['description']) ?: null) : null,
                'created_by' => $actor->id,
            ]);
            AccessAudit::log($organizationId, $actor, 'group_created', 'message_group', (int) $group->id, $group->name, [
                'name' => ['old' => null, 'new' => $group->name],
                'kind' => ['old' => null, 'new' => $group->kind],
                'audience' => ['old' => null, 'new' => $group->audience],
                'posting' => ['old' => null, 'new' => $group->posting],
                'program_id' => ['old' => null, 'new' => $group->program_id ? (int) $group->program_id : null],
            ]);

            $this->open($group, $actor, 'owner', 'staff', 'manual', $actor, false);
            $moderators = array_map('intval', $moderatorIds);
            foreach ($people as $id => $person) {
                $this->open($group, $person['user'], in_array($id, $moderators, true) ? 'moderator' : 'member', $person['type'], 'manual', $actor, true);
            }

            return $group;
        });
    }

    public function update(User $actor, MessageGroup $group, array $data): MessageGroup
    {
        if (array_key_exists('audience', $data) && $data['audience'] !== $group->audience) {
            if ($group->isChannel()) {
                throw new AccessRefused('A channel\'s audience follows its program or cohort.', 'channel_locked', 422, ['errors' => ['audience' => ['A channel\'s audience cannot change.']]]);
            }
            // Everyone already in must fit the new audience
            $misfits = MessageGroupMember::where('group_id', $group->id)->whereNull('left_at')->get()
                ->filter(fn ($m) => ! GroupAccess::audienceTakes($data['audience'], $m->member_type))->count();
            if ($misfits > 0) {
                throw new AccessRefused('Some members do not fit this audience. Remove them first.', 'audience_mismatch', 422, ['errors' => ['audience' => ["{$misfits} member(s) do not fit this audience."]], 'misfits' => $misfits]);
            }
        }
        if (array_key_exists('program_id', $data) && $group->isChannel() && (int) $data['program_id'] !== (int) $group->program_id) {
            throw new AccessRefused('A channel\'s program cannot change.', 'channel_locked', 422, ['errors' => ['program_id' => ['A channel\'s program cannot change.']]]);
        }

        $old = $group->only(self::FIELDS);
        $group->fill(array_intersect_key([
            'name' => isset($data['name']) ? trim($data['name']) : null,
            'description' => array_key_exists('description', $data) ? (trim((string) $data['description']) ?: null) : null,
            'audience' => $data['audience'] ?? null,
            'posting' => $data['posting'] ?? null,
            'program_id' => $data['program_id'] ?? null,
        ], $data))->save();
        $changes = AccessAudit::diff($old, $group->only(self::FIELDS));
        // Opening a staff-only group to others: contacts written in it are hidden first (D-065). Only the count is kept.
        if ($old['audience'] === 'staff' && ! MessageService::keepsContacts($group)) {
            $changes['contacts_hidden'] = ['old' => null, 'new' => app(MessageService::class)->maskHistory($group)];
        }
        if ($changes) {
            AccessAudit::log((int) $group->organization_id, $actor, 'group_updated', 'message_group', (int) $group->id, $group->name, $changes);
            GroupActivity::send((int) $group->id, 'members_changed');
        }

        return $group;
    }

    public function archive(User $actor, MessageGroup $group): MessageGroup
    {
        if ($group->isArchived()) {
            return $group;
        }
        $group->update(['status' => 'archived', 'archived_at' => now(), 'archived_by' => $actor->id]);
        AccessAudit::log((int) $group->organization_id, $actor, 'group_archived', 'message_group', (int) $group->id, $group->name, [
            'status' => ['old' => 'active', 'new' => 'archived'],
        ]);
        GroupActivity::send((int) $group->id, 'members_changed');

        return $group;
    }

    public function restore(User $actor, MessageGroup $group): MessageGroup
    {
        if (! $group->isArchived()) {
            return $group;
        }
        $group->update(['status' => 'active', 'archived_at' => null, 'archived_by' => null]);
        AccessAudit::log((int) $group->organization_id, $actor, 'group_restored', 'message_group', (int) $group->id, $group->name, [
            'status' => ['old' => 'archived', 'new' => 'active'],
        ]);
        GroupActivity::send((int) $group->id, 'members_changed');

        return $group;
    }

    /** Hidden at once from everyone; its messages and files are purged later (groups:purge) */
    public function delete(User $actor, MessageGroup $group): void
    {
        if ($group->isChannel()) {
            throw new AccessRefused('Program and cohort channels are made from membership and would come back. Archive the channel, or switch automatic channels off.', 'channel_locked', 422);
        }
        DB::transaction(function () use ($actor, $group) {
            $members = MessageGroupMember::where('group_id', $group->id)->whereNull('left_at')->count();
            MessageGroupMember::where('group_id', $group->id)->whereNull('left_at')
                ->update(['left_at' => now(), 'left_reason' => 'group_deleted', 'removed_by' => $actor->id]);
            $group->delete();
            AccessAudit::log((int) $group->organization_id, $actor, 'group_deleted', 'message_group', (int) $group->id, $group->name, [
                'name' => ['old' => $group->name, 'new' => null],
                'members' => ['old' => $members, 'new' => 0],
            ]);
        });
        GroupActivity::send((int) $group->id, 'members_changed');
    }

    // ── Members ────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param list<int> $userIds
     * @return list<MessageGroupMember> the rows opened (people already in are skipped)
     */
    public function addMembers(User $actor, MessageGroup $group, array $userIds, string $role = 'member'): array
    {
        if ($group->isArchived()) {
            throw new AccessRefused('This group is archived. Restore it first.', 'group_archived', 422);
        }
        if ($role === 'owner') {
            throw new AccessRefused('Add people as members or moderators, then make one an owner.', 'invalid', 422, ['errors' => ['role' => ['Choose member or moderator.']]]);
        }
        $already = MessageGroupMember::where('group_id', $group->id)->whereNull('left_at')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $people = $this->candidates((int) $group->organization_id, $group->audience, $userIds, $already, $group);
        if ($group->isChannel()) {
            // Channels fill themselves from cohort membership: people are added by hand only to help run them
            foreach ($people as $person) {
                if ($person['type'] === 'participant') {
                    throw new AccessRefused('Participants join a channel through their cohort.', 'channel_locked', 422, ['errors' => ['user_ids' => ['Participants join a channel through their cohort.']]]);
                }
            }
        }
        if ($role === 'moderator') {
            foreach ($people as $person) {
                $this->assertCanModerate($person['type'], 'user_ids');
            }
        }
        $open = MessageGroupMember::where('group_id', $group->id)->whereNull('left_at')->count();
        if ($open + count($people) > (int) config('groups_module.max_group_size', 2000) && $group->kind === 'private') {
            throw new AccessRefused('A group can have at most '.(int) config('groups_module.max_group_size', 2000).' members.', 'limit', 422);
        }

        $rows = DB::transaction(function () use ($actor, $group, $people, $role) {
            $rows = [];
            foreach ($people as $person) {
                $rows[] = $this->open($group, $person['user'], $role, $person['type'], 'manual', $actor, true);
            }

            return $rows;
        });
        if ($rows) {
            GroupActivity::send((int) $group->id, 'members_changed');
        }

        return $rows;
    }

    public function changeRole(User $actor, MessageGroup $group, MessageGroupMember $row, string $role): MessageGroupMember
    {
        if ((int) $row->user_id === (int) $actor->id) {
            throw new AccessRefused('You cannot change your own role in a group.', 'self_change', 403);
        }
        if ($row->role === $role) {
            return $row;
        }
        if ($role === 'owner' && $row->member_type !== 'staff') {
            throw new AccessRefused('Only team members can own a group.', 'owner_staff_only', 422, ['errors' => ['role' => ['Only team members can own a group.']]]);
        }
        if ($role === 'moderator') {
            $this->assertCanModerate($row->member_type, 'role');
        }
        $this->assertNotLastOwner($group, $row);

        $old = $row->role;
        $row->update(['role' => $role]);
        AccessAudit::log((int) $group->organization_id, $actor, 'group_role_changed', 'group_member', (int) $row->id, $this->label($row, $group), [
            'role' => ['old' => $old, 'new' => $role],
        ]);
        GroupActivity::send((int) $group->id, 'members_changed');

        return $row;
    }

    public function removeMember(?User $actor, MessageGroup $group, MessageGroupMember $row, string $reason = 'removed', bool $notify = true): void
    {
        if (! $row->isOpen()) {
            return;
        }
        if ($reason === 'removed' || $reason === 'left') {
            $this->assertNotLastOwner($group, $row);
        }
        $row->update(['left_at' => now(), 'left_reason' => $reason, 'removed_by' => $actor?->id]);
        AccessAudit::log((int) $group->organization_id, $actor, 'group_member_removed', 'group_member', (int) $row->id, $this->label($row, $group), [
            'member' => ['old' => $row->role, 'new' => null],
            'reason' => ['old' => null, 'new' => $reason],
        ]);
        if ($notify && $reason === 'removed') {
            GroupNotifier::removed((int) $row->user_id, $actor, $group);
        }
        GroupActivity::send((int) $group->id, 'members_changed');
        // The owners left behind may all be gone already (offboarded before their event): never leave it ownerless
        if ($row->role === 'owner' && $reason !== 'group_deleted') {
            $this->ensureOwner($group);
        }
    }

    /**
     * Opens (or reopens) the person's row. Audited as group_member_added. $notify: tell them (people added by hand).
     */
    public function open(MessageGroup $group, User $user, string $role, string $type, string $source, ?User $actor, bool $notify, bool $audit = true): MessageGroupMember
    {
        $row = MessageGroupMember::where('group_id', $group->id)->where('user_id', $user->id)->first();
        if ($row && $row->isOpen()) {
            return $row;
        }
        $values = [
            'organization_id' => $group->organization_id,
            'role' => $role,
            'member_type' => $type,
            'source' => $source,
            'joined_at' => now(),
            'left_at' => null,
            'left_reason' => null,
            'removed_by' => null,
            'added_by' => $actor?->id,
            // A newcomer starts with everything before them read
            'last_read_message_id' => (int) \App\Modules\Groups\Models\MessageGroupMessage::where('group_id', $group->id)->max('id') ?: null,
            'last_read_at' => now(),
        ];
        if ($row) {
            $row->update($values);
        } else {
            $row = MessageGroupMember::create($values + ['group_id' => $group->id, 'user_id' => $user->id]);
        }
        if ($audit) {
            AccessAudit::log((int) $group->organization_id, $actor, 'group_member_added', 'group_member', (int) $row->id, $this->label($row, $group, $user), [
                'member' => ['old' => null, 'new' => $role],
                'member_type' => ['old' => null, 'new' => $type],
                'source' => ['old' => null, 'new' => $source],
            ]);
        }
        if ($notify && $actor && (int) $actor->id !== (int) $user->id) {
            GroupNotifier::added((int) $user->id, $actor, $group);
        }

        return $row;
    }

    // ── Settings ───────────────────────────────────────────────────────────────────────────────────────

    public function updateSettings(User $actor, int $organizationId, array $data): MessageGroupSettings
    {
        $settings = MessageGroupSettings::for($organizationId);
        $old = $settings->only(['retention_months', 'auto_channels', 'max_file_mb', 'allowed_kinds']);
        $settings->fill(array_intersect_key([
            'retention_months' => isset($data['retention_months']) ? (int) $data['retention_months'] : null,
            'auto_channels' => array_key_exists('auto_channels', $data) ? (bool) $data['auto_channels'] : null,
            'max_file_mb' => isset($data['max_file_mb']) ? (int) $data['max_file_mb'] : null,
            'allowed_kinds' => isset($data['allowed_kinds']) ? implode(',', array_values(array_unique($data['allowed_kinds']))) : null,
        ], $data));
        $settings->updated_by = $actor->id;
        $settings->save();

        $new = $settings->only(['retention_months', 'auto_channels', 'max_file_mb', 'allowed_kinds']);
        $changes = AccessAudit::diff($old, $new);
        if (isset($changes['retention_months'])) {
            AccessAudit::log($organizationId, $actor, 'group_retention_changed', 'group_settings', (int) $settings->id, 'Group retention', [
                'retention_months' => $changes['retention_months'],
            ]);
            unset($changes['retention_months']);
        }
        if ($changes) {
            AccessAudit::log($organizationId, $actor, 'group_settings_changed', 'group_settings', (int) $settings->id, 'Group settings', $changes);
        }

        return $settings;
    }

    // ── Rules ──────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Everyone must be connected to the organization and fit the audience.
     *
     * @return array<int, array{user:User, type:string}>
     */
    public function candidates(int $organizationId, string $audience, array $userIds, array $skip = [], ?MessageGroup $group = null): array
    {
        $ids = array_values(array_diff(array_unique(array_map('intval', $userIds)), $skip));
        if (count($ids) > (int) config('groups_module.max_group_size', 2000)) {
            throw new AccessRefused('Too many people at once.', 'limit', 422);
        }
        $users = User::whereIn('id', $ids ?: [0])->get()->keyBy('id');
        $out = [];
        $notConnected = [];
        $misfits = [];
        foreach ($ids as $id) {
            $user = $users->get($id);
            $type = $user ? GroupAccess::connectionOf($user, $organizationId) : null;
            if (! $type) {
                $notConnected[] = $id;
                continue;
            }
            if (! GroupAccess::audienceTakes($audience, $type)) {
                $misfits[] = $id;
                continue;
            }
            $out[$id] = ['user' => $user, 'type' => $type];
        }
        if ($notConnected) {
            throw new AccessRefused('Some people are not connected to your organization.', 'not_connected', 422, ['errors' => ['user_ids' => ['These people are not connected to your organization.']], 'user_ids' => $notConnected]);
        }
        if ($misfits) {
            throw new AccessRefused('Some people do not fit this group\'s audience.', 'audience_mismatch', 422, ['errors' => ['user_ids' => ['These people do not fit this group\'s audience.']], 'user_ids' => $misfits]);
        }

        return $out;
    }

    private function assertCanModerate(?string $type, string $field): void
    {
        if ($type === 'participant') {
            throw new AccessRefused('Participants cannot be moderators.', 'moderator_not_allowed', 422, ['errors' => [$field => ['Participants cannot be moderators.']]]);
        }
    }

    // ── Ownership ──────────────────────────────────────────────────────────────────────────────────────

    /**
     * A private group never stays without an owner. When no open owner can still use the group (their team membership
     * ended, they were offboarded or deactivated), ownership moves to the longest-serving moderator who is a live team
     * member (only staff own, D-062), else to the organization's owner, who is added if needed. Owners found dead are
     * closed first (access_ended). Audited as group_role_changed (reason owner_left) and the new owner is told.
     * Returns the new owner's row, or null when nothing had to change.
     */
    public function ensureOwner(MessageGroup $group): ?MessageGroupMember
    {
        if ($group->kind !== 'private' || $group->trashed()) {
            return null;
        }
        $organizationId = (int) $group->organization_id;
        $owners = MessageGroupMember::where('group_id', $group->id)->whereNull('left_at')->where('role', 'owner')->get();
        $users = User::whereIn('id', $owners->pluck('user_id'))->get()->keyBy('id');
        $live = $owners->filter(fn (MessageGroupMember $row) => ($user = $users->get($row->user_id)) && GroupAccess::rowIsLive($row, $group, $user));
        if ($live->isNotEmpty()) {
            return null;
        }
        foreach ($owners as $row) {
            $this->closeForAccess($group, $row, $users->get($row->user_id));
        }

        $moderators = MessageGroupMember::where('group_id', $group->id)->whereNull('left_at')->where('role', 'moderator')
            ->where('member_type', 'staff')->orderBy('joined_at')->orderBy('id')->get();
        $next = $moderators->first(fn (MessageGroupMember $row) => ($user = User::find($row->user_id)) && GroupAccess::rowIsLive($row, $group, $user));

        if (! $next) {
            $ownerId = (int) DB::table('organizations')->where('id', $organizationId)->value('owner_user_id');
            $orgOwner = $ownerId ? User::find($ownerId) : null;
            if (! $orgOwner || $owners->contains('user_id', $orgOwner->id)) {
                return null; // no usable organization owner (none on record, or they are the one who lost access)
            }
            $next = MessageGroupMember::where('group_id', $group->id)->where('user_id', $orgOwner->id)->whereNull('left_at')->first()
                ?? $this->open($group, $orgOwner, 'member', 'staff', 'manual', null, false);
        }

        $old = $next->role;
        $next->update(['role' => 'owner', 'member_type' => 'staff']);
        $user = User::find($next->user_id);
        AccessAudit::log($organizationId, null, 'group_role_changed', 'group_member', (int) $next->id, $this->label($next, $group, $user), [
            'role' => ['old' => $old, 'new' => 'owner'],
            'reason' => ['old' => null, 'new' => 'owner_left'],
        ]);
        GroupNotifier::ownerNow((int) $next->user_id, $group);
        GroupActivity::send((int) $group->id, 'members_changed');

        return $next;
    }

    /** Every private group of the organization checked for a live owner (nightly). Returns how many changed hands. */
    public function repairOwners(int $organizationId): int
    {
        $moved = 0;
        MessageGroup::where('organization_id', $organizationId)->where('kind', 'private')->orderBy('id')
            ->each(function (MessageGroup $group) use (&$moved) {
                $moved += $this->ensureOwner($group) ? 1 : 0;
            });

        return $moved;
    }

    /** Closes a staff row whose person can no longer use the group (audited as access_ended) */
    public function closeForAccess(MessageGroup $group, MessageGroupMember $row, ?User $user): void
    {
        if (! $row->isOpen()) {
            return;
        }
        $row->update(['left_at' => now(), 'left_reason' => 'access_ended']);
        AccessAudit::log((int) $row->organization_id, null, 'group_member_removed', 'group_member', (int) $row->id, GroupAccess::personName($user).' · '.$group->name, [
            'member' => ['old' => $row->role, 'new' => null],
            'reason' => ['old' => null, 'new' => 'access_ended'],
        ]);
        GroupActivity::send((int) $group->id, 'members_changed');
    }

    /** A private group always keeps an owner */
    private function assertNotLastOwner(MessageGroup $group, MessageGroupMember $row): void
    {
        if ($row->role !== 'owner' || $group->kind !== 'private') {
            return;
        }
        $owners = MessageGroupMember::where('group_id', $group->id)->whereNull('left_at')->where('role', 'owner')->lockForUpdate()->count();
        if ($owners <= 1) {
            throw new AccessRefused('A group needs at least one owner. Make someone else an owner first.', 'last_owner', 422);
        }
    }

    private function label(MessageGroupMember $row, MessageGroup $group, ?User $user = null): string
    {
        $user ??= User::find($row->user_id);

        return GroupAccess::personName($user).' · '.$group->name;
    }
}
