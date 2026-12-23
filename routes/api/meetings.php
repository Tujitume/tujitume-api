<?php

/*
|--------------------------------------------------------------------------
| Shared Meetings (program expansion, Phase 10B)
|--------------------------------------------------------------------------
| Loaded ONLY by App\Modules\Meetings\MeetingsServiceProvider. Every route answers 404 unless the meetings platform
| switch is on (MEETINGS_MODULE_ENABLED); meetings linked to an organization's record also need the module on for that
| organization. The person's own meetings: the controller checks participants and team access levels. Today's routes
| (meetings, create-meeting, cancel-meeting, respond-meeting, schedules) stay in routes/api/v1/misc.php.
|
|   GET    /api/v1/meetings/{meeting}               one meeting with its people, linked record and the viewer's actions
|   PATCH  /api/v1/meetings/{meeting}               change (host)
|   POST   /api/v1/meetings/{meeting}/attendance    attended or missed (host, after the start)
|   GET    /api/v1/meetings/{meeting}/ics           calendar file
|   POST   /api/v1/meetings/{meeting}/share         post the meeting card in a chat
|   GET    /api/v1/meetings/linked/{type}/{id}      a record's meetings
*/

use App\Modules\Meetings\Http\Controllers\MeetingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:meetings,audience', 'access.gate'])
    ->prefix('api/v1/meetings')->group(function () {
        Route::get('linked/{type}/{id}', [MeetingController::class, 'linked'])->where('type', '[a-z][a-z0-9_]{0,39}')->whereNumber('id');
        Route::get('{meeting}', [MeetingController::class, 'show'])->whereNumber('meeting');
        Route::get('{meeting}/ics', [MeetingController::class, 'ics'])->whereNumber('meeting');

        Route::middleware('throttle:meetings-changes')->group(function () {
            Route::patch('{meeting}', [MeetingController::class, 'update'])->whereNumber('meeting');
            Route::post('{meeting}/attendance', [MeetingController::class, 'attendance'])->whereNumber('meeting');
            Route::post('{meeting}/share', [MeetingController::class, 'share'])->whereNumber('meeting');
        });
    });
