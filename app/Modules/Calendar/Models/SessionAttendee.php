<?php

namespace App\Modules\Calendar\Models;

use App\Models\Auth\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A person a session's invitations resolve to, with their attendance. */
class SessionAttendee extends Model
{
    public const STATUSES = ['expected', 'present', 'late', 'absent', 'excused'];
    /** What staff and facilitators can set by hand */
    public const MARKS = ['present', 'late', 'absent', 'excused', 'expected'];
    public const METHODS = ['qr', 'manual', 'guest_link'];

    protected $table = 'calendar_session_attendees';

    protected $guarded = ['id'];

    protected $casts = [
        'checked_in_at' => 'datetime',
        'marked_at' => 'datetime',
    ];

    public function session(): BelongsTo
    {
        return $this->belongsTo(CalendarSession::class, 'session_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function attended(string $rule = 'attended'): bool
    {
        return $rule === 'present_only' ? $this->status === 'present' : in_array($this->status, ['present', 'late'], true);
    }

    /** One key per person: their account, else their application, else their email */
    public function identity(): string
    {
        if ($this->user_id) {
            return 'user:'.$this->user_id;
        }
        if ($this->application_id) {
            return 'application:'.$this->application_id;
        }

        return 'email:'.strtolower((string) $this->email);
    }
}
