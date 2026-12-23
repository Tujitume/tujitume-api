<?php

namespace App\Modules\Library\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change to a published item's material content that waits for approval (D-081): its title or FAQ text (content),
 * a new file or link (version), or new audiences (audiences). The live item keeps serving the old content until the
 * change is approved; a rejected, returned or withdrawn change never goes live. One change waits per item at a time.
 */
class LibraryChange extends Model
{
    public const PENDING = 'pending_approval';

    public const STATUSES = ['pending_approval', 'approved', 'rejected', 'returned', 'cancelled'];

    public const KINDS = ['content', 'version', 'audiences'];

    protected $guarded = ['id'];

    protected $casts = [
        'payload' => 'array',
        'organization_id' => 'integer',
        'program_id' => 'integer',
        'library_item_id' => 'integer',
        'library_version_id' => 'integer',
        'approval_request_id' => 'integer',
        'decided_at' => 'datetime',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(LibraryItem::class, 'library_item_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(LibraryVersion::class, 'library_version_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }
}
