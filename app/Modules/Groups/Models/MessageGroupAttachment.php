<?php

namespace App\Modules\Groups\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file shared in a group. The bytes are kept by SecureFiles (stored_file_id); status follows its virus scan:
 * pending_scan → clean | infected | failed. Downloads only when clean.
 */
class MessageGroupAttachment extends Model
{
    public const STATUSES = ['pending_scan', 'clean', 'infected', 'failed'];
    public const KINDS = ['image', 'video', 'document'];

    protected $table = 'message_group_attachments';

    protected $guarded = ['id'];

    protected $casts = ['size' => 'integer'];

    public function group(): BelongsTo
    {
        return $this->belongsTo(MessageGroup::class, 'group_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(MessageGroupMessage::class, 'message_id');
    }
}
