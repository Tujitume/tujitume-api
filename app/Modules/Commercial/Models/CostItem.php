<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class CostItem extends Model
{
    protected $table = 'commercial_cost_items';

    protected $guarded = [];

    protected $casts = ['effective_from' => 'date', 'effective_to' => 'date', 'monthly_amount_micros' => 'integer'];
}
