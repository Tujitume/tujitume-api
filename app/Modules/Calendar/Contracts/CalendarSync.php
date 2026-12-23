<?php

namespace App\Modules\Calendar\Contracts;

use App\Modules\Calendar\Models\CalendarSession;

/**
 * Pushes sessions to an outside calendar (Google Calendar later, Q-18). Only used while config
 * calendar_module.google_sync is on; the shipped binding is NullCalendarSync (does nothing). A Google implementation
 * needs an OAuth client, the calendar.events scope and Google's app verification: not built.
 */
interface CalendarSync
{
    public function enabled(): bool;

    /** The session was published or changed (status, time, venue, link, attendees) */
    public function push(CalendarSession $session): void;

    /** The session was cancelled or deleted */
    public function remove(CalendarSession $session): void;
}
