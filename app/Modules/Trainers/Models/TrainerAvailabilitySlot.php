<?php

namespace App\Modules\Trainers\Models;

use Illuminate\Database\Eloquent\Model;

/** A weekly availability slot: ISO weekday (1 Monday ... 7 Sunday), HH:MM to HH:MM in the trainer's time zone */
class TrainerAvailabilitySlot extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['weekday' => 'integer'];
}
