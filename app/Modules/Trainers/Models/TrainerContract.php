<?php

namespace App\Modules\Trainers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A trainer's contract or fee (visible to staff with providers.edit, and to the trainer once not a draft) */
class TrainerContract extends Model
{
    use SoftDeletes;

    public const BASES = ['per_session', 'per_day', 'fixed'];

    public const STATUSES = ['draft', 'active', 'completed', 'cancelled'];

    protected $guarded = ['id'];

    protected $casts = [
        'starts_on' => 'date',
        'ends_on' => 'date',
    ];

    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Trainer::class);
    }
}
