<?php

namespace App\Modules\Governance;

use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\RouteMap;
use App\Modules\Governance\Console\PurgeAuditLog;
use App\Modules\Governance\Services\RetentionService;
use App\Modules\Governance\Support\AuditContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Audit and governance (program expansion, Phase 9; docs/program-expansion/PHASE9_DESIGN.md). Off by default
 * (GOVERNANCE_MODULE_ENABLED and the per-organization switch). Always: each audit entry records who the work was done
 * for and its session (new nullable columns, shown only with the module on). With the module on: entries cannot be
 * changed or deleted through Eloquent, retention and its purge, the audit report's filters and audited exports, the
 * coverage check.
 * To remove it: delete app/Modules/Governance, routes/api/governance.php, the 2026_12_23_800002 migration (roll back
 * first), this provider's line in config/app.php, its schedule line and the AuditReport calls in
 * OrganizationAuditLogController.
 */
class GovernanceServiceProvider extends ServiceProvider
{
    public const ACTIONS = ['retention_changed', 'audit_exported', 'audit_purged'];

    public function register(): void
    {
        $this->app->singleton(RetentionService::class);
    }

    public function boot(): void
    {
        RouteMap::extend(require __DIR__.'/route_permissions.php');
        AccessAudit::register(self::ACTIONS);
        RateLimiter::for('governance-changes', fn (Request $r) => Limit::perMinute(30)->by('governance-changes:'.($r->user()?->id ?: $r->ip())));

        OrganizationAuditLog::creating(fn (OrganizationAuditLog $log) => AuditContext::fill($log));
        OrganizationAuditLog::updating(fn (OrganizationAuditLog $log) => AuditContext::guard($log));
        OrganizationAuditLog::deleting(fn (OrganizationAuditLog $log) => AuditContext::guard($log));

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeAuditLog::class]);
        }
        $this->loadRoutesFrom(base_path('routes/api/governance.php'));
    }
}
