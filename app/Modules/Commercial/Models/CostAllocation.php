<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class CostAllocation extends Model
{
    protected $table = 'commercial_cost_allocations';

    protected $guarded = [];

    protected $casts = ['driver_values' => 'array', 'amount_micros' => 'integer'];
}
