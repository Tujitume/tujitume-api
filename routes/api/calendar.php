<?php

/*
|--------------------------------------------------------------------------
| Calendar, scheduling and attendance (program expansion, Phase 4)
|--------------------------------------------------------------------------
| Loaded ONLY by App\Modules\Calendar\CalendarServiceProvider. Staff routes answer 404 unless the calendar module is on
| for the person's organization; audience routes need its platform switch and show only sessions of organizations
| where it is on. Every route's permission is in app/Modules/Calendar/route_permissions.php.
|
|   /api/v1/calendar/...                   the organization's calendar, sessions, attendance, reports, round activity
|   /api/v1/my/calendar/...                participants (my sessions, check-in) and facilitators (register, QR)
|   /api/v1/calendar/guest-check-in/{t}    a guest invitee's personal check-in link (check-in only, Q-03)
*/

use App\Modules\Calendar\Http\Controllers\AttendanceController;
use App\Modules\Calendar\Http\Controllers\GuestCheckinController;
use App\Modules\Calendar\Http\Controllers\MyCalendarController;
use App\Modules\Calendar\Http\Controllers\RoundActivityController;
use App\Modules\Calendar\Http\Controllers\SessionController;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:calendar', 'access.gate'])
    ->prefix('api/v1/calendar')->group(function () {
        Route::get('options', [SessionController::class, 'options']);
        Route::get('facilitators', [SessionController::class, 'facilitators']);
        Route::get('sessions', [SessionController::class, 'index']);
        Route::get('upcoming', [SessionController::class, 'upcoming']);
        Route::get('sessions/{session}', [SessionController::class, 'show'])->whereNumber('session');
        Route::get('sessions/{session}/ics', [SessionController::class, 'ics'])->whereNumber('session');
        Route::get('sessions/{session}/attendance', [AttendanceController::class, 'register'])->whereNumber('session');
        Route::get('sessions/{session}/checkin-code', [SessionController::class, 'checkinCode'])->whereNumber('session');
        Route::get('reports/attendance', [AttendanceController::class, 'report']);
        Route::get('reports/attendance/export', [AttendanceController::class, 'export']);
        Route::get('cohorts/{cohort}/completion', [AttendanceController::class, 'completion']);
        Route::get('requirements', [AttendanceController::class, 'requirements']);
        Route::get('rounds/{round}/activity', [RoundActivityController::class, 'show']);

        Route::middleware('throttle:calendar-changes')->group(function () {
            Route::post('sessions/conflicts', [SessionController::class, 'conflicts']);
            Route::post('sessions', [SessionController::class, 'store']);
            Route::patch('sessions/{session}', [SessionController::class, 'update'])->whereNumber('session');
            Route::delete('sessions/{session}', [SessionController::class, 'destroy'])->whereNumber('session');
            Route::post('sessions/{session}/publish', [SessionController::class, 'publish'])->whereNumber('session');
            Route::post('sessions/{session}/reschedule', [SessionController::class, 'reschedule'])->whereNumber('session');
            Route::post('sessions/{session}/cancel', [SessionController::class, 'cancel'])->whereNumber('session');
            Route::post('sessions/{session}/complete', [SessionController::class, 'complete'])->whereNumber('session');
            Route::put('sessions/{session}/participants', [SessionController::class, 'participants'])->whereNumber('session');
            Route::post('sessions/{session}/invitations', [SessionController::class, 'invitations'])->whereNumber('session');
            Route::post('sessions/{session}/checkin-code/rotate', [SessionController::class, 'rotateCode'])->whereNumber('session');
            Route::patch('sessions/{session}/attendance', [AttendanceController::class, 'mark'])->whereNumber('session');
            Route::put('requirements', [AttendanceController::class, 'saveRequirement']);
            Route::put('rounds/{round}/activity', [RoundActivityController::class, 'update']);
        });
    });

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:calendar,audience', 'access.gate'])
    ->prefix('api/v1/my/calendar')->group(function () {
        Route::get('sessions', [MyCalendarController::class, 'index']);
        Route::get('sessions/{session}', [MyCalendarController::class, 'show']);
        Route::get('sessions/{session}/ics', [MyCalendarController::class, 'ics']);
        Route::get('sessions/{session}/attendance', [MyCalendarController::class, 'register']);
        Route::get('sessions/{session}/checkin-code', [MyCalendarController::class, 'checkinCode']);
        Route::middleware('throttle:calendar-checkin')->post('check-in', [MyCalendarController::class, 'checkIn']);
        Route::middleware('throttle:calendar-changes')->group(function () {
            Route::patch('sessions/{session}/attendance', [MyCalendarController::class, 'mark']);
            Route::post('sessions/{session}/complete', [MyCalendarController::class, 'complete']);
        });
    });

Route::middleware(['api', 'throttle:calendar-checkin', 'program.module:calendar,audience'])
    ->prefix('api/v1/calendar/guest-check-in')->group(function () {
        Route::get('{token}', [GuestCheckinController::class, 'show']);
        Route::post('{token}', [GuestCheckinController::class, 'store']);
    });
