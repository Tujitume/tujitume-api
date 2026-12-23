<?php

namespace App\Modules\Library\Models;

use App\Models\Programs\Program;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One library resource. organization_id, program_id and created_by place it for the access engine (Anchors). The item
 * id never changes: replacing its file adds a version, so links to it keep working.
 */
class LibraryItem extends Model
{
    use SoftDeletes;

    public const TYPES = ['document', 'video', 'link', 'image', 'template', 'form', 'policy', 'training', 'recording', 'faq'];

    /** Types whose content may be a URL instead of a file */
    public const URL_TYPES = ['link', 'video', 'recording', 'training'];

    public const STATUSES = ['draft', 'pending_approval', 'scheduled', 'published', 'expired', 'archived'];

    protected $guarded = ['id'];

    protected $casts = [
        'organization_id' => 'integer',
        'program_id' => 'integer',
        'cohort_id' => 'integer',
        'folder_id' => 'integer',
        'category_id' => 'integer',
        'publish_at' => 'datetime',
        'expires_at' => 'datetime',
        'published_at' => 'datetime',
        'archived_at' => 'datetime',
        'allow_download' => 'boolean',
        'required_reading' => 'boolean',
        'requires_acknowledgement' => 'boolean',
        'ack_from_version' => 'integer',
        'version_count' => 'integer',
        'current_version_id' => 'integer',
        'created_by' => 'integer',
    ];

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(LibraryFolder::class, 'folder_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(LibraryCategory::class, 'category_id');
    }

    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(LibraryVersion::class, 'current_version_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(LibraryVersion::class, 'library_item_id');
    }

    public function audiences(): HasMany
    {
        return $this->hasMany(LibraryAudience::class, 'library_item_id');
    }

    public function tags(): HasMany
    {
        return $this->hasMany(LibraryItemTag::class, 'library_item_id');
    }

    /** The change waiting for approval (D-081): at most one per item */
    public function pendingChange(): HasOne
    {
        return $this->hasOne(LibraryChange::class, 'library_item_id')->where('status', LibraryChange::PENDING)->orderByDesc('id');
    }

    /** Live for its audience right now: published, its date reached, not expired (checked at read time) */
    public function isLive(): bool
    {
        $now = now();

        return $this->status === 'published'
            && ($this->publish_at === null || $this->publish_at->lte($now))
            && ($this->expires_at === null || $this->expires_at->gt($now));
    }

    public function scopeLive($query)
    {
        $now = now();

        return $query->where('status', 'published')
            ->where(fn ($q) => $q->whereNull('publish_at')->orWhere('publish_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now));
    }

    /** The current version number acknowledgements are compared with */
    public function currentNumber(): int
    {
        return (int) ($this->currentVersion?->number ?? 0);
    }
}
