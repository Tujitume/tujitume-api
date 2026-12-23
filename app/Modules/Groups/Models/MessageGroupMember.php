<?php

namespace App\Modules\Groups\Models;

use App\Models\Auth\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A person's place in a group: their role, how they came in, what they have read, and whether they muted it. */
class MessageGroupMember extends Model
{
    public const ROLES = ['owner', 'moderator', 'member'];
    public const TYPES = ['staff', 'participant', 'coach', 'trainer'];
    public const SOURCES = ['manual', 'cohort', 'program'];

    protected $table = 'message_group_members';

    protected $guarded = ['id'];

    protected $casts = [
        'joined_at' => 'datetime',
        'left_at' => 'datetime',
        'last_read_at' => 'datetime',
        'muted_until' => 'datetime',
        'last_read_message_id' => 'integer',
    ];

    public function group(): BelongsTo
    {
        return $this->belongsTo(MessageGroup::class, 'group_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOpen(): bool
    {
        return $this->left_at === null;
    }

    public function isMuted(): bool
    {
        return $this->muted_until !== null && $this->muted_until->isFuture();
    }

    public function moderates(): bool
    {
        return in_array($this->role, ['owner', 'moderator'], true);
    }
}
