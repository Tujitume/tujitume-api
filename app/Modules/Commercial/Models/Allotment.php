<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class Allotment extends Model
{
    protected $table = 'commercial_credit_allotments';

    protected $guarded = [];

    protected $casts = ['credits_total' => 'decimal:4', 'credits_remaining' => 'decimal:4', 'valid_from' => 'datetime', 'expires_at' => 'datetime', 'expired_at' => 'datetime', 'rollover' => 'boolean', 'price_minor' => 'integer'];
}
