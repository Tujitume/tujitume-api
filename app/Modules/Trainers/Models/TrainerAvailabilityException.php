<?php

namespace App\Modules\Trainers\Models;

use Illuminate\Database\Eloquent\Model;

/** A date that differs from the weekly slots: away all day, or available only between two times */
class TrainerAvailabilityException extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'date' => 'date',
        'available' => 'boolean',
    ];
}
