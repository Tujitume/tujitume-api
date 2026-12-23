<?php

namespace App\Modules\Trainers\Models;

use App\Models\Programs\Program;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A trainer given to a program, optionally one of its cohorts. program_id places it for the access engine. */
class TrainerAssignment extends Model
{
    public const ROLES = ['lead', 'co_facilitator', 'guest'];

    protected $guarded = ['id'];

    protected $casts = [
        'starts_on' => 'date',
        'ends_on' => 'date',
    ];

    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Trainer::class);
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }
}
