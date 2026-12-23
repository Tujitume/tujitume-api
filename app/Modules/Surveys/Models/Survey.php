<?php

namespace App\Modules\Surveys\Models;

use App\Models\Programs\Program;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A survey (or a template, is_template). organization_id and program_id place it for the access engine (Anchors);
 * created_by is its creator ("own" scope).
 */
class Survey extends Model
{
    use SoftDeletes;

    public const STATUSES = ['draft', 'scheduled', 'open', 'closed', 'archived'];

    public const TRIGGERS = ['manual', 'before_program', 'after_session', 'mid_program', 'after_mentorship', 'program_completion', 'follow_up'];

    public const FOLLOW_UP_MONTHS = [3, 6, 12];

    public const PARTICIPATION = ['required', 'optional'];

    protected $guarded = ['id'];

    protected $casts = [
        'is_template' => 'boolean',
        'translations' => 'array',
        'languages' => 'array',
        'reminder_days' => 'array',
        'anonymous' => 'boolean',
        'consent_required' => 'boolean',
        'link_outcomes' => 'boolean',
        'anchor_date' => 'date',
        'opens_at' => 'datetime',
        'closes_at' => 'datetime',
        'published_at' => 'datetime',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
        'archived_at' => 'datetime',
        'follow_up_months' => 'integer',
        'respond_within_days' => 'integer',
        'responses_count' => 'integer',
        'responses_logged' => 'integer',
    ];

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(SurveyQuestion::class)->orderBy('display_order')->orderBy('id');
    }

    public function targets(): HasMany
    {
        return $this->hasMany(SurveyTarget::class);
    }

    public function participants(): HasMany
    {
        return $this->hasMany(SurveyParticipant::class);
    }

    public function responses(): HasMany
    {
        return $this->hasMany(SurveyResponse::class);
    }

    /** The languages a respondent can pick: English always first */
    public function offeredLanguages(): array
    {
        $languages = array_values(array_unique(array_merge(['en'], (array) ($this->languages ?? []))));

        return array_values(array_intersect($languages, \App\Modules\Surveys\Support\SurveyLanguages::all()));
    }

    /** Text in a language, falling back to English */
    public function text(string $field, string $language = 'en'): ?string
    {
        if ($language !== 'en') {
            $value = $this->translations[$language][$field] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return $this->{$field};
    }

    public function isPublished(): bool
    {
        return in_array($this->status, ['scheduled', 'open', 'closed'], true);
    }
}
