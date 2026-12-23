<?php

namespace App\Modules\Library\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Who an item is shared with: one audience (organization staff, a cohort, a program's participants, coaches or
 * trainers, a role, a person), or with effect "exclude" a person whose access was revoked. Matched at read time.
 */
class LibraryAudience extends Model
{
    public const ORGANIZATION = 'organization';
    public const COHORT = 'cohort';
    public const PARTICIPANTS = 'participants';
    public const COACHES = 'coaches';
    public const TRAINERS = 'trainers';
    public const ROLE = 'role';
    public const USER = 'user';

    public const TYPES = [self::ORGANIZATION, self::COHORT, self::PARTICIPANTS, self::COACHES, self::TRAINERS, self::ROLE, self::USER];

    /** Types whose target is required (a cohort, a role, a person); the program types take a program or none (every program) */
    public const NEEDS_TARGET = [self::COHORT, self::ROLE, self::USER];
    public const PROGRAM_TYPES = [self::PARTICIPANTS, self::COACHES, self::TRAINERS];

    protected $guarded = ['id'];

    protected $casts = ['target_id' => 'integer', 'organization_id' => 'integer', 'library_item_id' => 'integer'];

    public function item(): BelongsTo
    {
        return $this->belongsTo(LibraryItem::class, 'library_item_id');
    }

    public function isExclude(): bool
    {
        return $this->effect === 'exclude';
    }
}
