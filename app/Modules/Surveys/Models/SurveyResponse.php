<?php

namespace App\Modules\Surveys\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * The answers of one submission. Anonymous: no user_id, no application_id, no time (submitted_on is a day) and a
 * random key, so it cannot be put back in order against the participants who answered. Anonymous responses are
 * "released" to results and exports only in groups of 5, so comparing the results before and after one person
 * answers never shows that person's answers.
 */
class SurveyResponse extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'consent_given' => 'boolean',
        'released' => 'boolean',
        'submitted_on' => 'date',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $response) {
            $response->id ??= (string) Str::uuid();
        });
    }

    /** The responses results and exports may use: for an anonymous survey, the released ones only */
    public static function shownFor(Survey $survey): Builder
    {
        return static::query()->where('survey_id', $survey->id)->when($survey->anonymous, fn ($q) => $q->where('released', true));
    }

    public function answers(): HasMany
    {
        return $this->hasMany(SurveyAnswer::class, 'response_id');
    }
}
