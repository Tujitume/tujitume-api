<?php

namespace App\Modules\Calendar\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One choice of who is invited: a cohort, a round's applicants, an application, a person or a guest (name, email). */
class SessionParticipant extends Model
{
    public const KINDS = ['cohort', 'round', 'application', 'user', 'guest'];

    protected $table = 'calendar_session_participants';

    protected $guarded = ['id'];

    public function session(): BelongsTo
    {
        return $this->belongsTo(CalendarSession::class, 'session_id');
    }
}
