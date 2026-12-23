<?php

namespace App\Modules\Groups\Models;

use App\Models\Programs\Program;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A group conversation of an organization: a private group made by staff, or a program or cohort channel made by the
 * system from membership. organization_id, program_id and created_by place it for the access engine (Anchors).
 */
class MessageGroup extends Model
{
    use SoftDeletes;

    public const KINDS = ['private', 'program', 'cohort'];
    public const AUDIENCES = ['mixed', 'staff', 'participants', 'trainers'];
    public const POSTING = ['everyone', 'moderators'];
    public const STATUSES = ['active', 'archived'];

    protected $table = 'message_groups';

    protected $guarded = ['id'];

    protected $casts = [
        'archived_at' => 'datetime',
        'last_message_at' => 'datetime',
    ];

    public function members(): HasMany
    {
        return $this->hasMany(MessageGroupMember::class, 'group_id');
    }

    public function activeMembers(): HasMany
    {
        return $this->hasMany(MessageGroupMember::class, 'group_id')->whereNull('left_at');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(MessageGroupMessage::class, 'group_id');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function isChannel(): bool
    {
        return $this->kind !== 'private';
    }

    public function isArchived(): bool
    {
        return $this->status === 'archived';
    }

    public function announcementOnly(): bool
    {
        return $this->posting === 'moderators';
    }
}
