<?php

namespace App\Modules\Calendar\Contracts;

use App\Modules\Calendar\Models\CalendarSession;

/** The shipped CalendarSync: .ics files and email invitations only (Q-18) */
class NullCalendarSync implements CalendarSync
{
    public function enabled(): bool
    {
        return false;
    }

    public function push(CalendarSession $session): void
    {
    }

    public function remove(CalendarSession $session): void
    {
    }
}
