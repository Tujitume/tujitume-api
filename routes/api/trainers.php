<?php

/*
|--------------------------------------------------------------------------
| Trainers and facilitators (program expansion, Phase 5)
|--------------------------------------------------------------------------
| Loaded ONLY by App\Modules\Trainers\TrainersServiceProvider. Staff routes answer 404 unless the trainers module is on
| for the person's organization; audience routes (the trainer's own side, participants' ratings) need only the
| platform switch, and the controllers show only records of organizations where the module is on. Every route is in
| app/Modules/Trainers/route_permissions.php. Writes are rate limited (trainers-changes).
|
|   /api/v1/trainers...               staff (providers.* permissions)
|   /api/v1/my/trainer...             the trainer's own records, invitations, deliverables, contracts
|   /api/v1/my/trainer-ratings        participants rate the trainers of sessions they attended
*/

use App\Modules\Trainers\Http\Controllers\MyTrainerController;
use App\Modules\Trainers\Http\Controllers\TrainerController;
use App\Modules\Trainers\Http\Controllers\TrainerRatingController;
use App\Modules\Trainers\Http\Controllers\TrainerWorkController;
use App\Modules\Trainers\Http\Middleware\TrainerStaffOnly;
use Illuminate\Support\Facades\Route;

// TrainerStaffOnly: a person whose only role is Business Coach is not staff of this module (Q-16, D-054)
Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:trainers', 'access.gate', TrainerStaffOnly::class])
    ->prefix('api/v1/trainers')->group(function () {
        Route::get('/', [TrainerController::class, 'index']);
        Route::get('export', [TrainerController::class, 'export']);
        Route::get('candidates', [TrainerController::class, 'candidates']);
        Route::get('{trainer}', [TrainerController::class, 'show'])->whereNumber('trainer');
        Route::get('{trainer}/sessions', [TrainerWorkController::class, 'sessions'])->whereNumber('trainer');
        Route::get('{trainer}/materials', [TrainerWorkController::class, 'materials'])->whereNumber('trainer');
        Route::get('{trainer}/materials/{material}/download', [TrainerWorkController::class, 'downloadMaterial'])->whereNumber('trainer');
        Route::get('{trainer}/deliverables', [TrainerWorkController::class, 'deliverables'])->whereNumber('trainer');
        Route::get('{trainer}/deliverables/{deliverable}/download', [TrainerWorkController::class, 'downloadDeliverable'])->whereNumber('trainer');
        Route::get('{trainer}/contracts', [TrainerWorkController::class, 'contracts'])->whereNumber('trainer');
        Route::get('{trainer}/contracts/{contract}/download', [TrainerWorkController::class, 'downloadContract'])->whereNumber('trainer');
        Route::get('{trainer}/ratings', [TrainerWorkController::class, 'ratings'])->whereNumber('trainer');
        Route::get('{trainer}/performance', [TrainerWorkController::class, 'performance'])->whereNumber('trainer');

        Route::middleware('throttle:trainers-changes')->group(function () {
            Route::post('/', [TrainerController::class, 'store']);
            Route::post('invite', [TrainerController::class, 'invite']);
            Route::post('{trainer}/resend-invite', [TrainerController::class, 'resendInvite'])->whereNumber('trainer');
            Route::patch('{trainer}', [TrainerController::class, 'update'])->whereNumber('trainer');
            Route::delete('{trainer}', [TrainerController::class, 'destroy'])->whereNumber('trainer');

            Route::post('{trainer}/assignments', [TrainerWorkController::class, 'assign'])->whereNumber('trainer');
            Route::delete('{trainer}/assignments/{assignment}', [TrainerWorkController::class, 'unassign'])->whereNumber('trainer');
            Route::put('{trainer}/availability', [TrainerWorkController::class, 'availability'])->whereNumber('trainer');

            Route::post('{trainer}/materials', [TrainerWorkController::class, 'addMaterial'])->whereNumber('trainer');
            Route::delete('{trainer}/materials/{material}', [TrainerWorkController::class, 'removeMaterial'])->whereNumber('trainer');

            Route::post('{trainer}/deliverables', [TrainerWorkController::class, 'addDeliverable'])->whereNumber('trainer');
            Route::patch('{trainer}/deliverables/{deliverable}', [TrainerWorkController::class, 'updateDeliverable'])->whereNumber('trainer');
            Route::post('{trainer}/deliverables/{deliverable}/review', [TrainerWorkController::class, 'reviewDeliverable'])->whereNumber('trainer');
            Route::delete('{trainer}/deliverables/{deliverable}', [TrainerWorkController::class, 'deleteDeliverable'])->whereNumber('trainer');

            Route::post('{trainer}/contracts', [TrainerWorkController::class, 'addContract'])->whereNumber('trainer');
            Route::patch('{trainer}/contracts/{contract}', [TrainerWorkController::class, 'updateContract'])->whereNumber('trainer');
            Route::delete('{trainer}/contracts/{contract}', [TrainerWorkController::class, 'deleteContract'])->whereNumber('trainer');
        });
    });

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:trainers,audience', 'access.gate'])
    ->prefix('api/v1/my')->group(function () {
        Route::get('trainer', [MyTrainerController::class, 'index']);
        Route::get('trainer/{trainer}', [MyTrainerController::class, 'show'])->whereNumber('trainer');
        Route::get('trainer/{trainer}/deliverables', [MyTrainerController::class, 'deliverables'])->whereNumber('trainer');
        Route::get('trainer/{trainer}/deliverables/{deliverable}/download', [MyTrainerController::class, 'downloadDeliverable'])->whereNumber('trainer');
        Route::get('trainer/{trainer}/contracts', [MyTrainerController::class, 'contracts'])->whereNumber('trainer');
        Route::get('trainer/{trainer}/contracts/{contract}/download', [MyTrainerController::class, 'downloadContract'])->whereNumber('trainer');
        Route::get('trainer/{trainer}/materials/{material}/download', [MyTrainerController::class, 'downloadMaterial'])->whereNumber('trainer');
        Route::get('trainer-ratings', [TrainerRatingController::class, 'index']);

        Route::middleware('throttle:trainers-changes')->group(function () {
            Route::post('trainer/invitations/accept', [MyTrainerController::class, 'accept']);
            Route::post('trainer/invitations/{trainer}/decline', [MyTrainerController::class, 'decline'])->whereNumber('trainer');
            Route::patch('trainer/{trainer}', [MyTrainerController::class, 'update'])->whereNumber('trainer');
            Route::put('trainer/{trainer}/availability', [MyTrainerController::class, 'availability'])->whereNumber('trainer');
            Route::post('trainer/{trainer}/deliverables/{deliverable}/submit', [MyTrainerController::class, 'submit'])->whereNumber('trainer');
            Route::post('trainer-ratings', [TrainerRatingController::class, 'store']);
        });
    });
