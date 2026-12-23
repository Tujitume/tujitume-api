<?php

namespace App\Modules\Trainers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Work a trainer owes: they submit it, staff accept it or return it with a comment */
class TrainerDeliverable extends Model
{
    use SoftDeletes;

    public const STATUSES = ['pending', 'submitted', 'accepted', 'returned'];

    protected $guarded = ['id'];

    protected $casts = [
        'due_on' => 'date',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'reminded_at' => 'datetime',
    ];

    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Trainer::class);
    }

    /** Submitted by the end of its due date (no due date: on time) */
    public function onTime(): ?bool
    {
        if (! $this->submitted_at) {
            return null;
        }

        return ! $this->due_on || $this->submitted_at->lte($this->due_on->copy()->endOfDay());
    }
}
