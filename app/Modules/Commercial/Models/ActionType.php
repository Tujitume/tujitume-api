<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class ActionType extends Model
{
    protected $table = 'commercial_action_types';

    protected $guarded = [];

    protected $casts = ['is_billable' => 'boolean', 'active' => 'boolean', 'reference_loaded_cost_micros' => 'integer'];
}
