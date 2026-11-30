<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class PilotReview extends Model
{
    protected $table = 'commercial_pilot_reviews';

    protected $guarded = [];

    protected $casts = ['due_at' => 'date', 'report' => 'array', 'completed_at' => 'datetime'];
}
