<?php

/*
|--------------------------------------------------------------------------
| Program Library (program expansion, Phase 6)
|--------------------------------------------------------------------------
| Loaded ONLY by App\Modules\Library\LibraryServiceProvider. Every route answers 404 unless the library module is on
| (program.module); access.gate checks each route's permission (app/Modules/Library/route_permissions.php) and every
| controller checks it again on the record. Changes: throttle:library-changes; opening files: throttle:library-downloads.
|
|   /api/v1/library/...      the staff Library manager (items, versions, audiences, folders, categories, analytics)
|   /api/v1/my/library/...   the person's own library, on every dashboard (only what is shared with them)
*/

use App\Modules\Library\Http\Controllers\FolderController;
use App\Modules\Library\Http\Controllers\ItemController;
use App\Modules\Library\Http\Controllers\MyLibraryController;
use App\Modules\Library\Http\Controllers\ShareController;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:library', 'access.gate'])
    ->prefix('api/v1/library')->group(function () {
        Route::get('meta', [ItemController::class, 'meta']);
        Route::get('items', [ItemController::class, 'index']);
        Route::get('items/{item}', [ItemController::class, 'show']);
        Route::get('items/{item}/versions', [ItemController::class, 'versions']);
        Route::get('items/{item}/audiences', [ShareController::class, 'index']);
        Route::get('items/{item}/analytics', [ItemController::class, 'analytics']);
        Route::get('items/{item}/analytics/export', [ItemController::class, 'export']);
        Route::get('audience-options', [ShareController::class, 'options']);
        Route::get('folders', [FolderController::class, 'index']);
        Route::get('categories', [FolderController::class, 'categories']);

        Route::middleware('throttle:library-downloads')->group(function () {
            Route::post('items/{item}/preview', [ItemController::class, 'preview']);
        });

        Route::middleware('throttle:library-changes')->group(function () {
            Route::post('items', [ItemController::class, 'store']);
            Route::post('items/share', [ShareController::class, 'bulk']);
            Route::patch('items/{item}', [ItemController::class, 'update']);
            Route::delete('items/{item}', [ItemController::class, 'destroy']);
            Route::post('items/{item}/publish', [ItemController::class, 'publish']);
            Route::post('items/{item}/unpublish', [ItemController::class, 'unpublish']);
            Route::post('items/{item}/archive', [ItemController::class, 'archive']);
            Route::post('items/{item}/versions', [ItemController::class, 'addVersion']);
            Route::post('items/{item}/versions/{version}/restore', [ItemController::class, 'restoreVersion']);
            Route::delete('items/{item}/change', [ItemController::class, 'withdrawChange']);
            Route::post('items/{item}/audiences', [ShareController::class, 'store']);
            Route::delete('items/{item}/audiences/{audience}', [ShareController::class, 'destroy']);
            Route::post('items/{item}/revoke', [ShareController::class, 'revoke']);

            Route::post('folders', [FolderController::class, 'store']);
            Route::patch('folders/{folder}', [FolderController::class, 'update']);
            Route::delete('folders/{folder}', [FolderController::class, 'destroy']);
            Route::post('categories', [FolderController::class, 'storeCategory']);
            Route::patch('categories/{category}', [FolderController::class, 'updateCategory']);
            Route::delete('categories/{category}', [FolderController::class, 'destroyCategory']);
        });
    });

// The person's own library (participants, Business Coaches, service providers, trainers, team members)
Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:library,audience', 'access.gate'])
    ->prefix('api/v1/my/library')->group(function () {
        Route::get('/', [MyLibraryController::class, 'index']);
        Route::get('{item}', [MyLibraryController::class, 'show']);
        Route::middleware('throttle:library-downloads')->group(function () {
            Route::post('{item}/open', [MyLibraryController::class, 'open']);
        });
        Route::middleware('throttle:library-changes')->group(function () {
            Route::post('{item}/acknowledge', [MyLibraryController::class, 'acknowledge']);
        });
    });
