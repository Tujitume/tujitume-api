<?php

namespace App\Modules\Delegation\Models;

use Illuminate\Database\Eloquent\Model;

/** An approval request chosen for a permanent transfer, and when it moved to the recipient. */
class DelegationTask extends Model
{
    protected $table = 'delegation_tasks';

    protected $guarded = ['id'];

    protected $casts = ['moved_at' => 'datetime'];
}
