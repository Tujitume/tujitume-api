<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class PlanTemplate extends Model
{
    protected $table = 'commercial_plan_templates';

    protected $guarded = [];

    protected $casts = ['definition' => 'array', 'active' => 'boolean'];
}
