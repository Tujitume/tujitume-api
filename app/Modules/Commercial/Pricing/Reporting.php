<?php

namespace App\Modules\Commercial\Pricing;

use App\Models\Organizations\Organization;
use App\Modules\Commercial\Credits\PausedWork;
use App\Modules\Commercial\Models\Allotment;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\PeriodClose;
use App\Modules\Commercial\Models\TimeEntry;
use App\Modules\Commercial\Models\UsageEvent;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Micros;
use App\Modules\Commercial\Policy\Guardrails;
use App\Modules\Commercial\Policy\PricingPolicy;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * INTERNAL reports (staff only): cost, revenue and margin by customer / program / AI action; customer-triggered
 * usage vs retries / failures / internal tests; credits sold vs consumed; free-tier cost flagged; and the evidence
 * pack for future Bronze/Silver/Gold tiers (read-only counts from existing program tables, no new tracking in core).
 */
class Reporting
{
    public const FREE_TIER_NOTE = 'Actual AI cost is near zero while providers run on free tiers, so margins on actual cost look high. Prices use the reference (paid-equivalent) cost on the rate card.';

    public function margin(string $groupBy, ?string $from, ?string $to, ?int $organizationId = null): array
    {
        [$start, $end] = $this->range($from, $to);
        $events = UsageEvent::query()->whereBetween('occurred_at', [$start, $end])->when($organizationId, fn ($q) => $q->where('organization_id', $organizationId));
        $creditValue = (PricingPolicy::active() ?? PricingPolicy::forCalculator())->creditValue();
        $col = match ($groupBy) { 'program' => 'program_id', 'action' => 'action_type', default => 'organization_id' };
        $rows = (clone $events)->selectRaw("{$col} as k, count(*) as events, sum(loaded_cost_micros) as cost, sum(direct_cost_micros) as direct, sum(credits_charged) as credits, sum(payg_credits) as payg, sum(case when free_tier then 1 else 0 end) as free_events")
            ->groupBy($col)->get();
        $names = match ($groupBy) {
            'program' => DB::table('programs')->whereIn('id', $rows->pluck('k')->filter())->pluck('program_title', 'id'),
            'customer' => Organization::whereIn('id', $rows->pluck('k')->filter())->pluck('name', 'id'),
            default => \App\Modules\Commercial\Models\ActionType::pluck('label', 'key'),
        };
        $invoiced = $groupBy === 'customer' ? Invoice::whereNotIn('status', ['draft', 'void'])->whereBetween('issue_date', [$start->toDateString(), $end->toDateString()])
            ->selectRaw('organization_id, sum(total_minor) as t')->groupBy('organization_id')->pluck('t', 'organization_id') : collect();

        $out = $rows->map(function ($r) use ($names, $creditValue, $invoiced, $groupBy) {
            $creditRevenue = Micros::ofDecimal(Dec::mul(Dec::fixed((string) ($r->credits ?? '0'), 4), $creditValue))->toMoney()->minor;
            $revenue = $groupBy === 'customer' ? (int) ($invoiced[$r->k] ?? 0) : $creditRevenue;
            $costMinor = Micros::of((int) $r->cost)->toMoney()->minor;

            return ['key' => $r->k, 'name' => $names[$r->k] ?? (string) $r->k, 'events' => (int) $r->events,
                'loaded_cost_micros' => (int) $r->cost, 'direct_cost_micros' => (int) $r->direct, 'credits_charged' => Dec::fixed((string) ($r->credits ?? '0'), 4),
                'credit_revenue_minor' => $creditRevenue, 'revenue_minor' => $revenue, 'ai_margin_pct' => Guardrails::marginOf($creditRevenue, $costMinor),
                'free_tier_events' => (int) $r->free_events, 'free_tier_flag' => (int) $r->free_events > 0];
        })->values()->all();

        return ['group_by' => $groupBy, 'from' => $start->toDateString(), 'to' => $end->toDateString(), 'rows' => $out, 'note' => self::FREE_TIER_NOTE];
    }

    public function usageClasses(?string $from, ?string $to): array
    {
        [$start, $end] = $this->range($from, $to);

        return UsageEvent::whereBetween('occurred_at', [$start, $end])
            ->selectRaw('usage_class, action_type, count(*) as events, sum(loaded_cost_micros) as cost, sum(credits_charged) as credits')
            ->groupBy('usage_class', 'action_type')->get()
            ->map(fn ($r) => ['usage_class' => $r->usage_class, 'action_type' => $r->action_type, 'events' => (int) $r->events, 'loaded_cost_micros' => (int) $r->cost,
                'credits_charged' => Dec::fixed((string) ($r->credits ?? '0'), 4)])->all();
    }

    public function freeTier(?string $from, ?string $to): array
    {
        [$start, $end] = $this->range($from, $to);

        return ['note' => self::FREE_TIER_NOTE, 'rows' => UsageEvent::whereBetween('occurred_at', [$start, $end])
            ->selectRaw('provider, model, free_tier, count(*) as events, sum(tokens_in) as tin, sum(tokens_out) as tout, sum(direct_cost_micros) as direct')
            ->groupBy('provider', 'model', 'free_tier')->get()
            ->map(fn ($r) => ['provider' => $r->provider, 'model' => $r->model, 'free_tier' => (bool) $r->free_tier, 'events' => (int) $r->events,
                'tokens_in' => (int) $r->tin, 'tokens_out' => (int) $r->tout, 'direct_cost_micros' => (int) $r->direct])->all()];
    }

    public function creditsSoldVsConsumed(?string $from, ?string $to): array
    {
        [$start, $end] = $this->range($from, $to);
        $allotted = Allotment::whereBetween('valid_from', [$start, $end])->selectRaw('source, sum(credits_total) as c, sum(price_minor) as p')->groupBy('source')->get()
            ->map(fn ($r) => ['source' => $r->source, 'credits' => Dec::fixed((string) ($r->c ?? '0'), 4), 'price_minor' => (int) $r->p])->all();
        $consumed = Dec::fixed((string) (UsageEvent::whereBetween('occurred_at', [$start, $end])->sum('credits_charged') ?: '0'), 4);
        $payg = Dec::fixed((string) (UsageEvent::whereBetween('occurred_at', [$start, $end])->sum('payg_credits') ?: '0'), 4);

        return ['allotted' => $allotted, 'consumed' => $consumed, 'payg' => $payg];
    }

    /** Evidence pack: one row per contracted / launched customer (Appendix A, eight categories). */
    public function evidencePack(): array
    {
        $orgIds = Contract::whereNotNull('organization_id')->distinct()->pluck('organization_id');
        $rows = [];
        foreach ($orgIds as $orgId) {
            $org = Organization::find($orgId);
            $programIds = PausedWork::programIdsFor((int) $orgId);
            $count = fn (string $table, string $col = 'program_id') => Schema::hasTable($table) && Schema::hasColumn($table, $col) ? DB::table($table)->whereIn($col, $programIds)->count() : null;
            $roundIds = Schema::hasTable('program_rounds') ? DB::table('program_rounds')->whereIn('program_id', $programIds)->pluck('id') : collect();
            $appIds = DB::table('program_applications')->whereIn('program_id', $programIds)->pluck('id');
            $hours = TimeEntry::where('organization_id', $orgId)->selectRaw('type, sum(hours) as h')->groupBy('type')->pluck('h', 'type');
            $aiByAction = UsageEvent::where('organization_id', $orgId)->selectRaw('action_type, sum(loaded_cost_micros) as c')->groupBy('action_type')->pluck('c', 'action_type');
            $close = PeriodClose::where('organization_id', $orgId)->orderByDesc('period')->first();
            $lead = Lead::where('organization_id', $orgId)->latest('id')->first() ?? Lead::find(Contract::where('organization_id', $orgId)->value('lead_id'));
            $programs = max(1, $programIds->count());
            $rows[] = [
                'organization' => $org?->name, 'organization_id' => (int) $orgId,
                'programs' => $programIds->count(), 'applications' => $appIds->count(), 'applications_per_program' => Dec::fixed(Dec::div($appIds->count(), $programs), 1),
                'documents' => $this->documentCount($appIds),
                'users' => DB::table('users')->where('organization_id', $orgId)->count(),
                'reviewers' => Schema::hasTable('reviewer_application_assignments') ? DB::table('reviewer_application_assignments')->whereIn('round_id', $roundIds)->distinct()->count('reviewer_id') : null,
                'review_rounds' => $roundIds->count(),
                'milestones' => Schema::hasTable('program_milestones') ? (Schema::hasColumn('program_milestones', 'application_id') ? DB::table('program_milestones')->whereIn('application_id', $appIds)->count() : $count('program_milestones')) : null,
                'verification_actions' => $this->verificationCount($appIds),
                'ai_cost_by_action' => collect($aiByAction)->map(fn ($c) => Micros::of((int) $c)->toDecimal(2))->all(),
                'implementation_hours' => (string) ($hours['implementation'] ?? '0'), 'support_hours' => (string) (($hours['support'] ?? 0) + ($hours['account_management'] ?? 0)),
                'custom_work_hours' => (string) ($hours['custom_work'] ?? '0'),
                'integration_tags' => $lead?->integration_tags ?? [], 'gross_margin_pct' => $close?->summary['gross_margin_pct'] ?? null,
                'feature_adoption' => [
                    'ai_reviews' => UsageEvent::where('organization_id', $orgId)->where('action_type', 'application_review')->where('usage_class', 'customer')->count(),
                    'ocr_pages' => (int) UsageEvent::where('organization_id', $orgId)->where('action_type', 'ocr_page')->sum('pages'),
                    'imports_ai' => UsageEvent::where('organization_id', $orgId)->where('action_type', 'import_mapping')->count(),
                ],
                'staff_notes' => $lead?->staff_notes,
            ];
        }

        return $rows;
    }

    private function documentCount($appIds): ?int
    {
        foreach (['application_documents', 'program_application_documents', 'round_documents'] as $t) {
            if (Schema::hasTable($t) && Schema::hasColumn($t, 'application_id')) return DB::table($t)->whereIn('application_id', $appIds)->count();
        }

        return null;
    }

    private function verificationCount($appIds): ?int
    {
        if (! Schema::hasTable('milestone_verifications') || ! Schema::hasTable('program_milestones') || ! Schema::hasColumn('program_milestones', 'application_id')) return null;
        $col = Schema::hasColumn('milestone_verifications', 'milestone_id') ? 'milestone_id' : (Schema::hasColumn('milestone_verifications', 'program_milestone_id') ? 'program_milestone_id' : null);
        if (! $col) return null;

        return DB::table('milestone_verifications')->whereIn($col, DB::table('program_milestones')->whereIn('application_id', $appIds)->select('id'))->count();
    }

    /** CSV with formula-injection neutralized (cells starting with = + - @ tab CR are prefixed with '). */
    public static function csv(array $rows): string
    {
        if (! $rows) return '';
        $flat = array_map(fn ($r) => array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, $r), $rows);
        $h = fopen('php://temp', 'r+');
        fputcsv($h, array_keys($flat[0]));
        foreach ($flat as $row) fputcsv($h, array_map([self::class, 'cell'], $row));
        rewind($h);

        return stream_get_contents($h);
    }

    public static function cell(mixed $v): string
    {
        $s = (string) ($v ?? '');

        return preg_match('/^[=+\-@\t\r]/', $s) ? "'".$s : $s;
    }

    private function range(?string $from, ?string $to): array
    {
        $start = $from ? Carbon::parse($from)->startOfDay() : now()->startOfMonth();
        $end = $to ? Carbon::parse($to)->endOfDay() : now()->endOfMonth();

        return [$start, $end];
    }
}
