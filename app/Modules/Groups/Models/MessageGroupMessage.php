<?php

namespace App\Modules\Groups\Models;

use App\Models\Auth\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A message in a group. parent_id: the thread it replies to. removed_at: removed by its author or a moderator. */
class MessageGroupMessage extends Model
{
    protected $table = 'message_group_messages';

    protected $guarded = ['id'];

    protected $casts = [
        'edited_at' => 'datetime',
        'removed_at' => 'datetime',
        'body_wiped_at' => 'datetime',
        'pinned_at' => 'datetime',
        'last_reply_at' => 'datetime',
        'reply_count' => 'integer',
    ];

    public function group(): BelongsTo
    {
        return $this->belongsTo(MessageGroup::class, 'group_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(MessageGroupAttachment::class, 'message_id');
    }

    public function mentions(): HasMany
    {
        return $this->hasMany(MessageGroupMention::class, 'message_id');
    }

    public function isRemoved(): bool
    {
        return $this->removed_at !== null;
    }
}
