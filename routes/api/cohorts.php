<?php

/*
|--------------------------------------------------------------------------
| Cohort Management (program expansion, Phase 3)
|--------------------------------------------------------------------------
| Loaded ONLY by App\Modules\Cohorts\CohortsServiceProvider. Staff routes answer 404 unless the module is on for the
| person's organization (program.module:cohorts); access.gate checks each route's permission
| (app/Modules/Cohorts/route_permissions.php) and every controller checks it again on the cohort. Changes are rate
| limited (cohorts-changes). The participant's own list needs only the platform switch (audience).
|
|   /api/v1/cohorts...                    cohorts of the organization's programs
|   /api/v1/cohorts/{cohort}/members...   participants: add, remove, move, export
|   /api/v1/cohorts/{cohort}/staff...     roles given for the cohort (access engine, cohort scope)
|   /api/v1/my/cohorts                    the signed-in participant's cohorts
*/

use App\Modules\Cohorts\Http\Controllers\CohortController;
use App\Modules\Cohorts\Http\Controllers\CohortMemberController;
use App\Modules\Cohorts\Http\Controllers\CohortStaffController;
use App\Modules\Cohorts\Http\Controllers\MyCohortController;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:cohorts', 'access.gate'])
    ->prefix('api/v1/cohorts')->group(function () {
        Route::get('programs', [CohortController::class, 'programs']);
        Route::get('/', [CohortController::class, 'index']);
        Route::get('{cohort}', [CohortController::class, 'show'])->whereNumber('cohort');
        Route::get('{cohort}/members', [CohortMemberController::class, 'index'])->whereNumber('cohort');
        Route::get('{cohort}/export', [CohortMemberController::class, 'export'])->whereNumber('cohort');
        Route::get('{cohort}/candidates', [CohortMemberController::class, 'candidates'])->whereNumber('cohort');
        Route::get('{cohort}/staff', [CohortStaffController::class, 'index'])->whereNumber('cohort');
        Route::get('{cohort}/staff/options', [CohortStaffController::class, 'options'])->whereNumber('cohort');

        Route::middleware('throttle:cohorts-changes')->group(function () {
            Route::post('/', [CohortController::class, 'store']);
            Route::patch('{cohort}', [CohortController::class, 'update'])->whereNumber('cohort');
            Route::post('{cohort}/archive', [CohortController::class, 'archive'])->whereNumber('cohort');
            Route::delete('{cohort}', [CohortController::class, 'destroy'])->whereNumber('cohort');

            Route::post('{cohort}/members', [CohortMemberController::class, 'store'])->whereNumber('cohort');
            Route::post('{cohort}/members/{member}/remove', [CohortMemberController::class, 'remove'])->whereNumber(['cohort', 'member']);
            Route::post('{cohort}/members/{member}/move', [CohortMemberController::class, 'move'])->whereNumber(['cohort', 'member']);

            Route::post('{cohort}/staff', [CohortStaffController::class, 'store'])->whereNumber('cohort');
            Route::delete('{cohort}/staff/{assignment}', [CohortStaffController::class, 'destroy'])->whereNumber(['cohort', 'assignment']);
        });
    });

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:cohorts,audience', 'access.gate'])
    ->prefix('api/v1/my')->group(function () {
        Route::get('cohorts', [MyCohortController::class, 'index']);
    });
