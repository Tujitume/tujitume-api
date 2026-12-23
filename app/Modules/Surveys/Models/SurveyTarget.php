<?php

namespace App\Modules\Surveys\Models;

use Illuminate\Database\Eloquent\Model;

/** Who a survey is for: a program (participants or applicants), a cohort, an access role, or one person. */
class SurveyTarget extends Model
{
    public const TYPES = ['program', 'cohort', 'role', 'user'];

    public const PROGRAM_AUDIENCES = ['participants', 'applicants'];

    protected $guarded = ['id'];

    protected $casts = ['target_id' => 'integer'];
}
