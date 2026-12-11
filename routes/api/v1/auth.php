<?php

/*
|--------------------------------------------------------------------------
| Authentication Routes
|--------------------------------------------------------------------------
*/

// Login & Registration
use App\Http\Controllers\Account\UserController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Auth\SocialController;
use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Facades\Socialite;

Route::post('auth/verify-device', [AuthController::class, 'verifyDevice']);
Route::post('login', [AuthController::class, 'login']);

// Public: does this workspace (mastercard in mastercard.tujitume.com) exist, and how does its sign-in page look?
Route::get('workspaces/{slug}', [\App\Http\Controllers\Organizations\WorkspaceController::class, 'resolve'])
    ->where('slug', '[A-Za-z0-9-]+')
    ->middleware('throttle:public');
Route::post('register', [RegisterController::class, 'register']);

Route::post('register/org-team-member', [RegisterController::class, 'registerOrgTeamMember'])
    ->middleware('auth:sanctum');

Route::post('register/external-reviewer', [RegisterController::class, 'registerExternalReviewer'])
    ->middleware('auth:sanctum');

Route::post('account/upgrade-to-service-provider', [RegisterController::class, 'switchExternalReviewerToServiceProvider'])
    ->middleware('auth:sanctum');

Route::post('organization-invitations/accept', [UserController::class, 'acceptOrgTeamInvitation']);
// Who the link is for (the page asks only what is missing), and a new link for an expired one
Route::post('organization-invitations/resend', [UserController::class, 'resendOrganizationInvitation'])->middleware('throttle:5,10,invitation-resend');
Route::get('organization-invitations/{token}', [UserController::class, 'organizationInvitation'])->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:30,1,invitation-info');
// Needs the reset_token that verifyEmailOtp hands out once the emailed code is right
Route::post('resetPassword', [UserController::class, 'resetPassword'])->middleware('throttle:10,1');
Route::get('logout', [AuthController::class, 'logout']);
// One sign-in for tujitume.com and business.tujitume.com: a signed-in site issues a one-time code, the other redeems it
Route::post('auth/handoff', [AuthController::class, 'handoff'])->middleware(['auth:sanctum', 'throttle:30,1']);
Route::post('auth/handoff/redeem', [AuthController::class, 'redeemHandoff'])->middleware('throttle:30,1');

// Email Verification
// Throttled: a 4-digit code must not be guessable by asking for new codes over and over
Route::post('sendEmailOtp', [AuthController::class, 'sendEmailVerification'])->middleware('throttle:6,1');
Route::post('verifyEmailOtp', [AuthController::class, 'verifyEmailCode'])->middleware('throttle:20,1');
// Route::get('emailVerify/{email}/{code}', [AuthController::class,'emailVerify']);

Route::get('emailExists/{email}', [UserController::class, 'checkEmailExists']);

// Public, throttled: is there already an account for this name and date of birth? (the sign-up form asks before creating one)
Route::post('register/check-duplicate', [\App\Http\Controllers\Auth\ValidationController::class, 'checkDuplicate'])->middleware('throttle:12,1');

// Social Login
Route::get('social_login', function () {
    return view('social_types');
})->name('social_login');
Route::get('/google', function () {
    return Socialite::driver('google')->stateless()->redirect();
})->name('login.google');
Route::get('google/callback', [SocialController::class, 'google']);

Route::get('/facebook', function () {
    return Socialite::driver('facebook')->stateless()->redirect();
})->name('login.facebook');
Route::get('facebook/callback', [SocialController::class, 'facebook']);
