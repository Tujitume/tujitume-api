<?php

namespace App\Modules\Governance\Http\Controllers;

use App\Modules\Access\Http\Controllers\AccessController;
use App\Modules\Governance\Models\PurgeRun;
use App\Modules\Governance\Services\RetentionService;
use App\Modules\Governance\Support\AuditContext;
use App\Modules\Governance\Support\AuditModules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Audit governance (Phase 9): retention, the coverage check and the purge runs. Behind program.module:governance. */
class GovernanceController extends AccessController
{
    public function __construct(private RetentionService $retention)
    {
    }

    /** GET governance/settings */
    public function settings(Request $request): JsonResponse
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'audit.view');

        return $this->ok('Governance settings.', $this->retention->settings($organizationId));
    }

    /** PATCH governance/settings: settings.edit and audit.view */
    public function update(Request $request): JsonResponse
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'settings.edit');
        $this->need($request, 'audit.view');
        $data = $request->validate([
            'audit_retention_years' => ['required', 'integer', 'min:'.RetentionService::MIN_YEARS, 'max:'.RetentionService::MAX_YEARS],
            'confirm' => ['nullable', 'boolean'],
        ]);

        return $this->ok('Saved.', $this->retention->update($request->user(), $organizationId, (int) $data['audit_retention_years'], (bool) ($data['confirm'] ?? false)));
    }

    /** GET governance/coverage: which named audit actions exist per module, and the guide's events covered */
    public function coverage(Request $request): JsonResponse
    {
        $this->organizationId($request);
        $this->need($request, 'audit.view');

        return $this->ok('Audit coverage.', AuditModules::coverage(AuditContext::columnsReady()));
    }

    /** GET governance/purge-runs: the retention purge's last runs */
    public function purgeRuns(Request $request): JsonResponse
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'audit.view');
        $runs = PurgeRun::where('organization_id', $organizationId)->orderByDesc('id')->limit(60)->get()
            ->map(fn (PurgeRun $run) => $this->retention->presentRun($run))->values();

        return $this->ok('Retention purge runs.', ['items' => $runs]);
    }
}
