<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class StaffRate extends Model
{
    protected $table = 'commercial_staff_rates';

    protected $guarded = [];

    protected $casts = ['effective_from' => 'date', 'effective_to' => 'date', 'hourly_cost_micros' => 'integer'];
}
