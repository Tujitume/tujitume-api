<?php

namespace App\Modules\Meetings;

use App\Modules\Access\AccessAudit;
use App\Modules\Access\RouteMap;
use App\Modules\Meetings\Console\SendMeetingReminders;
use App\Modules\Meetings\Linkables\DealRoomLinkable;
use App\Modules\Meetings\Services\MeetingNotifier;
use App\Modules\Meetings\Services\MeetingService;
use App\Modules\Meetings\Support\Linkables;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Shared Meetings (program expansion, Phase 10B, guide section 13; module key "meetings"). Off by default
 * (MEETINGS_MODULE_ENABLED, config/program_modules.php): its routes answer 404, today's meeting routes answer exactly as
 * before, the reminder command does nothing.
 * Other modules use MeetingService (book, change, cancel, markAttendance, forLinkable, freeSlots, hasOfficeHours) and
 * register their records with Linkables::register($type, LinkableResolver).
 * To remove it: delete app/Modules/Meetings, routes/api/meetings.php, the 2026_12_23_910001 migration (roll back
 * first), this provider's line in config/app.php and its line in app/Console/Kernel.php.
 */
class MeetingsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(MeetingNotifier::class);
        $this->app->singleton(MeetingService::class);
    }

    public function boot(): void
    {
        RouteMap::extend(require __DIR__.'/route_permissions.php');
        AccessAudit::register(['meeting_set', 'meeting_changed', 'meeting_cancelled', 'meeting_attendance_marked']);
        Linkables::register(DealRoomLinkable::TYPE, new DealRoomLinkable());

        RateLimiter::for('meetings-changes', fn (Request $request) => Limit::perMinute(30)->by('meetings-changes:'.($request->user()?->id ?: $request->ip())));

        $this->loadRoutesFrom(base_path('routes/api/meetings.php'));

        if ($this->app->runningInConsole()) {
            $this->commands([SendMeetingReminders::class]);
        }
    }
}
