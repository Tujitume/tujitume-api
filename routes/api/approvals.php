<?php

/*
|--------------------------------------------------------------------------
| Approval templates engine (program expansion, Phase 2)
|--------------------------------------------------------------------------
| Loaded ONLY by App\Modules\Approvals\ApprovalsServiceProvider. Every route answers 404 unless the module is on for
| the person's organization (program.module:approvals), and every route is in app/Modules/Approvals/route_permissions.php.
|
|   /api/v1/approvals/options, templates...   templates, versions, activate / deactivate (approvals.*)
|   /api/v1/approvals/inbox                   my pending decisions
|   /api/v1/approvals/requests...             requests, their timeline; decide, resubmit, cancel, retry
*/

use App\Modules\Approvals\Http\Controllers\RequestController;
use App\Modules\Approvals\Http\Controllers\TemplateController;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:approvals', 'access.gate'])
    ->prefix('api/v1/approvals')->group(function () {
        Route::get('options', [TemplateController::class, 'options']);
        Route::get('templates', [TemplateController::class, 'index']);
        Route::get('templates/{template}', [TemplateController::class, 'show'])->whereNumber('template');
        Route::get('templates/{template}/versions', [TemplateController::class, 'versions'])->whereNumber('template');

        Route::get('inbox', [RequestController::class, 'inbox']);
        Route::get('requests', [RequestController::class, 'index']);
        Route::get('requests/{approvalRequest}', [RequestController::class, 'show'])->whereNumber('approvalRequest');
        Route::get('requests/{approvalRequest}/history', [RequestController::class, 'history'])->whereNumber('approvalRequest');

        Route::middleware('throttle:approvals-changes')->group(function () {
            Route::post('templates', [TemplateController::class, 'store']);
            Route::patch('templates/{template}', [TemplateController::class, 'update'])->whereNumber('template');
            Route::delete('templates/{template}', [TemplateController::class, 'destroy'])->whereNumber('template');
            Route::post('templates/{template}/activate', [TemplateController::class, 'activate'])->whereNumber('template');
            Route::post('templates/{template}/deactivate', [TemplateController::class, 'deactivate'])->whereNumber('template');
            Route::post('reassign', [TemplateController::class, 'reassign']);

            Route::post('requests/{approvalRequest}/decide', [RequestController::class, 'decide'])->whereNumber('approvalRequest');
            Route::post('requests/{approvalRequest}/resubmit', [RequestController::class, 'resubmit'])->whereNumber('approvalRequest');
            Route::post('requests/{approvalRequest}/cancel', [RequestController::class, 'cancel'])->whereNumber('approvalRequest');
            Route::post('requests/{approvalRequest}/retry', [RequestController::class, 'retry'])->whereNumber('approvalRequest');
        });
    });
