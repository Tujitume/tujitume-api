<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class AlertSent extends Model
{
    public $timestamps = false;

    protected $table = 'commercial_alerts_sent';

    protected $guarded = [];

    protected $casts = ['sent_at' => 'datetime'];
}
