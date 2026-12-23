<?php

namespace App\Modules\Groups\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Something happened in a group, sent live to its members' open conversations (routes/channels.php: group.{id},
 * authorized by live membership). Ids only, never a message's text: the app reads it again through the API, which
 * checks membership. kind: message_posted | message_edited | message_removed | message_pinned | message_unpinned |
 * read | typing | members_changed.
 */
class GroupActivity implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public const KINDS = ['message_posted', 'message_edited', 'message_removed', 'message_pinned', 'message_unpinned', 'read', 'typing', 'members_changed'];

    public function __construct(
        public int $groupId,
        public string $kind,
        public ?int $messageId = null,
        public ?int $parentId = null,
        public ?int $userId = null,
        public ?string $name = null,
    ) {
    }

    public function broadcastAs(): string
    {
        return 'GroupActivity';
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('group.'.$this->groupId);
    }

    public function broadcastWith(): array
    {
        return [
            'group_id' => $this->groupId,
            'kind' => $this->kind,
            'message_id' => $this->messageId,
            'parent_id' => $this->parentId,
            'user_id' => $this->userId,
            'name' => $this->name,
            'at' => now()->toIso8601String(),
        ];
    }

    /** Best effort: the change is saved already, an unreachable websocket server must not fail the request */
    public static function send(int $groupId, string $kind, ?int $messageId = null, ?int $parentId = null, ?int $userId = null, ?string $name = null): void
    {
        try {
            event(new self($groupId, $kind, $messageId, $parentId, $userId, $name));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Group broadcast failed: '.$e->getMessage());
        }
    }
}
