<?php

namespace App\Modules\Delegation;

use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\RouteMap;
use App\Modules\Delegation\Console\SweepDelegations;
use App\Modules\Delegation\Services\DelegationService;
use App\Modules\Delegation\Support\ApprovalTasks;
use App\Modules\Delegation\Support\DelegatedAccess;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Delegation and handover (program expansion, Phase 9; docs/program-expansion/PHASE9_DESIGN.md). Off by default
 * (DELEGATION_MODULE_ENABLED and the per-organization switch). While off: its routes answer 404, no delegated access
 * exists and the approvals resolver answers nobody.
 * To remove it: delete app/Modules/Delegation, routes/api/delegation.php, resources/views/delegation, the
 * 2026_12_23_800001 migration (roll back first), this provider's line in config/app.php, its schedule line in
 * app/Console/Kernel.php and AccessEngine::addRoleSource (harmless when nothing registers).
 */
class DelegationServiceProvider extends ServiceProvider
{
    public const ACTIONS = [
        'delegation_created', 'delegation_accepted', 'delegation_rejected', 'delegation_cancelled', 'delegation_started',
        'delegation_expired', 'delegation_reclaimed', 'delegation_completed', 'delegation_ended',
    ];

    public function register(): void
    {
        $this->app->singleton(DelegationService::class);
    }

    public function boot(): void
    {
        RouteMap::extend(require __DIR__.'/route_permissions.php');
        AccessAudit::register(self::ACTIONS);
        RateLimiter::for('delegation-changes', fn (Request $r) => Limit::perMinute(30)->by('delegation-changes:'.($r->user()?->id ?: $r->ip())));

        // The roles a working temporary delegation passes on, through the access engine
        AccessEngine::addRoleSource('delegation', [DelegatedAccess::class, 'rolesFor'], [DelegatedAccess::class, 'key'], [DelegatedAccess::class, 'holdersOf']);
        // A working delegation with approvals lets the recipient decide the delegator's approvals, on their behalf
        ApprovalTasks::registerResolver([DelegatedAccess::class, 'delegateFor']);

        if ($this->app->runningInConsole()) {
            $this->commands([SweepDelegations::class]);
        }
        $this->loadRoutesFrom(base_path('routes/api/delegation.php'));
    }
}
