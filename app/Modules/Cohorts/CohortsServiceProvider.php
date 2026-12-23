<?php

namespace App\Modules\Cohorts;

use App\Modules\Access\AccessAudit;
use App\Modules\Access\RouteMap;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Cohort Management (program expansion, Phase 3; Q-01 a, Q-02): cohorts of a program's participants, their joining and
 * leaving, and cohort staff through the access engine's cohort scope. Behind config('program_modules.modules.cohorts')
 * and the organization's switch: while off, its routes answer 404 and the deal room works as before.
 * To remove it: delete app/Modules/Cohorts, routes/api/cohorts.php, the 2026_12_23_2000xx migrations (roll back first),
 * this provider's line in config/app.php and the cohort branches listed in docs/program-expansion/PHASE3_DESIGN.md
 * section 5.
 */
class CohortsServiceProvider extends ServiceProvider
{
    public const AUDIT_ACTIONS = [
        'cohort_created', 'cohort_updated', 'cohort_archived', 'cohort_deleted',
        'cohort_member_added', 'cohort_member_removed', 'cohort_member_moved', 'cohort_exported',
    ];

    public function register(): void
    {
        foreach ([Services\CohortService::class, Services\MembershipService::class, Services\CohortStaffService::class] as $class) {
            $this->app->singleton($class);
        }
    }

    public function boot(): void
    {
        RouteMap::extend(require __DIR__.'/route_permissions.php');
        AccessAudit::register(self::AUDIT_ACTIONS);
        RateLimiter::for('cohorts-changes', fn (Request $request) => Limit::perMinute(30)
            ->by('cohorts-changes:'.($request->user()?->id ?: $request->ip())));
        $this->loadRoutesFrom(base_path('routes/api/cohorts.php'));
    }
}
