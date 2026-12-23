<?php

/*
|--------------------------------------------------------------------------
| Secure files (program expansion, shared by Library and Group messaging)
|--------------------------------------------------------------------------
| Loaded ONLY by App\Modules\SecureFiles\SecureFilesServiceProvider. One public route: the short-lived signed link
| SecureFiles::signedUrl() makes after a module authorized the person. 'signed' refuses changed or expired links
| (403). Not in the 'api' group: its limit (120 a minute per IP for requests without a sign-in) would be shared by
| everyone behind one office address loading pictures; secure-files limits per address and file, and per address
| overall. Uploads and the modules' own downloads live in their modules' routes.
*/

use App\Modules\SecureFiles\Http\Controllers\SignedFileController;
use Illuminate\Support\Facades\Route;

Route::middleware([\App\Http\Middleware\CloseOpenTransactions::class, 'throttle:secure-files', 'signed'])->prefix('api/v1/secure-files')->group(function () {
    Route::get('{file}', [SignedFileController::class, 'show'])->whereUuid('file')->name('secure-files.show');
});
