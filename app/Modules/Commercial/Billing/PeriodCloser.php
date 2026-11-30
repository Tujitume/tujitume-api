<?php

namespace App\Modules\Commercial\Billing;

use App\Modules\Commercial\Costing\CostCatalog;
use App\Modules\Commercial\Costing\LoadedCostCalculator;
use App\Modules\Commercial\Models\Allotment;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\CostAllocation;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Models\PeriodClose;
use App\Modules\Commercial\Models\TimeEntry;
use App\Modules\Commercial\Models\UsageEvent;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Micros;
use App\Modules\Commercial\Policy\Guardrails;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Monthly close (idempotent per organization and period): applies per-period allocation rules and platform cost
 * items (by driver share), finalizes usage summaries, and stores the INTERNAL margin snapshot per customer.
 * Usage invoice lines (PAYG accruals) are produced by InvoiceBuilder::period on each billing date.
 */
class PeriodCloser
{
    public function __construct(private CostCatalog $catalog = new CostCatalog(), private LoadedCostCalculator $loaded = new LoadedCostCalculator())
    {
    }

    public function close(string $period): array
    {
        $start = Carbon::parse($period.'-01')->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $orgIds = Contract::whereIn('status', ['active', 'suspended', 'ended'])->whereDate('start_date', '<=', $end)->whereNotNull('organization_id')->distinct()->pluck('organization_id');
        $customers = max(1, $orgIds->count());
        $out = [];
        foreach ($orgIds as $orgId) {
            $out[$orgId] = DB::transaction(fn () => $this->closeOrg((int) $orgId, $period, $start, $end, $customers));
        }

        return $out;
    }

    private function closeOrg(int $orgId, string $period, Carbon $start, Carbon $end, int $customers): array
    {
        $events = UsageEvent::where('organization_id', $orgId)->whereBetween('occurred_at', [$start, $end]);
        // per_period allocation rules
        foreach ($this->loaded->rules($end) as $rule) {
            if ($rule->method !== 'per_period') continue;
            CostAllocation::updateOrCreate(['organization_id' => $orgId, 'period' => $period, 'component' => $rule->component],
                ['amount_micros' => Dec::toInt(Dec::input($rule->value)), 'driver_values' => ['rule_id' => $rule->id, 'version' => $rule->version]]);
        }
        // platform operating cost by driver share
        $drivers = $this->drivers($orgId);
        $platform = $this->catalog->allocate($drivers, null, $customers, $end);
        CostAllocation::updateOrCreate(['organization_id' => $orgId, 'period' => $period, 'component' => 'platform_operating'],
            ['amount_micros' => $platform['total']->value, 'driver_values' => ['drivers' => $drivers, 'items' => $platform['items']]]);
        // support / account management hours
        $support = $this->catalog->hoursCost(TimeEntry::where('organization_id', $orgId)->whereIn('type', ['support', 'account_management'])
            ->whereBetween('entry_date', [$start->toDateString(), $end->toDateString()])->get(['role', 'hours'])->map(fn ($t) => ['role' => $t->role, 'hours' => (string) $t->hours])->all(), $end);
        CostAllocation::updateOrCreate(['organization_id' => $orgId, 'period' => $period, 'component' => 'support_hours'],
            ['amount_micros' => $support['total']->value, 'driver_values' => ['lines' => $support['lines']]]);

        $aiCost = (int) (clone $events)->sum('loaded_cost_micros');
        $periodAlloc = (int) CostAllocation::where('organization_id', $orgId)->where('period', $period)->whereNotIn('component', ['platform_operating', 'support_hours'])->sum('amount_micros');
        $revenueMinor = (int) Invoice::where('organization_id', $orgId)->whereNotIn('status', ['draft', 'void'])->whereBetween('issue_date', [$start->toDateString(), $end->toDateString()])->sum('total_minor');
        $costMicros = $aiCost + $periodAlloc + $platform['total']->value + $support['total']->value;
        $costMinor = Micros::of($costMicros)->toMoney()->minor;
        $byClass = (clone $events)->selectRaw('usage_class, count(*) as n, sum(loaded_cost_micros) as cost, sum(credits_charged) as credits')->groupBy('usage_class')->get()
            ->mapWithKeys(fn ($r) => [$r->usage_class => ['events' => (int) $r->n, 'cost_micros' => (int) $r->cost, 'credits' => Dec::fixed((string) ($r->credits ?? '0'), 4)]])->all();

        $summary = [
            'period' => $period, 'revenue_minor' => $revenueMinor, 'cost_minor' => $costMinor,
            'components_micros' => ['ai_loaded' => $aiCost, 'period_allocations' => $periodAlloc, 'platform_operating' => $platform['total']->value, 'support_hours' => $support['total']->value],
            'gross_margin_pct' => Guardrails::marginOf($revenueMinor, $costMinor),
            'credits_allotted' => Dec::fixed((string) (Allotment::where('organization_id', $orgId)->whereBetween('valid_from', [$start, $end])->sum('credits_total') ?: '0'), 4),
            'credits_consumed' => Dec::fixed((string) ((clone $events)->sum('credits_charged') ?: '0'), 4),
            'usage_classes' => $byClass, 'free_tier_events' => (clone $events)->where('free_tier', true)->count(),
            'closed_at' => now()->toIso8601String(),
        ];
        PeriodClose::updateOrCreate(['organization_id' => $orgId, 'period' => $period], ['summary' => $summary]);

        return $summary;
    }

    /** Driver values for one organization from existing program tables (read-only). */
    public function drivers(int $orgId): array
    {
        $programIds = \App\Modules\Commercial\Credits\PausedWork::programIdsFor($orgId);

        return [
            'applications' => DB::table('program_applications')->whereIn('program_id', $programIds)->count(),
            'programs' => $programIds->count(),
            'users' => DB::table('users')->where('organization_id', $orgId)->count(),
        ];
    }
}
