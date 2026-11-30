<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class FxRate extends Model
{
    protected $table = 'commercial_fx_rates';

    protected $guarded = [];

    protected $casts = ['rate' => 'decimal:8', 'effective_at' => 'datetime'];
}
