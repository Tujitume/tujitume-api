<?php

use Illuminate\Support\Facades\Facade;
use Illuminate\Support\ServiceProvider;

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application. This value is used when the
    | framework needs to place the application's name in a notification or
    | any other location as required by the application or its packages.
    |
    */

    'name' => env('APP_NAME', 'Laravel'),

    //prod
    // The website people open from emails and notifications. APP_WEB_URL when the website is not at APP_URL (the
    // API's own address), e.g. locally the app is on :81 and the API on :8000; otherwise APP_URL as before.
    'app_url' => env('APP_WEB_URL') ?: env('APP_URL', 'http://localhost:81/'),
    'frontend_url' => env('FRONTEND_URL', 'https://tujitume.com'),

    // An organisation's workspace address. Links sent to the organisation's own people (owner and team
    // members) open there, because their session lives on that address. {slug} is the workspace name.
    // Staging: https://{slug}.beta.tujitume.com   Local: http://{slug}.localhost:81   Empty: main site only.
    'workspace_url_pattern' => env('WORKSPACE_URL_PATTERN', 'https://{slug}.tujitume.com'),
    // workspace_status values whose address links may use (comma separated); any other falls back to app_url
    'workspace_link_statuses' => array_values(array_filter(array_map('trim', explode(',', (string) env('WORKSPACE_LINK_STATUSES', 'active,pending_verification'))))),
    'api_url' => env('API_URL', 'http://127.0.0.1:8000/api/'),
    'api_base_url' => env('API_BASE_URL', 'http://127.0.0.1:8000/'),
    // Where the staff admin panel (/admin) is served: the API's own host, never the website (tujitume.com/admin is the
    // app's 404). Empty: API_BASE_URL, else the host of the current request (see App\Support\AdminUrl).
    'admin_url' => env('ADMIN_URL') ?: env('API_BASE_URL'),

    //staging
//    'app_url' => env('APP_URL', 'http://localhost:81/'),
//    'api_url' => env('API_URL', 'http://127.0.0.1:8000/api/'),
//    'api_base_url' => env('API_BASE_URL', 'http://127.0.0.1:8000/'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    // Emails of the people who may read the server error log (debug panel) outside local development
    'debug_admin_emails' => env('DEBUG_ADMIN_EMAILS', ''),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | your application so that it is used when running Artisan tasks.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    'asset_url' => env('ASSET_URL'),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. We have gone
    | ahead and set this to a sensible default for you out of the box.
    |
    */

    // The currency money is shown in (emails, notifications) when a program does not name its own
    'currency' => env('APP_CURRENCY', 'KES'),

    'timezone' => 'UTC',

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by the translation service provider. You are free to set this value
    | to any of the locales which will be supported by the application.
    |
    */

    'locale' => 'en',

    /*
    |--------------------------------------------------------------------------
    | Application Fallback Locale
    |--------------------------------------------------------------------------
    |
    | The fallback locale determines the locale to use when the current one
    | is not available. You may change the value to correspond to any of
    | the language folders that are provided through your application.
    |
    */

    'fallback_locale' => 'en',

    /*
    |--------------------------------------------------------------------------
    | Faker Locale
    |--------------------------------------------------------------------------
    |
    | This locale will be used by the Faker PHP library when generating fake
    | data for your database seeds. For example, this will be used to get
    | localized telephone numbers, street address information and more.
    |
    */

    'faker_locale' => 'en_US',

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is used by the Illuminate encrypter service and should be set
    | to a random, 32 character string, otherwise these encrypted strings
    | will not be safe. Please do this before deploying an application!
    |
    */

    'key' => env('APP_KEY'),

    'cipher' => 'AES-256-CBC',

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache"
    |
    */

    'maintenance' => [
        'driver' => 'file',
        // 'store' => 'redis',
    ],

    /*
    |--------------------------------------------------------------------------
    | Autoloaded Service Providers
    |--------------------------------------------------------------------------
    |
    | The service providers listed here will be automatically loaded on the
    | request to your application. Feel free to add your own services to
    | this array to program expanded functionality to your applications.
    |
    */

    'providers' => ServiceProvider::defaultProviders()->merge([
        /*
         * Package Service Providers...
         */

        /*
         * Application Service Providers...
         */
        App\Providers\AppServiceProvider::class,
        App\Providers\AuthServiceProvider::class,
        App\Providers\BroadcastServiceProvider::class, // /api/broadcasting/auth for the private chat and notification channels
        App\Providers\EventServiceProvider::class,
        App\Providers\RouteServiceProvider::class,
        \Safaricom\Mpesa\MpesaServiceProvider::class,
        App\Providers\NotificationServiceProvider::class,
        App\Providers\MatchServiceProvider::class,
        App\Providers\AiListingServiceProvider::class,
        // Commercial module (pricing, proposals, credits, metering, invoices); behind config('commercial.enabled'). Remove this line with the module.
        App\Modules\Commercial\CommercialServiceProvider::class,
        App\Modules\Access\AccessServiceProvider::class, // program expansion: roles, permissions and team structure (behind ACCESS_ENGINE_ENABLED)
        App\Modules\Approvals\ApprovalsServiceProvider::class, // program expansion Phase 2: approval templates engine (behind APPROVALS_MODULE_ENABLED)
        App\Modules\Cohorts\CohortsServiceProvider::class, // program expansion Phase 3: Cohort Management (behind COHORTS_MODULE_ENABLED)
        App\Modules\Calendar\CalendarServiceProvider::class, // program expansion Phase 4: round activities, calendar and attendance (behind CALENDAR_MODULE_ENABLED)
        App\Modules\SecureFiles\SecureFilesServiceProvider::class, // program expansion: scanned, quarantined uploads (FILE_SCANNER)
        App\Modules\Groups\GroupsServiceProvider::class, // program expansion Phase 7: group messaging and files (behind GROUPS_MODULE_ENABLED)
        App\Modules\Trainers\TrainersServiceProvider::class, // program expansion Phase 5: trainers and facilitators (behind TRAINERS_MODULE_ENABLED)
        App\Modules\Library\LibraryServiceProvider::class, // program expansion Phase 6: Program Library (behind LIBRARY_MODULE_ENABLED)
        App\Modules\Surveys\SurveysServiceProvider::class, // program expansion Phase 8: program surveys (behind SURVEYS_MODULE_ENABLED)
        App\Modules\Delegation\DelegationServiceProvider::class, // program expansion Phase 9: delegation and handover (behind DELEGATION_MODULE_ENABLED)
        App\Modules\Governance\GovernanceServiceProvider::class, // program expansion Phase 9: audit and governance (behind GOVERNANCE_MODULE_ENABLED)
        App\Modules\Meetings\MeetingsServiceProvider::class, // program expansion Phase 10B: shared meetings (behind MEETINGS_MODULE_ENABLED)
        App\Providers\SiteVisitMeetingsServiceProvider::class, // program expansion Phase 10D: online site visits (behind MEETINGS_MODULE_ENABLED)
        App\Modules\Mentorship\MentorshipServiceProvider::class, // program expansion Phase 10C: mentorship milestones (behind MENTORSHIP_MODULE_ENABLED)
        App\Modules\AvenzaPayments\AvenzaPaymentsServiceProvider::class, // temporary: Avenza invoice payments
        //ConsoleTVs\Profanity\ProfanityServiceProvider::class,
    ])->toArray(),

    /*
    |--------------------------------------------------------------------------
    | Class Aliases
    |--------------------------------------------------------------------------
    |
    | This array of class aliases will be registered when this application
    | is started. However, feel free to register as many as you wish as
    | the aliases are "lazy" loaded so they don't hinder performance.
    |
    */

    'aliases' => Facade::defaultAliases()->merge([
        // 'Example' => App\Facades\Example::class,
        'Mpesa'=> \Safaricom\Mpesa\MpesaServiceProvider::class,
        //'Profanity' => ConsoleTVs\Profanity\Facades\Profanity::class,
    ])->toArray(),

];
