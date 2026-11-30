<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class MeteringFailure extends Model
{
    protected $table = 'commercial_metering_failures';

    protected $guarded = [];

    protected $casts = ['payload' => 'array', 'resolved_at' => 'datetime'];
}
