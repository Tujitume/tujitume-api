<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class AllocationRule extends Model
{
    protected $table = 'commercial_allocation_rules';

    protected $guarded = [];

    protected $casts = ['value' => 'decimal:6', 'effective_from' => 'date', 'effective_to' => 'date'];
}
