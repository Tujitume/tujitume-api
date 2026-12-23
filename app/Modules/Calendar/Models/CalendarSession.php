<?php

namespace App\Modules\Calendar\Models;

use App\Models\Programs\Program;
use App\Models\Programs\Rounds\ProgramRound;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A meeting, training, workshop, interview... (Phase 4). organization_id, program_id and created_by place it for the
 * access engine (Anchors); the facilitator is the "assigned" person. starts_at / ends_at are UTC; timezone is the zone
 * the time was typed in.
 */
class CalendarSession extends Model
{
    use SoftDeletes;

    public const STATUSES = ['draft', 'scheduled', 'cancelled', 'completed'];
    public const FORMATS = ['physical', 'virtual', 'hybrid'];
    public const CHECKIN_METHODS = ['qr', 'manual', 'both'];
    public const COMPLETION_RULES = ['attended', 'present_only'];
    public const FACILITATOR_KINDS = ['team', 'provider'];

    protected $table = 'calendar_sessions';

    protected $guarded = ['id'];

    protected $hidden = ['checkin_nonce'];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'published_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'completed_at' => 'datetime',
        'attendance_required' => 'boolean',
        'reminders' => 'array',
        'latitude' => 'float',
        'longitude' => 'float',
        'capacity' => 'integer',
        'duration_minutes' => 'integer',
        'sequence' => 'integer',
    ];

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(ProgramRound::class, 'round_id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(SessionParticipant::class, 'session_id');
    }

    public function attendees(): HasMany
    {
        return $this->hasMany(SessionAttendee::class, 'session_id');
    }

    public function materials(): HasMany
    {
        return $this->hasMany(SessionMaterial::class, 'session_id')->orderBy('phase')->orderBy('position');
    }

    public function isPhysical(): bool
    {
        return in_array($this->format, ['physical', 'hybrid'], true);
    }

    public function isVirtual(): bool
    {
        return in_array($this->format, ['virtual', 'hybrid'], true);
    }

    /** Visible to the people invited: published and not deleted */
    public function isPublished(): bool
    {
        return in_array($this->status, ['scheduled', 'completed', 'cancelled'], true) && $this->published_at !== null;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['draft', 'scheduled'], true);
    }

    /** @return list<int> the cohorts this session invites */
    public function cohortIds(): array
    {
        return $this->participants()->where('kind', 'cohort')->pluck('cohort_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}
