<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class PeriodClose extends Model
{
    protected $table = 'commercial_period_closes';

    protected $guarded = [];

    protected $casts = ['summary' => 'array'];
}
