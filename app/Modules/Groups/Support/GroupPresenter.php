<?php

namespace App\Modules\Groups\Support;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Groups\Models\MessageGroup;
use App\Modules\Groups\Models\MessageGroupAttachment;
use App\Modules\Groups\Models\MessageGroupMember;
use App\Modules\Groups\Models\MessageGroupMention;
use App\Modules\Groups\Models\MessageGroupMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** The shapes the API answers with (docs: documentation/frontend/api/v1/programs/groups/) */
final class GroupPresenter
{
    public static function group(MessageGroup $group, ?User $viewer = null): array
    {
        $program = $group->program_id ? Program::find($group->program_id) : null;
        $cohort = $group->cohort_id ? CohortDirectory::find((int) $group->organization_id, $group->cohort_id) : null;
        $creator = $group->created_by ? User::find($group->created_by) : null;

        return [
            'id' => (int) $group->id,
            'kind' => $group->kind,
            'audience' => $group->audience,
            'posting' => $group->posting,
            'status' => $group->status,
            'name' => $group->name,
            'description' => $group->description,
            'program' => $program ? ['id' => (int) $program->id, 'title' => $program->program_title] : null,
            'cohort' => $cohort ? ['id' => (int) $cohort->id, 'name' => $cohort->name] : null,
            'created_by' => $creator ? ['id' => (int) $creator->id, 'name' => GroupAccess::personName($creator)] : null,
            'members_count' => MessageGroupMember::where('group_id', $group->id)->whereNull('left_at')->count(),
            'last_message_at' => $group->last_message_at?->toISOString(),
            'archived_at' => $group->archived_at?->toISOString(),
            'created_at' => $group->created_at?->toISOString(),
            'updated_at' => $group->updated_at?->toISOString(),
        ];
    }

    /** The group as one of its members sees it: their role, unread count, mute, what they may do */
    public static function forMember(MessageGroup $group, MessageGroupMember $row, User $viewer): array
    {
        $moderates = GroupAccess::moderates($group, $viewer, $row);
        $last = MessageGroupMessage::where('group_id', $group->id)->orderByDesc('id')->first();
        $unread = MessageGroupMessage::where('group_id', $group->id)->whereNull('removed_at')
            ->where('id', '>', (int) $row->last_read_message_id)->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $viewer->id))->count();
        $lastAuthor = $last?->user_id ? User::find($last->user_id) : null;

        return self::group($group, $viewer) + [
            'my' => [
                'member_id' => (int) $row->id,
                'role' => $row->role,
                'member_type' => $row->member_type,
                'source' => $row->source,
                'moderates' => $moderates,
                'can_post' => ! $group->isArchived() && (! $group->announcementOnly() || $moderates),
                'can_leave' => $group->kind === 'private' && $row->source === 'manual',
                'muted' => $row->isMuted(),
                'muted_until' => $row->isMuted() ? $row->muted_until?->toISOString() : null,
                'last_read_message_id' => $row->last_read_message_id ? (int) $row->last_read_message_id : null,
                'unread_count' => $unread,
            ],
            'last_message' => $last ? [
                'id' => (int) $last->id,
                'author' => $lastAuthor ? GroupAccess::personName($lastAuthor) : null,
                'preview' => $last->isRemoved() ? null : Str::limit(trim((string) $last->body), 120),
                'removed' => $last->isRemoved(),
                'has_attachments' => MessageGroupAttachment::where('message_id', $last->id)->exists(),
                'created_at' => $last->created_at?->toISOString(),
            ] : null,
        ];
    }

    /** @param bool $staffView staff managing the group also see email addresses */
    public static function member(MessageGroupMember $row, ?User $user, bool $staffView = false): array
    {
        return [
            'id' => (int) $row->id,
            'user' => $user ? array_filter([
                'id' => (int) $user->id,
                'name' => GroupAccess::personName($user),
                'image' => $user->image,
                'email' => $staffView ? $user->email : null,
            ], fn ($v) => $v !== null) : null,
            'role' => $row->role,
            'member_type' => $row->member_type,
            'source' => $row->source,
            'joined_at' => $row->joined_at?->toISOString(),
            'left_at' => $row->left_at?->toISOString(),
            'left_reason' => $row->left_reason,
            'last_read_message_id' => $row->last_read_message_id ? (int) $row->last_read_message_id : null,
            'last_read_at' => $row->last_read_at?->toISOString(),
        ];
    }

    /** @param Collection<int,MessageGroupMember> $members open rows of the group (read receipts) */
    public static function messages(Collection $messages, User $viewer, Collection $members): array
    {
        $ids = $messages->pluck('id')->all();
        $userIds = $messages->pluck('user_id')->merge($messages->pluck('pinned_by'))->filter()->unique()->all();
        $mentions = MessageGroupMention::whereIn('message_id', $ids ?: [0])->get()->groupBy('message_id');
        $userIds = array_unique(array_merge($userIds, MessageGroupMention::whereIn('message_id', $ids ?: [0])->pluck('user_id')->all()));
        $users = User::whereIn('id', $userIds ?: [0])->get(['id', 'first_name', 'last_name', 'display_name', 'email', 'image'])->keyBy('id');
        $attachments = MessageGroupAttachment::whereIn('message_id', $ids ?: [0])->orderBy('id')->get()->groupBy('message_id');
        $reads = $members->map(fn ($m) => [(int) $m->user_id, (int) $m->last_read_message_id])->all();

        return $messages->map(function (MessageGroupMessage $m) use ($viewer, $users, $mentions, $attachments, $reads) {
            $author = $m->user_id ? $users->get($m->user_id) : null;
            $removed = $m->isRemoved();
            $readCount = 0;
            foreach ($reads as [$uid, $last]) {
                if ($uid !== (int) $m->user_id && $last >= (int) $m->id) {
                    $readCount++;
                }
            }

            return [
                'id' => (int) $m->id,
                'group_id' => (int) $m->group_id,
                'parent_id' => $m->parent_id ? (int) $m->parent_id : null,
                'author' => $author ? ['id' => (int) $author->id, 'name' => GroupAccess::personName($author), 'image' => $author->image] : null,
                'is_mine' => (int) $m->user_id === (int) $viewer->id,
                'body' => $removed ? null : $m->body,
                'removed' => $removed,
                'removed_by_moderator' => $removed && $m->removed_by && (int) $m->removed_by !== (int) $m->user_id,
                'edited' => $m->edited_at !== null,
                'edited_at' => $m->edited_at?->toISOString(),
                'pinned' => $m->pinned_at !== null && ! $removed,
                'pinned_at' => $removed ? null : $m->pinned_at?->toISOString(),
                'pinned_by' => ! $removed && $m->pinned_by && ($p = $users->get($m->pinned_by)) ? ['id' => (int) $p->id, 'name' => GroupAccess::personName($p)] : null,
                'reply_count' => (int) $m->reply_count,
                'last_reply_at' => $m->last_reply_at?->toISOString(),
                'mentions' => $removed ? [] : ($mentions->get($m->id) ?? collect())->map(fn ($x) => ($u = $users->get($x->user_id))
                    ? ['id' => (int) $u->id, 'name' => GroupAccess::personName($u)] : null)->filter()->values()->all(),
                'attachments' => $removed ? [] : ($attachments->get($m->id) ?? collect())->map(fn ($a) => Attachments::payload($a))->values()->all(),
                'read_count' => $readCount,
                'created_at' => $m->created_at?->toISOString(),
            ];
        })->values()->all();
    }
}
