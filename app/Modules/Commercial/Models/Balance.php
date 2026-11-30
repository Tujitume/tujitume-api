<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class Balance extends Model
{
    protected $table = 'commercial_balances';

    protected $guarded = [];

    protected $casts = ['available' => 'decimal:4', 'reserved' => 'decimal:4', 'payg_credits' => 'decimal:4', 'payg_uninvoiced_credits' => 'decimal:4'];
}
