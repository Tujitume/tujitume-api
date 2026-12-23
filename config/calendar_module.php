<?php

/*
|--------------------------------------------------------------------------
| Calendar module (program expansion, Phase 4)
|--------------------------------------------------------------------------
| The module's switch is in config/program_modules.php (CALENDAR_MODULE_ENABLED). These are its settings.
*/

return [
    // Q-18: calendar files (.ics) and email invitations first. Google Calendar sync needs a Google project and OAuth
    // credentials; until then this stays off and the sync is a no-op (App\Modules\Calendar\Contracts\CalendarSync).
    'google_sync' => (bool) env('CALENDAR_GOOGLE_SYNC', false),

    // Reminders sent before a session when it does not set its own (minutes before the start)
    'default_reminders' => [1440, 60],

    // Check-in window and lateness (minutes)
    'checkin' => [
        'opens_before' => 60,
        'late_after' => 10,
        'closes_after' => 30,
    ],

    // Attendance needed for completion when neither the cohort nor the program sets one (percent)
    'completion_min_percent' => 80,

    // The most people one session can invite
    'max_attendees' => 1000,
];
