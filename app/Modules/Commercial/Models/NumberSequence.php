<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class NumberSequence extends Model
{
    protected $table = 'commercial_number_sequences';

    protected $guarded = [];

    protected $casts = [];
}
