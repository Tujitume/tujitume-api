<?php

namespace App\Modules\Library\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One file or URL an item had. A file version waits for its virus scan (pending_scan) and becomes current only when
 * clean (ready); infected or failed versions are never served. Old versions keep their files (the history).
 * On a published item covered by an approval template (D-081) a new version waits for approval (pending_approval) and
 * the current one keeps being served; rejected, returned or withdrawn (cancelled) versions never go live.
 */
class LibraryVersion extends Model
{
    public const STATUSES = ['pending_scan', 'ready', 'infected', 'failed', 'pending_approval', 'rejected', 'returned', 'cancelled'];

    protected $guarded = ['id'];

    protected $casts = ['number' => 'integer', 'size' => 'integer', 'stored_file_id' => 'integer', 'organization_id' => 'integer', 'restored_from' => 'integer'];

    public function item(): BelongsTo
    {
        return $this->belongsTo(LibraryItem::class, 'library_item_id');
    }

    public function isReady(): bool
    {
        return $this->status === 'ready';
    }
}
