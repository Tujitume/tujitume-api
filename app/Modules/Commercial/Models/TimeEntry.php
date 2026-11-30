<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class TimeEntry extends Model
{
    protected $table = 'commercial_time_entries';

    protected $guarded = [];

    protected $casts = ['hours' => 'decimal:2', 'entry_date' => 'date', 'is_recurring_custom' => 'boolean'];
}
