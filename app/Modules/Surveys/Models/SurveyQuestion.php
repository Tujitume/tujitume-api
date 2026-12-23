<?php

namespace App\Modules\Surveys\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One question of a survey: a round question type, its text, options and their translations. */
class SurveyQuestion extends Model
{
    use QuestionText;

    protected $guarded = ['id'];

    protected $casts = [
        'options' => 'array',
        'translations' => 'array',
        'is_required' => 'boolean',
        'display_order' => 'integer',
    ];

    public function survey(): BelongsTo
    {
        return $this->belongsTo(Survey::class);
    }
}
