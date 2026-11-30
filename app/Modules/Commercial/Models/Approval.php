<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;

class Approval extends Model
{
    protected $table = 'commercial_approvals';

    protected $guarded = [];

    protected $casts = ['violations' => 'array', 'decided_at' => 'datetime'];
}
