<?php

use App\Http\Controllers\CheckoutStripeController;
use App\Http\Controllers\Mpesa\MpesaCallbackController;
use App\Http\Controllers\Mpesa\MpesaPollingController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
| Routes organized into modules for better maintainability
*/


// THIRD PARTY CALLBACKS (Public)
// =============================================================

    Route::post('/stripe-callback', [CheckoutStripeController::class, 'callback']);

    // ISSUE-48: LIPR does not sign its callbacks, so each URL the app hands LIPR carries its own signature (LiprCallback::url)
    // and VerifyLiprCallback refuses any post without it (no more forged "Successful" transfers)
    Route::middleware('lipr.callback')->group(function () {
        Route::post('/lipr-callback', [MpesaCallbackController::class, 'callback']);

        // d1. direct to applicant or supplier immeadiately after checkout
        Route::post('/lipr-callback/disbursement-direct', [MpesaCallbackController::class, 'callbackProgramDisburseDirect']);

        // d2. send to supplier 2nd leg callback for direct
        Route::post('/lipr-callback/transfer-to-supplier', [MpesaCallbackController::class, 'callbackForProgramDisburseToSupplier']);

        // to pay full application (total milestones sum) to escrow, then release milestone by milestone
        Route::post('/lipr-callback/disbursement-escrow', [MpesaCallbackController::class, 'callbackProgramDisburseToEscrow']);
    

        // Reviewer payment callbacks
        Route::post('/lipr-callback/reviewer-payment', [MpesaCallbackController::class, 'callbackForReviewerPayment']);
        Route::post('/lipr-callback/reviewer-payment-leg2', [MpesaCallbackController::class, 'callbackForReviewerPaymentLeg2']);

        // A booked service's milestone paid to its provider (ServiceBookingFlow::approve)
        Route::post('/lipr-callback/service-milestone', [MpesaCallbackController::class, 'callbackForServiceMilestone']);

        // A project manager audit fee moved (DECISION-9: payout, hold or refund; AuditFee)
        Route::post('/lipr-callback/audit-fee', [MpesaCallbackController::class, 'callbackForAuditFee']);

        // A wallet transfer with no flow of its own (recorded and logged)
        Route::post('/lipr-callback/transfer', [MpesaCallbackController::class, 'callbackForTransfer']);

        // LIPR posts here when a transaction times out; the app keeps waiting for the result callback or the poll
        Route::post('/lipr-callback/timeout', [MpesaCallbackController::class, 'timeout']);
    });

    Route::prefix('v1')->group(function () {

    // PUBLIC ROUTES (No Auth Required)
    // =============================================================
    require __DIR__.'/api/v1/public.php';

    // AUTHENTICATION ROUTES
    // =============================================================
    require __DIR__.'/api/v1/auth.php';

    // PROTECTED ROUTES (Auth Required)
    // =============================================================
    // access.gate: while the access engine is on for the person's organization, each route needs its permission
    // (config/access_routes.php); off, it does nothing
    Route::middleware(['auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'access.gate'])->group(function () {

        // Account & Security
        require __DIR__.'/api/v1/account.php';

        // KYC / KYB (sensitive account verification)
        require __DIR__.'/api/v1/kyc.php';

        // Organizations
        require __DIR__.'/api/v1/organization.php';

        // Business & Listings
        require __DIR__.'/api/v1/business.php';

        require __DIR__.'/api/v1/milestones.php';

        require __DIR__.'/api/v1/dealroom.php';

        // Services
        require __DIR__.'/api/v1/services.php';

        // Programs
        require __DIR__.'/api/v1/programs.php';

        // Capital
        require __DIR__.'/api/v1/capital.php';

        // Payments & Wallet
        require __DIR__.'/api/v1/payments.php';

        // Social & Communication
        require __DIR__.'/api/v1/social.php';

        // AI Routes
        require __DIR__.'/api/v1/ai.php';

        // Events
        require __DIR__.'/api/v1/events.php';

        // Misc/Utilities
        require __DIR__.'/api/v1/misc.php';
    });
});

// TERMS & PRIVACY (Public)
// =============================================================
Route::get('terms', function () {
    return view('policy.terms');
})->name('terms');
Route::get('policy', function () {
    return view('policy.privacy_policy');
})->name('policy');

// UTILITY ROUTES
// =============================================================
// S-15: the open GET /api/clear (anyone could rebuild the config cache and wipe the app cache) is gone.
// Deploys clear caches with `php artisan optimize:clear` (scripts/after-install.sh).

// CATCH-ALL ROUTE  (Must be last)
// =============================================================
// Route::get('{/anypath}', [\App\Http\Controllers\PagesController::class, 'home'])->where('path', '.*');
