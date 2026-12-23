<?php

namespace App\Modules\Surveys;

use App\Modules\Access\AccessAudit;
use App\Modules\Access\RouteMap;
use App\Modules\Surveys\Console\RunSurveys;
use App\Modules\Surveys\Listeners\SurveyListeners;
use App\Modules\Surveys\Services\SurveyAudience;
use App\Modules\Surveys\Services\SurveyNotifier;
use App\Modules\Surveys\Services\SurveyResponder;
use App\Modules\Surveys\Services\SurveyResults;
use App\Modules\Surveys\Services\SurveyRunner;
use App\Modules\Surveys\Services\SurveyService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Program surveys (program expansion, Phase 8; docs/program-expansion/PHASE8_DESIGN.md). Off unless
 * SURVEYS_MODULE_ENABLED, the access engine and the organization's switch are on: its routes answer 404, the listeners
 * and the scheduled run do nothing. To remove it: delete app/Modules/Surveys, routes/api/surveys.php, the
 * 2026_12_23_7000xx migration (roll back first), resources/views/surveys, the pending scenario
 * app/Service/Pending/Scenarios/Surveys and this provider's line in config/app.php.
 */
class SurveysServiceProvider extends ServiceProvider
{
    public const AUDIT_ACTIONS = [
        'survey_created', 'survey_updated', 'survey_published', 'survey_closed', 'survey_archived', 'survey_deleted',
        'survey_exported', 'survey_reminder_sent', 'survey_response_submitted',
    ];

    /** Written in Phase 4 by the calendar module; listened to only once it exists */
    public const SESSION_COMPLETED = 'App\\Modules\\Calendar\\Events\\SessionCompleted';

    public const COHORT_CHANGED = 'App\\Modules\\Cohorts\\Events\\CohortMembershipChanged';

    public function register(): void
    {
        foreach ([SurveyNotifier::class, SurveyAudience::class, SurveyService::class, SurveyResponder::class, SurveyResults::class, SurveyRunner::class] as $class) {
            $this->app->singleton($class);
        }
    }

    public function boot(): void
    {
        RouteMap::extend(require __DIR__.'/route_permissions.php');
        AccessAudit::register(self::AUDIT_ACTIONS);

        RateLimiter::for('surveys-changes', fn (Request $r) => Limit::perMinute(60)->by('surveys-changes:'.($r->user()?->id ?: $r->ip())));
        // Saving a draft as the person types, and sending: generous, but not a flood
        RateLimiter::for('surveys-answers', fn (Request $r) => Limit::perMinute(60)->by('surveys-answers:'.($r->user()?->id ?: $r->ip())));

        $this->loadRoutesFrom(base_path('routes/api/surveys.php'));

        if (class_exists(self::COHORT_CHANGED)) {
            Event::listen(self::COHORT_CHANGED, [SurveyListeners::class, 'cohortChanged']);
        }
        if (class_exists(self::SESSION_COMPLETED)) {
            Event::listen(self::SESSION_COMPLETED, [SurveyListeners::class, 'sessionCompleted']);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([RunSurveys::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('surveys:run')->everyFifteenMinutes()->withoutOverlapping(30)->onOneServer();
        });
    }
}
