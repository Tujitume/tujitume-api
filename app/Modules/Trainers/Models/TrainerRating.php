<?php

namespace App\Modules\Trainers\Models;

use Illuminate\Database\Eloquent\Model;

/** A participant's rating of a trainer for one session they attended (1 to 5, optional comment) */
class TrainerRating extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['rating' => 'integer'];
}
