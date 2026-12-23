<?php

namespace App\Modules\Approvals;

use App\Modules\Access\AccessAudit;
use App\Modules\Access\RouteMap;
use App\Modules\Approvals\Adapters\FundingRelease;
use App\Modules\Approvals\Console\SweepCommand;
use App\Modules\Approvals\Services\Engine;
use App\Modules\Approvals\Services\TemplateService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * The approval templates engine (program expansion, Phase 2): templates with ordered steps, approver roles and people,
 * quorum, checkpoints, signatures, editable fields, conditions, bypass roles and versions; requests with submit,
 * approve, reject, return and resubmit, deadlines, reminders, escalation, delegates and no self-approval. Behind
 * APPROVALS_MODULE_ENABLED and the organization's switch (App\Modules\Access\Modules): while off, its routes answer 404
 * and ApprovalGate::requires() is false, so every flow works as before. Other modules use ApprovalGate.
 * To remove it: delete app/Modules/Approvals, routes/api/approvals.php, resources/views/approvals, the 2026_12_23_100001
 * migration (roll back first), this provider's line in config/app.php, the approvals:sweep line in
 * app/Console/Kernel.php, app/Service/Pending/Scenarios/Approvals and the seams listed in PHASE2_REPORT.md.
 */
class ApprovalsServiceProvider extends ServiceProvider
{
    public const AUDIT_ACTIONS = [
        'approval_template_created', 'approval_template_updated', 'approval_template_activated', 'approval_template_deactivated',
        'approval_template_deleted', 'approval_submitted', 'approval_bypassed', 'approval_decided', 'approval_returned',
        'approval_resubmitted', 'approval_escalated', 'approval_reassigned', 'approval_voided', 'approval_cancelled',
        'approval_completed', 'approval_action_failed', 'approval_funds_released',
    ];

    public function register(): void
    {
        $this->app->singleton(Engine::class);
        $this->app->singleton(TemplateService::class);
    }

    public function boot(): void
    {
        RouteMap::extend(require __DIR__.'/route_permissions.php');
        AccessAudit::register(self::AUDIT_ACTIONS);

        // The first adapter (Q-04): funding release. Its seam is in ProgramDisbursementController::releaseFunds.
        ApprovalGate::handler(FundingRelease::PERMISSION, FundingRelease::class);

        RateLimiter::for('approvals-changes', fn (Request $r) => Limit::perMinute((int) config('approvals_module.changes_per_minute', 30))
            ->by('approvals-changes:'.($r->user()?->id ?: $r->ip())));

        $this->loadRoutesFrom(base_path('routes/api/approvals.php'));

        if ($this->app->runningInConsole()) {
            $this->commands([SweepCommand::class]);
        }
    }
}
