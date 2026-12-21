<?php

namespace App\Modules\AvenzaPayments;

use App\Http\Middleware\CloseOpenTransactions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * TEMPORARY: lets Avenza (the hotel system) take its hotels' invoice payments by M-Pesa into one Tujitume account.
 *
 *   POST /api/v1/avenza/deposit          sends the M-Pesa prompt
 *   POST /api/v1/avenza/deposit-status   says whether it was paid, and credits the account when it was
 *
 * To remove it: delete this folder, tests/Feature/Payments/AvenzaPaymentsTest.php, this provider's line in config/app.php and
 * AVENZA_PAYMENTS_KEY in .env. Nothing else in Tujitume uses it, and it has no tables of its own.
 */
class AvenzaPaymentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'avenza_payments');
    }

    public function boot(): void
    {
        Route::prefix('api/v1/avenza')
            // The limit comes before the key check, so guessing the key is limited too
            ->middleware([CloseOpenTransactions::class, 'throttle:300,1,avenza-payments', AvenzaKey::class])
            ->group(function () {
                Route::post('deposit', [AvenzaPaymentsController::class, 'deposit'])->middleware('throttle:30,1,avenza-payments-deposit');
                Route::post('deposit-status', [AvenzaPaymentsController::class, 'status']);
            });
    }
}
