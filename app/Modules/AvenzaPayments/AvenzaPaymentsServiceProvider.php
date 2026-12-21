<?php

namespace App\Modules\AvenzaPayments;

use App\Http\Middleware\CloseOpenTransactions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * TEMPORARY: lets Avenza (the hotel system) take its hotels' invoice payments by M-Pesa into one Tujitume account. No sign-in and no
 * key: the account is fixed in AvenzaPaymentsController, so all anyone can do here is pay into it.
 *
 *   POST /api/v1/avenza/deposit          sends the M-Pesa prompt
 *   POST /api/v1/avenza/deposit-status   says whether it was paid, and credits the account when it was
 *
 * To remove it: delete this folder, tests/Feature/Payments/AvenzaPaymentsTest.php and this provider's line in config/app.php.
 * Nothing else in Tujitume uses it, and it has no tables of its own.
 */
class AvenzaPaymentsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::prefix('api/v1/avenza')->middleware([CloseOpenTransactions::class])->group(function () {
            Route::post('deposit', [AvenzaPaymentsController::class, 'deposit'])->middleware('throttle:30,1,avenza-deposit');
            Route::post('deposit-status', [AvenzaPaymentsController::class, 'status'])->middleware('throttle:300,1,avenza-status');
        });
    }
}
