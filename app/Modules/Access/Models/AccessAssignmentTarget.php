<?php

namespace App\Modules\Access\Models;

use Illuminate\Database\Eloquent\Model;

class AccessAssignmentTarget extends Model
{
    protected $table = 'access_assignment_targets';

    protected $guarded = ['id'];
}
