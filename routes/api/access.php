<?php

/*
|--------------------------------------------------------------------------
| Access engine (program expansion, Phase 1)
|--------------------------------------------------------------------------
| Loaded ONLY by App\Modules\Access\AccessServiceProvider. Every route answers 404 unless the access engine is on for
| the person's organization (access.enabled); access.gate checks each route's permission (config/access_routes.php)
| and every controller checks it again. Changes are rate limited (access-changes; ownership transfer: access-transfer).
|
|   /api/v1/access/me, catalog                      the person's own access; the permission catalog
|   /api/v1/access/roles...                         system and custom roles
|   /api/v1/access/members/{user}/roles...          a member's extra roles and their scope
|   /api/v1/access/units..., members/{user}/profile organization structure
|   /api/v1/access/members/{user}/offboarding...    offboarding with work transfer
|   /api/v1/access/ownership-transfer...            ownership transfer
|   Phase 10A: access/roles/{role}/status (switch a custom role off or on), access/roles/{role}/profile-fields...
|   (the profile fields a role defines), access/me/profile (the person's own biography, expertise and role fields)
*/

use App\Modules\Access\Http\Controllers\CatalogController;
use App\Modules\Access\Http\Controllers\MemberRoleController;
use App\Modules\Access\Http\Controllers\OffboardingController;
use App\Modules\Access\Http\Controllers\OwnershipTransferController;
use App\Modules\Access\Http\Controllers\ProfileController;
use App\Modules\Access\Http\Controllers\RoleController;
use App\Modules\Access\Http\Controllers\StructureController;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'access.enabled', 'access.gate'])
    ->prefix('api/v1/access')->group(function () {
        Route::get('me', [CatalogController::class, 'me']);
        Route::get('me/profile', [ProfileController::class, 'me']);
        Route::get('catalog', [CatalogController::class, 'catalog']);

        Route::get('roles', [RoleController::class, 'index']);
        Route::get('roles/{role}', [RoleController::class, 'show']);
        Route::get('roles/{role}/profile-fields', [ProfileController::class, 'index']);
        Route::get('members/{user}/roles', [MemberRoleController::class, 'index']);
        Route::get('units', [StructureController::class, 'units']);
        Route::get('members/{user}/profile', [StructureController::class, 'profile']);
        Route::get('members/{user}/offboarding', [OffboardingController::class, 'preview']);
        Route::get('ownership-transfer', [OwnershipTransferController::class, 'current']);

        Route::middleware('throttle:access-changes')->group(function () {
            Route::post('roles', [RoleController::class, 'store']);
            Route::post('roles/{role}/clone', [RoleController::class, 'clone']);
            Route::patch('roles/{role}', [RoleController::class, 'update']);
            Route::delete('roles/{role}', [RoleController::class, 'destroy']);
            Route::patch('roles/{role}/status', [RoleController::class, 'status']);
            Route::post('roles/{role}/profile-fields', [ProfileController::class, 'store']);
            Route::put('roles/{role}/profile-fields/order', [ProfileController::class, 'reorder']);
            Route::patch('roles/{role}/profile-fields/{field}', [ProfileController::class, 'update']);
            Route::delete('roles/{role}/profile-fields/{field}', [ProfileController::class, 'destroy']);
            Route::patch('me/profile', [ProfileController::class, 'updateMe']);

            Route::post('members/{user}/roles', [MemberRoleController::class, 'store']);
            Route::patch('members/{user}/roles/{assignment}', [MemberRoleController::class, 'update']);
            Route::delete('members/{user}/roles/{assignment}', [MemberRoleController::class, 'destroy']);

            Route::post('units', [StructureController::class, 'storeUnit']);
            Route::patch('units/{unit}', [StructureController::class, 'updateUnit']);
            Route::delete('units/{unit}', [StructureController::class, 'destroyUnit']);
            Route::patch('members/{user}/profile', [StructureController::class, 'updateProfile']);

            Route::post('members/{user}/offboard', [OffboardingController::class, 'offboard']);

            Route::post('ownership-transfer/{transfer}/accept', [OwnershipTransferController::class, 'accept']);
            Route::delete('ownership-transfer/{transfer}', [OwnershipTransferController::class, 'cancel']);
        });

        Route::middleware('throttle:access-transfer')->group(function () {
            Route::post('ownership-transfer', [OwnershipTransferController::class, 'start']);
            Route::post('ownership-transfer/{transfer}/confirm', [OwnershipTransferController::class, 'confirm']);
        });
    });

// Which program expansion modules are on (for everyone signed in: participants, coaches and trainers see what is shared with them)
Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates'])->prefix('api/v1')->group(function () {
    Route::get('program-modules/me', [CatalogController::class, 'modules']);
});
