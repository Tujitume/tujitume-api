<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class AiCostRate extends Model
{
    protected $table = 'commercial_ai_cost_rates';

    protected $guarded = [];

    protected $casts = ['effective_from' => 'date', 'effective_to' => 'date', 'is_free_tier' => 'boolean', 'unit_cost_micros_per_million' => 'integer'];
}
