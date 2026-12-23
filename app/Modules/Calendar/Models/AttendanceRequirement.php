<?php

namespace App\Modules\Calendar\Models;

use Illuminate\Database\Eloquent\Model;

/** The attendance (percent) a participant needs for completion, for a program or one of its cohorts. */
class AttendanceRequirement extends Model
{
    protected $table = 'calendar_attendance_requirements';

    protected $guarded = ['id'];

    protected $casts = ['min_percent' => 'integer'];
}
