<?php

namespace App\Modules\Delegation\Models;

use Illuminate\Database\Eloquent\Model;

/** A program or cohort a delegation covers. */
class DelegationTarget extends Model
{
    protected $table = 'delegation_targets';

    protected $guarded = ['id'];
}
