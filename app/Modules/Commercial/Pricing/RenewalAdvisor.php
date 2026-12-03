<?php

namespace App\Modules\Commercial\Pricing;

use App\Modules\Commercial\Costing\CostCatalog;
use App\Modules\Commercial\Credits\ThresholdAlerts;
use App\Modules\Commercial\Intake\CalculatorDefaults;
use App\Modules\Commercial\Models\ActionType;
use App\Modules\Commercial\Models\Allotment;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\PilotReview;
use App\Modules\Commercial\Models\Proposal;
use App\Modules\Commercial\Models\TimeEntry;
use App\Modules\Commercial\Models\UsageEvent;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Micros;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use App\Modules\Commercial\Policy\Guardrails;
use App\Modules\Commercial\Policy\PricingPolicy;
use Carbon\Carbon;

/**
 * Pilot review (60–90 days) and renewal. The advisor only SUGGESTS: allowance up/down by actual use (configurable
 * thresholds), underpriced support (hours vs assumed), unused features, recurring custom work as priced add-on lines,
 * and it never carries a pilot discount into the renewal. Staff edit and submit the draft through the normal approval.
 */
class RenewalAdvisor
{
    private const RECURRING_WORK = 'Recurring custom work';

    public function __construct(private CostCatalog $catalog = new CostCatalog())
    {
    }

    public function report(Contract $contract): array
    {
        $proposal = $contract->proposal;
        $assumedSupportHours = Dec::input('0');
        foreach ($proposal?->calculator_snapshot['input']['subscription']['support_hours_per_month'] ?? [] as $h) $assumedSupportHours = Dec::add($assumedSupportHours, Dec::input($h['hours'] ?? 0));
        $months = max(1, (int) ceil(Carbon::parse($contract->start_date)->diffInDays(now()) / 30));
        $actualSupport = Dec::input((string) (TimeEntry::where(fn ($q) => $q->where('contract_id', $contract->id)->orWhere(fn ($q) => $q->where('organization_id', $contract->organization_id)->whereNull('contract_id')))
            ->whereIn('type', ['support', 'account_management'])->sum('hours') ?: '0'));
        $events = UsageEvent::where('contract_id', $contract->id);
        $used = Credits::of((string) ((clone $events)->sum('credits_charged') ?: '0'));
        $allotted = Credits::of((string) (Allotment::where('contract_id', $contract->id)->sum('credits_total') ?: '0'));
        $included = Credits::of($contract->includedCreditsPerPeriod());
        $avgPerMonth = Credits::of(Dec::div($used->value, $months));
        $revenue = (int) $contract->invoices()->whereNotIn('status', ['draft', 'void'])->sum('total_minor');
        $cost = Micros::of((int) (clone $events)->sum('loaded_cost_micros'))->toMoney()->minor;
        $byAction = (clone $events)->where('usage_class', 'customer')->selectRaw('action_type, count(*) as n, sum(credits_charged) as c')->groupBy('action_type')->get()
            ->map(fn ($r) => ['action_type' => $r->action_type, 'events' => (int) $r->n, 'credits' => Dec::fixed((string) ($r->c ?? '0'), 4)])->all();

        return [
            'contract_id' => $contract->id, 'months_elapsed' => $months,
            'scope' => ['contracted_included_credits_per_period' => $included->value, 'eligible_actions' => $proposal?->credit_terms['eligible_actions'] ?? null],
            'usage' => ['credits_allotted' => $allotted->value, 'credits_used' => $used->value, 'avg_credits_per_month' => $avgPerMonth->value, 'by_action' => $byAction,
                'retries_failures_tests' => (clone $events)->whereIn('usage_class', ['retry', 'failure', 'internal_test'])->count()],
            'ai_economics' => ['loaded_cost_micros' => (int) (clone $events)->sum('loaded_cost_micros'), 'revenue_minor' => $revenue, 'margin_pct' => Guardrails::marginOf($revenue, $cost)],
            'support' => ['assumed_hours_per_month' => Dec::fixed($assumedSupportHours, 2), 'actual_hours_per_month' => Dec::fixed(Dec::div($actualSupport, $months), 2)],
            'concessions_in_force' => \App\Modules\Commercial\Models\Concession::where('subject_type', 'proposal')->where('subject_id', $contract->proposal_id)->where('status', 'approved')
                ->get(['type', 'reason', 'expires_at'])->toArray(),
            'pilot_discount' => ['expiry' => $contract->discount_expiry_date?->toDateString(), 'pilot_minor' => $contract->pilot_subscription_minor, 'normal_minor' => $contract->subscription_minor],
        ];
    }

    /** @return array{proposal:Proposal, suggestions:array} */
    public function draft(Contract $contract, int $adminId): array
    {
        $report = $this->report($contract);
        $policy = PricingPolicy::forContract($contract);
        $input = $contract->proposal?->calculator_snapshot['input'] ?? [];
        $suggestions = [];

        $included = Credits::of($contract->includedCreditsPerPeriod());
        $avg = Credits::of($report['usage']['avg_credits_per_month']);
        $inc = Dec::input($policy->model->renewal_increase_threshold_pct ?? '20');
        $dec = Dec::input($policy->model->renewal_decrease_threshold_pct ?? '40');
        if ($included->isPositive() && Dec::cmp($avg->value, Dec::mul($included->value, Dec::add(1, Dec::div($inc, 100)))) > 0) {
            $suggestions[] = ['code' => 'raise_allowance', 'message' => "Average use {$avg->display()} credits/month is above the included {$included->display()}: raise the allowance.", 'value' => Dec::fixed(Dec::round($avg->value, 0), 4)];
            $input['subscription']['included_credits'] = Dec::round($avg->value, 0);
        } elseif ($included->isPositive() && Dec::cmp($avg->value, Dec::mul($included->value, Dec::sub(1, Dec::div($dec, 100)))) < 0) {
            $suggestions[] = ['code' => 'lower_allowance', 'message' => "Average use {$avg->display()} credits/month is well below the included {$included->display()}: consider a lower allowance.", 'value' => Dec::fixed(Dec::round($avg->value, 0), 4)];
        }
        if (Dec::cmp($report['support']['actual_hours_per_month'], $report['support']['assumed_hours_per_month']) > 0) {
            $suggestions[] = ['code' => 'support_underpriced', 'message' => 'Support took '.$report['support']['actual_hours_per_month'].' h/month against '.$report['support']['assumed_hours_per_month'].' assumed: reprice support.'];
            $input['subscription']['support_hours_per_month'] = [['role' => CalculatorDefaults::role('support'), 'hours' => $report['support']['actual_hours_per_month']]];
        }
        $usedActions = collect($report['usage']['by_action'])->pluck('action_type');
        foreach ($contract->proposal?->credit_terms['eligible_actions'] ?? [] as $action) {
            if (! $usedActions->contains($action)) $suggestions[] = ['code' => 'unused_feature', 'message' => 'No use of '.(ActionType::where('key', $action)->value('label') ?? $action).' during the pilot: remove or explain it.'];
        }
        $recurring = TimeEntry::where(fn ($q) => $q->where('contract_id', $contract->id)->orWhere('organization_id', $contract->organization_id))->where('is_recurring_custom', true)->get();
        if ($recurring->isNotEmpty()) {
            $hours = [];
            foreach ($recurring->groupBy('role') as $role => $entries) $hours[] = ['role' => $role, 'hours' => Dec::fixed(Dec::div((string) $entries->sum('hours'), $report['months_elapsed']), 2)];
            $cost = $this->catalog->hoursCost($hours)['total'];
            $margin = $policy->implTargetMarginPct();
            $price = $margin !== null ? Micros::of(Dec::toInt(Guardrails::priceForMargin($cost->value, $margin)))->toMoney()->ceilTo($policy->roundingIncrementMinor())->minor : $cost->toMoney()->minor;
            // Priced again each time, in place of the line of the last renewal
            $input['support_addons'] = array_values(array_filter($input['support_addons'] ?? [], fn ($l) => ! str_starts_with((string) ($l['description'] ?? ''), self::RECURRING_WORK)));
            $input['support_addons'][] = ['description' => self::RECURRING_WORK, 'price_minor' => $price, 'is_recurring' => true];
            $suggestions[] = ['code' => 'recurring_custom_work', 'message' => 'Recurring custom work became a priced monthly add-on line.', 'value' => $price];
        }
        // Never carry over a pilot discount
        if (($input['subscription']['pilot_minor'] ?? null) !== null) $suggestions[] = ['code' => 'pilot_discount_removed', 'message' => 'The pilot discount is not carried into the renewal.'];
        $input['subscription']['pilot_minor'] = null;
        unset($input['subscription']['discount_expiry_date']);
        $input['concessions'] = array_values(array_filter($input['concessions'] ?? [], fn ($c) => ! in_array($c['violation_code'] ?? '', ['pilot_discount', 'pilot_discount_over_max_months'], true)));
        // The next period has the same length; setup and one-time lines were paid with this contract
        $start = $contract->end_date?->copy()->addDay();
        $months = $contract->end_date ? max(1, $contract->start_date->diffInMonths($start)) : null;
        $input['pilot_start'] = $input['subscription']['pilot_start'] = $start?->toDateString();
        $input['pilot_end'] = $start ? $start->copy()->addMonthsNoOverflow($months)->subDay()->toDateString() : null;
        $input['implementation']['hours'] = array_map(fn ($h) => ['role' => $h['role'] ?? 'implementation', 'hours' => '0'], $input['implementation']['hours'] ?? []);
        $input['implementation_fee_minor'] = 0;
        $input['integrations'] = $input['custom_development'] = [];
        $input['support_addons'] = array_values(array_filter($input['support_addons'] ?? [], fn ($l) => (bool) ($l['is_recurring'] ?? true)));
        $input['auto'] = array_values(array_diff($input['auto'] ?? [], ['implementation_fee']));
        $input['content']['renewal_of_contract'] = $contract->id;

        $lead = Lead::find($contract->lead_id) ?? Lead::create(['reference' => \App\Modules\Commercial\Billing\InvoiceNumbering::next('LEAD'), 'source' => 'request_proposal',
            'org_name' => (string) $contract->organization?->name, 'contact_name' => '—', 'contact_email' => (string) $contract->billing_email, 'status' => 'renewal', 'organization_id' => $contract->organization_id]);
        $proposal = app(ProposalService::class)->createFromCalculator($lead, $input, $adminId);
        $proposal->update(['content' => array_merge($proposal->content ?? [], ['renewal_suggestions' => $suggestions])]);
        if ($lead->status !== 'lost') $lead->update(['status' => 'renewal']);

        return ['proposal' => $proposal->fresh(), 'suggestions' => $suggestions];
    }

    /** Scheduled: open the pilot review a week before it is due (report + staff notice), once. */
    public function remindDue(): int
    {
        $n = 0;
        PilotReview::where('status', 'open')->whereDate('due_at', '<=', now()->addDays(7)->toDateString())->each(function (PilotReview $review) use (&$n) {
            if (! ThresholdAlerts::once($review->contract_id, 'pilot_review', 'pilot_review_due')) return;
            $contract = Contract::find($review->contract_id);
            if (! $contract) return;
            $review->update(['report' => $this->report($contract)]);
            app(CommercialNotifier::class)->internal('commercial.pilot_review_due', ['org_name' => $contract->organization?->name, 'due_at' => $review->due_at->toDateString(), 'contract_id' => $contract->id]);
            $n++;
        });

        return $n;
    }
}
