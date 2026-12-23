<?php

/*
|--------------------------------------------------------------------------
| Group messaging and file sharing (program expansion, Phase 7)
|--------------------------------------------------------------------------
| Loaded ONLY by App\Modules\Groups\GroupsServiceProvider. Every route answers 404 unless the module is on
| (program.module:groups), and every route is in app/Modules/Groups/route_permissions.php.
|
|   /api/v1/groups...      staff: manage the organization's groups, members, settings, channels (messaging.*)
|   /api/v1/my/groups...   every member (participants, coaches, trainers, staff): read and post in their groups
*/

use App\Modules\Groups\Http\Controllers\GroupController;
use App\Modules\Groups\Http\Controllers\MyGroupController;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:groups', 'access.gate'])
    ->prefix('api/v1/groups')->group(function () {
        Route::get('/', [GroupController::class, 'index']);
        Route::get('people', [GroupController::class, 'people']);
        Route::get('settings', [GroupController::class, 'settings']);
        Route::get('{group}', [GroupController::class, 'show'])->whereNumber('group');
        Route::get('{group}/members', [GroupController::class, 'members'])->whereNumber('group');

        Route::middleware('throttle:groups-changes')->group(function () {
            Route::post('/', [GroupController::class, 'store']);
            Route::patch('settings', [GroupController::class, 'updateSettings']);
            Route::post('channels/sync', [GroupController::class, 'syncChannels']);
            Route::patch('{group}', [GroupController::class, 'update'])->whereNumber('group');
            Route::post('{group}/archive', [GroupController::class, 'archive'])->whereNumber('group');
            Route::post('{group}/restore', [GroupController::class, 'restore'])->whereNumber('group');
            Route::delete('{group}', [GroupController::class, 'destroy'])->whereNumber('group');
            Route::post('{group}/members', [GroupController::class, 'addMembers'])->whereNumber('group');
            Route::patch('{group}/members/{member}', [GroupController::class, 'updateMember'])->whereNumber('group');
            Route::delete('{group}/members/{member}', [GroupController::class, 'removeMember'])->whereNumber('group');
        });
    });

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:groups,audience', 'access.gate'])
    ->prefix('api/v1/my/groups')->group(function () {
        Route::get('/', [MyGroupController::class, 'index']);
        Route::get('search', [MyGroupController::class, 'search']);
        Route::get('{group}', [MyGroupController::class, 'show'])->whereNumber('group');
        Route::get('{group}/messages', [MyGroupController::class, 'messages'])->whereNumber('group');
        Route::get('{group}/messages/{message}/thread', [MyGroupController::class, 'thread'])->whereNumber('group');
        Route::get('{group}/messages/{message}/reads', [MyGroupController::class, 'reads'])->whereNumber('group');
        Route::get('{group}/files', [MyGroupController::class, 'files'])->whereNumber('group');
        Route::get('{group}/attachments/{attachment}', [MyGroupController::class, 'download'])->whereNumber('group');
        Route::post('{group}/read', [MyGroupController::class, 'read'])->whereNumber('group');
        Route::post('{group}/typing', [MyGroupController::class, 'typing'])->whereNumber('group')->middleware('throttle:40,1');
        Route::patch('{group}/membership', [MyGroupController::class, 'membershipUpdate'])->whereNumber('group');
        Route::post('{group}/leave', [MyGroupController::class, 'leave'])->whereNumber('group');

        Route::middleware('throttle:groups-posting')->group(function () {
            Route::post('{group}/messages', [MyGroupController::class, 'post'])->whereNumber('group');
            Route::patch('{group}/messages/{message}', [MyGroupController::class, 'edit'])->whereNumber('group');
            Route::delete('{group}/messages/{message}', [MyGroupController::class, 'remove'])->whereNumber('group');
            Route::post('{group}/messages/{message}/pin', [MyGroupController::class, 'pin'])->whereNumber('group');
            Route::delete('{group}/messages/{message}/pin', [MyGroupController::class, 'unpin'])->whereNumber('group');
        });
        Route::post('{group}/attachments', [MyGroupController::class, 'upload'])->whereNumber('group')->middleware('throttle:groups-uploads');
    });
