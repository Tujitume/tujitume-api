<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class RateLine extends Model
{
    protected $table = 'commercial_credit_rate_lines';

    protected $guarded = [];

    protected $casts = ['credits_per_unit' => 'decimal:4', 'factor_used' => 'decimal:4', 'reference_loaded_cost_micros' => 'integer'];
}
