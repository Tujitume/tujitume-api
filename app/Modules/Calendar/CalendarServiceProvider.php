<?php

namespace App\Modules\Calendar;

use App\Models\Programs\Rounds\ProgramRound;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\RouteMap;
use App\Modules\Calendar\Console\SendSessionReminders;
use App\Modules\Calendar\Contracts\CalendarSync;
use App\Modules\Calendar\Contracts\LibraryLookup;
use App\Modules\Calendar\Contracts\NullCalendarSync;
use App\Modules\Calendar\Contracts\SurveyLookup;
use App\Modules\Calendar\Contracts\TableLookup;
use App\Modules\Calendar\Listeners\SyncCohortAttendees;
use App\Modules\Calendar\Services\AttendeeService;
use App\Modules\Calendar\Services\CompletionService;
use App\Modules\Calendar\Services\ConflictFinder;
use App\Modules\Calendar\Services\ReportService;
use App\Modules\Calendar\Services\SessionNotifier;
use App\Modules\Calendar\Services\SessionService;
use App\Modules\Calendar\Support\RoundActivity;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Round activities, calendar, scheduling and attendance (program expansion, Phase 4; module key "calendar"). Off by
 * default (CALENDAR_MODULE_ENABLED, config/program_modules.php): its routes answer 404, rounds look exactly as before
 * (activity_type hidden), the reminder command and the cohort listener do nothing.
 * To remove it: delete app/Modules/Calendar, routes/api/calendar.php, config/calendar_module.php,
 * resources/views/calendar, the 2026_12_23_3000xx migrations (roll back first), this provider's line in
 * config/app.php, its line in app/Console/Kernel.php and its two groups in config/status.php.
 */
class CalendarServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([AttendeeService::class, ConflictFinder::class, SessionNotifier::class, SessionService::class, ReportService::class, CompletionService::class] as $class) {
            $this->app->singleton($class);
        }
        // Q-18: .ics and email first; Google sync is a stub until credentials exist
        $this->app->bindIf(CalendarSync::class, NullCalendarSync::class);
        // Library items (Phase 6) and surveys (Phase 8) referenced by a session: a read-only look at their tables
        $this->app->bindIf(LibraryLookup::class, fn () => new TableLookup('library_items', 'library'));
        $this->app->bindIf(SurveyLookup::class, fn () => new TableLookup('surveys', 'surveys'));
    }

    public function boot(): void
    {
        RouteMap::extend(require __DIR__.'/route_permissions.php');
        AccessAudit::register([
            'session_created', 'session_updated', 'session_published', 'session_rescheduled', 'session_cancelled', 'session_completed',
            'session_deleted', 'participants_changed', 'attendance_marked', 'checkin_recorded', 'checkin_code_rotated', 'invitations_sent',
            'conflict_overridden', 'round_activity_changed', 'attendance_exported', 'attendance_requirement_changed',
        ]);

        RateLimiter::for('calendar-changes', fn (Request $request) => Limit::perMinute(30)->by('calendar-changes:'.($request->user()?->id ?: $request->ip())));
        // QR and guest check-in: 10 a minute per person (or address)
        RateLimiter::for('calendar-checkin', fn (Request $request) => Limit::perMinute(10)->by('calendar-checkin:'.($request->user()?->id ?: $request->ip())));

        $this->loadRoutesFrom(base_path('routes/api/calendar.php'));

        if ($this->app->runningInConsole()) {
            $this->commands([SendSessionReminders::class]);
        }

        // The round's activity type is shown only while the module is on for the round's organization
        ProgramRound::retrieved(fn (ProgramRound $round) => RoundActivity::hideUnlessOn($round));

        if (class_exists(\App\Modules\Cohorts\Events\CohortMembershipChanged::class)) {
            Event::listen(\App\Modules\Cohorts\Events\CohortMembershipChanged::class, SyncCohortAttendees::class);
        }

        Event::listen(\Illuminate\Queue\Events\JobProcessing::class, fn () => RoundActivity::forget());
    }
}
