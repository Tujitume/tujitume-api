<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class Reservation extends Model
{
    protected $table = 'commercial_credit_reservations';

    protected $guarded = [];

    protected $casts = ['credits' => 'decimal:4', 'expires_at' => 'datetime'];
}
