<?php

namespace App\Modules\Surveys\Models;

use App\Models\Auth\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person asked to answer a survey (once per survey, or once per session for session feedback). This is the only
 * place the respondent's identity is kept for an anonymous survey: it says whether they answered, never what.
 */
class SurveyParticipant extends Model
{
    public const STATUSES = ['pending', 'in_progress', 'completed', 'removed'];

    public const SOURCES = ['program', 'cohort', 'role', 'user', 'session'];

    protected $guarded = ['id'];

    protected $hidden = ['draft'];

    protected $casts = [
        'draft' => 'encrypted:array',
        'invited_at' => 'datetime',
        'due_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_on' => 'date',
        'last_reminded_at' => 'datetime',
        'reminders_sent' => 'integer',
        'session_key' => 'integer',
    ];

    public function survey(): BelongsTo
    {
        return $this->belongsTo(Survey::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sessionId(): ?int
    {
        return $this->session_key ? (int) $this->session_key : null;
    }
}
