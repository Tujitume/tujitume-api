<?php

namespace App\Modules\Surveys\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A reusable question of the organization's question bank. */
class SurveyBankQuestion extends Model
{
    use QuestionText;
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'options' => 'array',
        'translations' => 'array',
        'is_required' => 'boolean',
        'times_used' => 'integer',
    ];
}
