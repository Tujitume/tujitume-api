<?php

/*
|--------------------------------------------------------------------------
| Public Routes (No Auth Required)
|--------------------------------------------------------------------------
*/

use App\Http\Controllers\Account\WalletController;
use App\Http\Controllers\Auth\ValidationController;
use App\Http\Controllers\Business\AssetBidsController;
use App\Http\Controllers\Business\BidsController;
use App\Http\Controllers\Business\BusinessController;
use App\Http\Controllers\Business\MilestoneController;
use App\Http\Controllers\Capital\CapitalController;
use App\Http\Controllers\Misc\AiController;
use App\Http\Controllers\Misc\AmariController;
use App\Http\Controllers\Misc\EventController;
use App\Http\Controllers\Misc\LookupController;
use App\Http\Controllers\Misc\MarketplaceController;
use App\Http\Controllers\Misc\MatchController;
use App\Http\Controllers\Misc\MiscController;
use App\Http\Controllers\Misc\RealtimeConfigController;
use App\Http\Controllers\Misc\SearchController;
use App\Http\Controllers\Misc\SupportController;
use App\Http\Controllers\Organizations\ProgramIndustryController;
use App\Http\Controllers\Program\ProgramController;
use App\Http\Controllers\Program\ProgramApplicationController;
use App\Http\Controllers\Program\ApplicationTrackingController;
use App\Http\Controllers\Program\PublicProgramPreviewController;
use App\Http\Controllers\Program\ProgramDisbursementController;
use App\Http\Controllers\Service\BookingController;
use App\Http\Controllers\Service\ServiceController;
use App\Http\Controllers\Service\ServiceMilestoneController;

// program supplier confirm
Route::get('program/disbursements/{disbursement}/supplier-confirm', [ProgramDisbursementController::class, 'supplierConfirm']);

// Test Mode (Admin › Test Mode): on or off, so the app shows its bar and fills forms
Route::get('/test-mode', [\App\Http\Controllers\TestMode\TestModeController::class, 'status'])->middleware('throttle:public');
// How a browser opens the real-time connection (public values only), so the frontend needs no .env for it
Route::get('/config/realtime', [RealtimeConfigController::class, 'show']);
Route::get('/locations/{query}', [SearchController::class, 'locations']);
Route::get('/get-conversion-rate/{base}', [WalletController::class, 'conversion_rate']);
Route::get('all-events', [EventController::class, 'browse']);
Route::get('/home/programs', [ProgramController::class, 'index']);
Route::post('/public/programs/{publicId}/match-score', [MatchController::class, 'scorePublic'])->middleware('throttle:30,1');
Route::get('/public/programs/{publicId}', [PublicProgramPreviewController::class, 'details'])
    ->where('publicId', '[0-9A-HJKMNP-TV-Z]{26}')
    ->middleware('throttle:public');
Route::post('/programs/{program}/applications', [ProgramApplicationController::class, 'store_application'])
    ->middleware('throttle:public');
// "Track Your Application": the link in the confirmation email (HMAC token), then linking it to an account
Route::get('/public/applications/track/{uid}', [ApplicationTrackingController::class, 'show'])
    ->middleware('throttle:public');
Route::post('/applications/claim/{uid}', [ApplicationTrackingController::class, 'claim'])
    ->middleware(['auth:sanctum', 'throttle:public']);

Route::get('program/reject-invitation/{email}', [ProgramController::class, 'reject_invitation'])
    ->name('reject.invitation')
    ->middleware('signed');
Route::get('/home/capital-offers', [CapitalController::class, 'index']);
Route::get('program-industries', [ProgramIndustryController::class, 'index']);
// Every shared dropdown list of the app (config/options.php)
Route::get('options', [\App\Http\Controllers\Misc\OptionsController::class, 'index']);
Route::get('registration/availability/{field}', [ValidationController::class, 'checkAvailability'])
    ->middleware('throttle:public');

// L A N D I N G   &   S E A R C H
Route::middleware('throttle:public')->group(function () {

    Route::get('listing/{id}', [BusinessController::class, 'listing'])->name('listing');

    Route::get('latBusiness', [BusinessController::class, 'featuredListings']);
    Route::get('latServices', [ServiceController::class, 'featuredServices']);

    // The business site's lists: a page at a time, searched and filtered on the server, public fields only
    Route::get('marketplace/businesses', [MarketplaceController::class, 'businesses']);
    Route::get('marketplace/services', [MarketplaceController::class, 'services']);

    Route::get('searchResults/{ids}', [BusinessController::class, 'listingResultsByIds']);
    Route::get('ServiceResults/{ids}', [ServiceController::class, 'serviceResultsByIds']);
    Route::get('categoryResults/{catName}', [LookupController::class, 'listingsByCategory']);

    Route::get('categoryCount', [LookupController::class, 'listingCountByCategory']);
    Route::get('categories', [MiscController::class, 'categories']);
    Route::get('service-categories', [MiscController::class, 'serviceCategories']);

    // Search methods should be GET
    Route::post('search', [SearchController::class, 'search']);
    Route::post('searchService', [SearchController::class, 'searchService']);

    Route::get('priceFilter/{min}/{max}/{ids}', [LookupController::class, 'filterListingsByTurnover']);
    Route::get('priceFilterS/{min}/{max}/{ids}', [LookupController::class, 'filterServicesByPrice']);
    Route::get('priceFilter_amount/{min}/{max}/{ids}', [LookupController::class, 'filterListingsByAmount']);

    Route::get('getMilestones/{id}', [MilestoneController::class, 'getMilestones'])->name('getMilestones');
    Route::get('getMilestonesS/{id}', [ServiceMilestoneController::class, 'getMilestones'])->name('getMilestonesS');

    // A M A R I   (signed-in users are recognised by their bearer token; visitors use the public profile)
    Route::get('amari/chat', [AmariController::class, 'status']);
    Route::post('amari/chat', [AmariController::class, 'chat'])
        ->middleware('throttle:amari');

    // A I   P U B L I C
    Route::prefix('/ai')->group(function () {
        Route::get('listing/{listing_id}/suggestions', [AiController::class, 'listing_suggestions']);
        Route::get('service/{service_id}/suggestions', [AiController::class, 'service_suggestions']);
        Route::get('program/{program_id}/suggestions', [AiController::class, 'program_suggestions']);
        Route::get('capital/{capital_id}/suggestions', [AiController::class, 'capital_suggestions']);
    });
});

Route::get('JitumeSubscribeEmail/{email}', [SupportController::class, 'newsletterSubscribe']);
Route::post('marketing/subscriptions', [SupportController::class, 'subscribeMarketing'])->middleware('throttle:10,1,marketing-subscribe');
Route::get('marketing/confirm/{token}', [SupportController::class, 'showMarketingConfirmation'])->where('token', '[A-Za-z0-9]{64}');
Route::post('marketing/confirm/{token}', [SupportController::class, 'confirmMarketing'])->where('token', '[A-Za-z0-9]{64}');
Route::get('marketing/unsubscribe/{token}', [SupportController::class, 'showMarketingUnsubscribe'])->where('token', '[A-Za-z0-9]{64}');
Route::post('marketing/unsubscribe/{token}', [SupportController::class, 'unsubscribeMarketing'])->where('token', '[A-Za-z0-9]{64}');
Route::post('submitReport', [SupportController::class, 'reportListing']);
// Landing-page "Get in touch" form → admin review (Demo Requests in the admin) → 7-day demo account / proposal email
Route::post('contact/request-demo', [\App\Http\Controllers\Misc\DemoRequestController::class, 'store'])->middleware('throttle:10,1,request-demo');
// The one-time sign-up link to /auth/create/program: who it is for
Route::get('program-invites/{token}', [\App\Http\Controllers\Misc\DemoRequestController::class, 'invite'])->middleware('throttle:30,1');
// Admin › Demo Requests › Open demo account: the one-time code from that link becomes a 2-hour sign-in to the demo
Route::post('auth/admin-view', [\App\Http\Controllers\Misc\DemoRequestController::class, 'adminView'])->middleware('throttle:10,1');
// A 7-day demo account: its end, and its "Get full access" button
Route::middleware('auth:sanctum')->group(function () {
    Route::get('trial/status', [\App\Http\Controllers\Misc\DemoRequestController::class, 'trialStatus']);
    Route::post('trial/request-full-access', [\App\Http\Controllers\Misc\DemoRequestController::class, 'requestFullAccess'])->middleware('throttle:5,1');
});

Route::get('CancelAssetBid/{id}/{action}', [AssetBidsController::class, 'CancelAssetBid']);
Route::get('CancelEquipmentRelease/{id}/{action}', [AssetBidsController::class, 'CancelAssetRelease']);
Route::get('CancelServiceBooking/{id}/{action}', [BookingController::class, 'CancelServiceBooking']);
// The cancel button of older booking emails: opens the booking (cancelling needs the signed-in customer)
Route::get('CancelBookingConfirm/{id}/{action}', [BookingController::class, 'CancelServiceBooking']);

Route::get('program/get_program/{id}', [ProgramController::class, 'get_program']);

// Public images through the API (CORS), for drawing logos and profile pictures in PDF exports
Route::get('media/image', [\App\Http\Controllers\Misc\MediaController::class, 'image'])->middleware('throttle:600,1');
Route::get('capital/get_capital/{id}', [CapitalController::class, 'get_capital']);

Route::get('agreeToMileS/{s_id}/{booker_id}', [ServiceMilestoneController::class, 'agreeToProgressWithServiceMilestone']);
Route::get('agreeToProgressWithMilestone/{bidId}', [BidsController::class, 'agreeToProgressWithMilestone']);
Route::get('agreeToNextmile/{bidId}', [BidsController::class, 'agreeToNextmile'])->name('agreeToNextmile');
Route::get('reviewMilestoneS/{s_id}/{booker_id}', [ServiceMilestoneController::class, 'reviewMilestone']);

