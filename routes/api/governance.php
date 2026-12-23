<?php

/*
|--------------------------------------------------------------------------
| Audit and governance (program expansion, Phase 9)
|--------------------------------------------------------------------------
| Loaded ONLY by App\Modules\Governance\GovernanceServiceProvider. Every route answers 404 unless the module is on for
| the person's organization (program.module:governance); access.gate checks each route's permission
| (app/Modules/Governance/route_permissions.php). The audit report and its export are the audit log's own route
| (GET /api/v1/organizations/audit-logs), which gains filters and audited exports while the module is on.
*/

use App\Modules\Governance\Http\Controllers\GovernanceController;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:governance', 'access.gate'])
    ->prefix('api/v1/governance')->group(function () {
        Route::get('settings', [GovernanceController::class, 'settings']);
        Route::get('coverage', [GovernanceController::class, 'coverage']);
        Route::get('purge-runs', [GovernanceController::class, 'purgeRuns']);
        Route::patch('settings', [GovernanceController::class, 'update'])->middleware('throttle:governance-changes');
    });
