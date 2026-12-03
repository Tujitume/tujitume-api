<?php

namespace App\Modules\Commercial\Http\Controllers\Admin;

use App\Modules\Commercial\Credits\CreditLedger;
use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Models\AuditLog;
use App\Modules\Commercial\Models\MeteringFailure;
use App\Modules\Commercial\Models\UsageEvent;
use App\Modules\Commercial\Pricing\Reporting;
use App\Modules\Commercial\Support\StaffAccess;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** INTERNAL reports, evidence pack (CSV), metering health, audit log, and the console's "who am I". */
class ReportAdminController extends Controller
{
    use Responds;

    public function margin(Request $request, Reporting $r)
    {
        $data = $r->margin($request->query('group_by', 'customer'), $request->query('from'), $request->query('to'), $request->integer('organization_id') ?: null);

        return $request->query('export') === 'csv' ? $this->csv($data['rows'], 'margin.csv') : $this->ok('Margin report.', $data);
    }

    public function usageClasses(Request $request, Reporting $r)
    {
        $rows = $r->usageClasses($request->query('from'), $request->query('to'));

        return $request->query('export') === 'csv' ? $this->csv($rows, 'usage-classes.csv') : $this->ok('Usage classes.', $rows);
    }

    public function freeTier(Request $request, Reporting $r)
    {
        return $this->ok('Free-tier cost.', $r->freeTier($request->query('from'), $request->query('to')));
    }

    public function credits(Request $request, Reporting $r)
    {
        return $this->ok('Credits sold vs consumed.', $r->creditsSoldVsConsumed($request->query('from'), $request->query('to')));
    }

    public function evidence(Request $request, Reporting $r)
    {
        $rows = $r->evidencePack();

        return $request->query('export') === 'csv' ? $this->csv($rows, 'evidence-pack.csv') : $this->ok('Evidence pack.', $rows);
    }

    public function usageEvents(Request $request)
    {
        $q = UsageEvent::query()->when($request->integer('organization_id'), fn ($q, $id) => $q->where('organization_id', $id))
            ->when($request->query('usage_class'), fn ($q, $c) => $q->where('usage_class', $c))->when($request->query('action_type'), fn ($q, $a) => $q->where('action_type', $a))
            ->orderByDesc('id');

        return $this->ok('Usage events.', $this->paginated($q->paginate($this->perPage()), fn ($e) => $e->toArray()));
    }

    public function health(CreditLedger $ledger)
    {
        return $this->ok('Metering health.', [
            'flags' => ['enabled' => (bool) config('commercial.enabled'), 'metering' => (bool) config('commercial.metering'), 'enforcement' => config('commercial.enforcement')],
            'open_failures' => MeteringFailure::whereNull('resolved_at')->count(),
            'failures' => MeteringFailure::whereNull('resolved_at')->orderByDesc('id')->limit(50)->get(['id', 'idempotency_key', 'error', 'attempts', 'created_at']),
            'drift' => $ledger->reconcile(),
            'last_event_at' => UsageEvent::max('occurred_at'),
        ]);
    }

    public function audit(Request $request)
    {
        $q = AuditLog::query()->when($request->query('subject_type'), fn ($q, $t) => $q->where('subject_type', $t))
            ->when($request->integer('subject_id'), fn ($q, $id) => $q->where('subject_id', $id))->orderByDesc('id');

        return $this->ok('Audit log.', $this->paginated($q->paginate($this->perPage()), fn ($a) => $a->toArray()));
    }

    public function me(Request $request)
    {
        $admin = $request->user('admin');

        return $this->ok('Staff.', ['id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email, 'permissions' => StaffAccess::of((int) $admin->id),
            'flags' => ['metering' => (bool) config('commercial.metering'), 'enforcement' => config('commercial.enforcement'), 'public_tiers_enabled' => false, 'single_admin' => StaffAccess::single()]]);
    }

    private function csv(array $rows, string $name)
    {
        return response(Reporting::csv($rows), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'"']);
    }
}
