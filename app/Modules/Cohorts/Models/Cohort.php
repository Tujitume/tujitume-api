<?php

namespace App\Modules\Cohorts\Models;

use App\Models\Programs\Program;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A group of a program's participants (Cohort Management, Phase 3). organization_id and program_id place it for the
 * access engine (Anchors); created_by is its creator ("own" scope).
 */
class Cohort extends Model
{
    use SoftDeletes;

    public const STATUSES = ['draft', 'active', 'completed', 'archived'];

    protected $guarded = ['id'];

    protected $casts = [
        'starts_on' => 'date',
        'ends_on' => 'date',
        'capacity' => 'integer',
    ];

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(CohortMember::class);
    }

    /** Members who have not left */
    public function activeMembers(): HasMany
    {
        return $this->hasMany(CohortMember::class)->whereNull('left_at');
    }
}
