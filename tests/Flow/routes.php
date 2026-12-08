<?php

/*
| Sandbox-only simulator routes. Loaded by Tests\Flow\FlowTestServiceProvider, which exists only in dev installs and
| only starts with FLOW_TEST_MODE=true outside production. They let Postman/Newman and the browser suites drive the
| parts of the flow that are not the app's own API: the clock, LIPR callbacks, sent mail, scheduled commands.
*/

use Illuminate\Support\Facades\Route;
use Tests\Flow\Http\FlowSimulatorController;

Route::prefix('api/__flow')->middleware('api')->group(function () {
    // "s3" files in the sandbox: signed, expiring links (like S3 pre-signed URLs)
    Route::get('files/{path}', [FlowSimulatorController::class, 'file'])->where('path', '.*')->middleware('signed')->name('flow.files');

    Route::middleware(\Tests\Flow\Http\RequireFlowKey::class)->group(function () {
        Route::get('status', [FlowSimulatorController::class, 'status']);
        Route::post('clock', [FlowSimulatorController::class, 'clock']);
        Route::get('lipr/requests', [FlowSimulatorController::class, 'liprRequests']);
        Route::post('lipr/callback', [FlowSimulatorController::class, 'liprCallback']);
        Route::get('mail', [FlowSimulatorController::class, 'mail']);
        Route::get('refs', [FlowSimulatorController::class, 'refs']);
        Route::post('command', [FlowSimulatorController::class, 'command']);
    });
});
