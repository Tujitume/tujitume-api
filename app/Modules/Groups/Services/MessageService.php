<?php

namespace App\Modules\Groups\Services;

use App\Models\Auth\User;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Groups\Events\GroupActivity;
use App\Modules\Groups\Models\MessageGroup;
use App\Modules\Groups\Models\MessageGroupAttachment;
use App\Modules\Groups\Models\MessageGroupMember;
use App\Modules\Groups\Models\MessageGroupMention;
use App\Modules\Groups\Models\MessageGroupMessage;
use App\Modules\Groups\Support\Attachments;
use App\Modules\Groups\Support\GroupAccess;
use App\Modules\Groups\Support\GroupNotifier;
use App\Service\Validation\ContactMasker;
use App\Service\Validation\SpamWordChecker;
use Illuminate\Support\Facades\DB;

/**
 * Posting in a group: messages and replies (one thread level), mentions, attachments, edits, removal (a soft delete
 * shown as "message removed"), pins and read receipts. Callers have checked live membership. Message text never goes
 * to logs, audit values or broadcasts.
 */
class MessageService
{
    public function post(User $author, MessageGroup $group, MessageGroupMember $row, ?string $body, ?int $parentId, array $mentionIds, array $attachmentIds): MessageGroupMessage
    {
        $this->assertCanPost($group, $author, $row);
        $body = $this->clean($body, $group);
        $attachmentIds = array_values(array_unique(array_map('intval', $attachmentIds)));
        if ($body === '' && $attachmentIds === []) {
            throw new AccessRefused('Write a message or add a file.', 'invalid', 422, ['errors' => ['body' => ['Write a message or add a file.']]]);
        }
        if (count($attachmentIds) > (int) config('groups_module.max_attachments', 10)) {
            throw new AccessRefused('Too many files in one message.', 'invalid', 422, ['errors' => ['attachment_ids' => ['At most '.(int) config('groups_module.max_attachments', 10).' files.']]]);
        }

        $parent = null;
        if ($parentId) {
            $parent = MessageGroupMessage::where('group_id', $group->id)->find($parentId);
            if (! $parent) {
                throw new AccessRefused('Message not found.', 'not_found', 404);
            }
            // One thread level: a reply to a reply joins the first message's thread
            if ($parent->parent_id) {
                $parent = MessageGroupMessage::where('group_id', $group->id)->find($parent->parent_id) ?? $parent;
            }
            if ($parent->isRemoved()) {
                throw new AccessRefused('This message was removed.', 'message_removed', 422);
            }
        }

        $attachments = $attachmentIds ? MessageGroupAttachment::where('group_id', $group->id)->whereIn('id', $attachmentIds)->get() : collect();
        foreach ($attachmentIds as $id) {
            $a = $attachments->firstWhere('id', $id);
            if (! $a || (int) $a->uploaded_by !== (int) $author->id || $a->message_id) {
                throw new AccessRefused('File not found.', 'not_found', 404, ['errors' => ['attachment_ids' => ['A file is not yours to send, or was sent already.']]]);
            }
            if (in_array(Attachments::refresh($a)->status, ['infected', 'failed'], true)) {
                throw new AccessRefused('This file was blocked by the virus check.', 'file_blocked', 422, ['errors' => ['attachment_ids' => ['A file was blocked by the virus check.']]]);
            }
        }

        // Mentions: only people who are in the group now (others are dropped)
        $mentionIds = array_values(array_diff(array_unique(array_map('intval', $mentionIds)), [(int) $author->id]));
        $mentioned = $this->liveMembers($group, $mentionIds);

        $message = DB::transaction(function () use ($author, $group, $body, $parent, $attachments, $mentioned) {
            $message = MessageGroupMessage::create([
                'group_id' => $group->id,
                'organization_id' => $group->organization_id,
                'user_id' => $author->id,
                'parent_id' => $parent?->id,
                'body' => $body !== '' ? $body : null,
            ]);
            foreach ($attachments as $a) {
                $a->update(['message_id' => $message->id]);
            }
            foreach ($mentioned as $uid) {
                MessageGroupMention::create(['message_id' => $message->id, 'group_id' => $group->id, 'user_id' => $uid, 'created_at' => now()]);
            }
            if ($parent) {
                MessageGroupMessage::whereKey($parent->id)->update(['reply_count' => DB::raw('reply_count + 1'), 'last_reply_at' => now()]);
            }
            $group->forceFill(['last_message_at' => now()])->saveQuietly();
            // The author has read their own message
            MessageGroupMember::where('group_id', $group->id)->where('user_id', $author->id)->update(['last_read_message_id' => $message->id, 'last_read_at' => now()]);

            return $message;
        });

        GroupActivity::send((int) $group->id, 'message_posted', (int) $message->id, $parent ? (int) $parent->id : null, (int) $author->id);
        $this->notifyAfterPost($author, $group, $message, $parent, $mentioned);

        return $message;
    }

    public function edit(User $author, MessageGroup $group, MessageGroupMessage $message, string $body): MessageGroupMessage
    {
        if ((int) $message->user_id !== (int) $author->id) {
            throw new AccessRefused('Only the author can edit a message.', 'forbidden', 403);
        }
        if ($message->isRemoved()) {
            throw new AccessRefused('This message was removed.', 'message_removed', 422);
        }
        if ($group->isArchived()) {
            throw new AccessRefused('This group is archived.', 'group_archived', 422);
        }
        $body = $this->clean($body, $group);
        if ($body === '' && ! MessageGroupAttachment::where('message_id', $message->id)->exists()) {
            throw new AccessRefused('Write a message.', 'invalid', 422, ['errors' => ['body' => ['Write a message.']]]);
        }
        if ($body === (string) $message->body) {
            return $message;
        }
        $message->update(['body' => $body !== '' ? $body : null, 'edited_at' => now()]);
        GroupActivity::send((int) $group->id, 'message_edited', (int) $message->id, $message->parent_id ? (int) $message->parent_id : null, (int) $author->id);

        return $message;
    }

    /** A soft delete: the message shows as "message removed"; its body is wiped by the purge later */
    public function remove(User $actor, MessageGroup $group, MessageGroupMember $row, MessageGroupMessage $message): MessageGroupMessage
    {
        if ($message->isRemoved()) {
            return $message;
        }
        $mine = (int) $message->user_id === (int) $actor->id;
        $moderator = GroupAccess::moderates($group, $actor, $row);
        if (! $mine && ! $moderator) {
            throw new AccessRefused('Only the author or a moderator can remove a message.', 'forbidden', 403);
        }
        $message->update(['removed_at' => now(), 'removed_by' => $actor->id, 'pinned_at' => null, 'pinned_by' => null]);
        if ($message->parent_id) {
            MessageGroupMessage::whereKey($message->parent_id)->where('reply_count', '>', 0)->update(['reply_count' => DB::raw('reply_count - 1')]);
        }
        AccessAudit::log((int) $group->organization_id, $actor, 'group_message_deleted', 'group_message', (int) $message->id, $group->name, [
            'removed' => ['old' => false, 'new' => true],
            'by' => ['old' => null, 'new' => $mine ? 'author' : 'moderator'],
            'author_id' => ['old' => null, 'new' => $message->user_id ? (int) $message->user_id : null],
        ]);
        GroupActivity::send((int) $group->id, 'message_removed', (int) $message->id, $message->parent_id ? (int) $message->parent_id : null, (int) $actor->id);

        return $message;
    }

    public function pin(User $actor, MessageGroup $group, MessageGroupMember $row, MessageGroupMessage $message, bool $pin): MessageGroupMessage
    {
        if (! GroupAccess::moderates($group, $actor, $row)) {
            throw new AccessRefused('Only owners and moderators can pin messages.', 'forbidden', 403);
        }
        if ($group->isArchived()) {
            throw new AccessRefused('This group is archived.', 'group_archived', 422);
        }
        if ($message->isRemoved()) {
            throw new AccessRefused('This message was removed.', 'message_removed', 422);
        }
        if ($pin === ($message->pinned_at !== null)) {
            return $message;
        }
        if ($pin && MessageGroupMessage::where('group_id', $group->id)->whereNotNull('pinned_at')->whereNull('removed_at')->count() >= (int) config('groups_module.max_pins', 25)) {
            throw new AccessRefused('A group can pin at most '.(int) config('groups_module.max_pins', 25).' messages. Unpin one first.', 'limit', 422);
        }
        $message->update($pin ? ['pinned_at' => now(), 'pinned_by' => $actor->id] : ['pinned_at' => null, 'pinned_by' => null]);
        AccessAudit::log((int) $group->organization_id, $actor, $pin ? 'group_message_pinned' : 'group_message_unpinned', 'group_message', (int) $message->id, $group->name, [
            'pinned' => ['old' => ! $pin, 'new' => $pin],
        ]);
        GroupActivity::send((int) $group->id, $pin ? 'message_pinned' : 'message_unpinned', (int) $message->id, null, (int) $actor->id);

        return $message;
    }

    /** Read up to this message (never moves back) */
    public function markRead(User $reader, MessageGroup $group, MessageGroupMember $row, ?int $messageId): MessageGroupMember
    {
        $latest = (int) MessageGroupMessage::where('group_id', $group->id)->max('id');
        $upTo = $messageId ? min($messageId, $latest) : $latest;
        if ($upTo > (int) $row->last_read_message_id) {
            $row->update(['last_read_message_id' => $upTo, 'last_read_at' => now()]);
            GroupActivity::send((int) $group->id, 'read', $upTo, null, (int) $reader->id);
        }

        return $row;
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────────────────────

    public function assertCanPost(MessageGroup $group, User $user, MessageGroupMember $row): void
    {
        if ($group->isArchived()) {
            throw new AccessRefused('This group is archived. Messages can be read but not sent.', 'group_archived', 422);
        }
        if ($group->announcementOnly() && ! GroupAccess::moderates($group, $user, $row)) {
            throw new AccessRefused('Only owners and moderators post in this announcement channel.', 'announcement_only', 403);
        }
    }

    /**
     * Phone numbers and emails are hidden the same way as in one-to-one messages (ContactMasker, D-065), so nobody
     * collects others' contacts from a group. Only a staff-only group keeps them: everyone in it is the organization's
     * team. When such a group opens to others, its history is masked first (GroupService::update).
     */
    public static function keepsContacts(MessageGroup $group): bool
    {
        return $group->audience === 'staff';
    }

    /** Hides contacts in the stored messages of a group that no longer keeps them. Returns how many changed. */
    public function maskHistory(MessageGroup $group): int
    {
        $changed = 0;
        MessageGroupMessage::where('group_id', $group->id)->whereNotNull('body')->select(['id', 'body'])->orderBy('id')
            ->chunkById(500, function ($messages) use (&$changed) {
                foreach ($messages as $message) {
                    $masked = ContactMasker::mask((string) $message->body);
                    if ($masked !== (string) $message->body) {
                        MessageGroupMessage::whereKey($message->id)->update(['body' => $masked]);
                        $changed++;
                    }
                }
            });

        return $changed;
    }

    /** Trimmed, contacts hidden (unless the group keeps them), bad words masked, the length checked */
    private function clean(?string $body, MessageGroup $group): string
    {
        $body = trim(str_replace("\r\n", "\n", (string) $body));
        $max = (int) config('groups_module.max_message_length', 4000);
        if (strlen($body) > $max * 4 || \Illuminate\Support\Str::length($body) > $max) {
            throw new AccessRefused("A message can be at most {$max} characters.", 'too_long', 422, ['errors' => ['body' => ["At most {$max} characters."]]]);
        }
        if ($body === '') {
            return '';
        }
        if (! self::keepsContacts($group)) {
            $body = ContactMasker::mask($body);
        }
        try {
            return app(SpamWordChecker::class)->censorText($body);
        } catch (\Throwable) {
            return $body;
        }
    }

    /** @return list<int> the people among $userIds who are live members now */
    public function liveMembers(MessageGroup $group, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $rows = MessageGroupMember::where('group_id', $group->id)->whereNull('left_at')->whereIn('user_id', $userIds)->get();
        $users = User::whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');

        return $rows->filter(fn ($r) => ($u = $users->get($r->user_id)) && GroupAccess::rowIsLive($r, $group, $u))
            ->pluck('user_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * Mentions (even when muted), a reply to someone's message, and posts in announcement-only groups (not when muted).
     * One notice per person per message.
     */
    private function notifyAfterPost(User $author, MessageGroup $group, MessageGroupMessage $message, ?MessageGroupMessage $parent, array $mentioned): void
    {
        $told = [(int) $author->id => true];
        foreach ($mentioned as $uid) {
            GroupNotifier::mentioned($uid, $author, $group, $message->body);
            $told[$uid] = true;
        }
        $muted = MessageGroupMember::where('group_id', $group->id)->whereNull('left_at')->whereNotNull('muted_until')
            ->where('muted_until', '>', now())->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        if ($parent && $parent->user_id && ! isset($told[(int) $parent->user_id]) && ! in_array((int) $parent->user_id, $muted, true)
            && $this->liveMembers($group, [(int) $parent->user_id])) {
            GroupNotifier::replied((int) $parent->user_id, $author, $group);
            $told[(int) $parent->user_id] = true;
        }
        if ($group->announcementOnly() && ! $parent) {
            $ids = MessageGroupMember::where('group_id', $group->id)->whereNull('left_at')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
            foreach ($this->liveMembers($group, array_values(array_diff($ids, array_keys($told), $muted))) as $uid) {
                GroupNotifier::announced($uid, $author, $group);
            }
        }
    }
}
