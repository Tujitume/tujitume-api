<?php

/*
|--------------------------------------------------------------------------
| Delegation and handover (program expansion, Phase 9)
|--------------------------------------------------------------------------
| Loaded ONLY by App\Modules\Delegation\DelegationServiceProvider. Every route answers 404 unless the module is on for
| the person's organization (program.module:delegation); access.gate checks each route's permission
| (app/Modules/Delegation/route_permissions.php) and the controller checks it again on the record.
|
|   /api/v1/delegation/mine                      my delegations, given and received
|   /api/v1/delegation/options                   what I can delegate (roles, programs, cohorts, approval tasks, people)
|   /api/v1/delegation                           create (POST), the organization's list (GET, delegation.view)
|   /api/v1/delegation/{delegation}...           one delegation; accept, reject, reclaim
*/

use App\Modules\Delegation\Http\Controllers\DelegationController;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:delegation', 'access.gate'])
    ->prefix('api/v1/delegation')->group(function () {
        Route::get('mine', [DelegationController::class, 'mine']);
        Route::get('options', [DelegationController::class, 'options']);
        Route::get('/', [DelegationController::class, 'index']);
        Route::get('{delegation}', [DelegationController::class, 'show'])->whereNumber('delegation');

        Route::middleware('throttle:delegation-changes')->group(function () {
            Route::post('/', [DelegationController::class, 'store']);
            Route::post('{delegation}/accept', [DelegationController::class, 'accept'])->whereNumber('delegation');
            Route::post('{delegation}/reject', [DelegationController::class, 'reject'])->whereNumber('delegation');
            Route::post('{delegation}/reclaim', [DelegationController::class, 'reclaim'])->whereNumber('delegation');
        });
    });
