<?php

namespace App\Http;

use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array<int, class-string|string>
     */
    protected $middleware = [
        // \App\Http\Middleware\TrustHosts::class,
        \App\Http\Middleware\TrustProxies::class,
        \Illuminate\Http\Middleware\HandleCors::class,
        \App\Http\Middleware\PreventRequestsDuringMaintenance::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array<string, array<int, class-string|string>>
     */
    protected $middlewareGroups = [
        'web' => [
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\TrackUserSession::class,
        ],

        'api' => [
            // First, so it runs last: no request may leave a database transaction open (ISSUE-27)
            \App\Http\Middleware\CloseOpenTransactions::class,
            // \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class.':api',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            //\App\Http\Middleware\TrackUserSession::class,
            \App\Http\Middleware\ParseMultipartFormData::class,
            // A demo whose end has passed can do nothing more (from the exact moment, before the cleanup runs)
            \App\Http\Middleware\DemoEnded::class,
            // A signed-in demo account never reaches a payment provider (test money only)
            \App\Http\Middleware\DemoMoneyGuard::class,
        ],
    ];

    /**
     * The application's middleware aliases.
     *
     * Aliases may be used instead of class names to conveniently assign middleware to routes and groups.
     *
     * @var array<string, class-string|string>
     */
    protected $middlewareAliases = [
        'auth' => \App\Http\Middleware\Authenticate::class,
        // A program organisation needs an active plan (SubscriptionAccess)
        'subscribed' => \App\Http\Middleware\EnsureSubscribed::class,
        'extend-token' => \App\Http\Middleware\ExtendTokenExpiry::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'auth.session' => \Illuminate\Session\Middleware\AuthenticateSession::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
        'precognitive' => \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
        'signed' => \App\Http\Middleware\ValidateSignature::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,

        // Api middleware
        'business' => \App\Http\Middleware\Api\BusinessMiddleware::class,
        'services' => \App\Http\Middleware\Api\ServicesMiddleware::class,
        'investor' => \App\Http\Middleware\Api\InvestorMiddleware::class,
        'program' => \App\Http\Middleware\Api\ProgramMiddleware::class,
        'program.response' => \App\Http\Middleware\Api\StandardizeProgramMutationResponse::class,
        'format.dates' => \App\Http\Middleware\FormatDatesForUser::class,
        'lipr.callback' => \App\Http\Middleware\VerifyLiprCallback::class,
        'capital' => \App\Http\Middleware\Api\CapitalMiddleware::class,
        // Company roles (viewer reads only, editor never deletes) on routes outside /programs and /capital
        'org.role' => \App\Http\Middleware\Api\OrganizationRoleMiddleware::class,
    ];
}
