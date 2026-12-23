<?php

namespace App\Modules\Calendar\Models;

use Illuminate\Database\Eloquent\Model;

/** A reminder that went out (session, minutes before, the session's sequence): never sent twice. */
class SessionReminder extends Model
{
    protected $table = 'calendar_session_reminders';

    protected $guarded = ['id'];

    protected $casts = ['sent_at' => 'datetime'];
}
