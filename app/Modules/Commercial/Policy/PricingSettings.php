<?php

namespace App\Modules\Commercial\Policy;

use App\Modules\Commercial\Costing\CostCatalog;
use App\Modules\Commercial\Intake\CalculatorDefaults;
use App\Modules\Commercial\Models\ActionType;
use App\Modules\Commercial\Models\Policy;
use App\Modules\Commercial\Models\RateCard;
use App\Modules\Commercial\Models\StaffRate;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Fx;
use App\Modules\Commercial\Money\Micros;
use App\Modules\Commercial\Money\Money;
use App\Modules\Commercial\Pricing\RateCards;
use App\Modules\Commercial\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * The few numbers every price comes from, in one form: policy values, what an hour of staff time costs, what one AI action
 * costs and the exchange rate. Saving writes only what changed, as new versions (nothing in use is ever edited), and derives
 * the credit rate card again. In one-admin mode it is all in use at once; otherwise the changes wait for approval.
 */
class PricingSettings
{
    /** form field => policy column */
    private const POLICY = ['min_gross_margin_pct', 'impl_target_margin_pct', 'contingency_pct', 'max_pilot_discount_months', 'default_credit_validity_days', 'default_control'];

    public function __construct(private RecordApprovals $approvals, private RateCards $cards, private Fx $fx, private CostCatalog $catalog)
    {
    }

    public function current(): array
    {
        $policy = PricingPolicy::forCalculator();
        $m = $policy->model;
        $rate = $this->fx->current();
        $pct = fn (?string $v) => $v === null ? null : Dec::trim($v);
        $values = [
            'min_subscription' => ($min = $policy->minSubscriptionMinor()) !== null ? Money::minor($min)->toDecimal() : null,
            'min_gross_margin_pct' => $pct($policy->minGrossMarginPct()), 'impl_target_margin_pct' => $pct($policy->implTargetMarginPct()), 'contingency_pct' => $pct($policy->contingencyPct()),
            'max_pilot_discount_months' => $policy->maxPilotDiscountMonths(), 'default_credit_validity_days' => $policy->defaultCreditValidityDays(), 'default_control' => $policy->defaultControl(),
            'implementation_hourly_cost' => $this->hourly('implementation'), 'support_hourly_cost' => $this->hourly('support'),
            'fx_rate' => $rate ? Dec::trim(Dec::fixed((string) $rate->rate, 4)) : null,
        ];
        $ai = ActionType::where('active', true)->where('is_billable', true)->orderBy('id')->get()->map(fn ($a) => [
            'key' => $a->key, 'label' => $a->label, 'cost' => $a->reference_loaded_cost_micros !== null ? Dec::trim(Micros::of((int) $a->reference_loaded_cost_micros)->toDecimal()) : null,
        ])->all();
        $card = RateCard::with('lines')->where('status', 'active')->orderByDesc('version')->first();

        return [
            'values' => $values, 'ai_costs' => $ai, 'missing' => $this->missing($values, $ai, $policy),
            'policy' => ['id' => $m->id, 'version' => (int) $m->version, 'status' => $m->status],
            'factors' => ['prepaid' => Dec::fixed($policy->prepaidFactor(), 2), 'payg' => Dec::fixed($policy->paygFactor(), 2), 'credit_value' => Dec::fixed($policy->creditValue(), 2), 'payg_per_credit' => Dec::fixed($policy->paygPricePerCredit(), 4)],
            'rate_card' => $card ? ['version' => (int) $card->version, 'lines' => $card->lines->map(fn ($l) => ['action_type' => $l->action_type, 'credits_per_unit' => Dec::trim((string) $l->credits_per_unit)])->all()] : null,
            'platform_costs' => $this->catalog->items()->map(fn ($i) => ['id' => $i->id, 'name' => $i->name, 'monthly_amount' => Micros::of((int) $i->monthly_amount_micros)->toDecimal(2), 'allocation_driver' => $i->allocation_driver])->values()->all(),
        ];
    }

    /** @param array $data validated form values (decimals as strings); absent keys are left as they are */
    public function save(array $data, int $adminId): array
    {
        return DB::transaction(function () use ($data, $adminId) {
            $this->saveStaffRate('implementation', $data['implementation_hourly_cost'] ?? null, $adminId);
            $this->saveStaffRate('support', $data['support_hourly_cost'] ?? null, $adminId);
            foreach ($data['ai_costs'] ?? [] as $key => $cost) $this->saveAiCost((string) $key, $cost);
            $current = $this->fx->current();
            if (! empty($data['fx_rate']) && (! $current || Dec::cmp(Dec::input((string) $current->rate), Dec::input($data['fx_rate'])) !== 0)) $this->fx->store($data['fx_rate'], 'manual', $adminId);
            $this->savePolicy($data, $adminId);
            $this->cards->refreshActive($adminId);

            return $this->current();
        });
    }

    private function savePolicy(array $data, int $adminId): void
    {
        $base = PricingPolicy::forCalculator()->model;
        $set = array_intersect_key($data, array_flip(self::POLICY));
        if (isset($data['min_subscription'])) $set['min_subscription_minor'] = array_merge($base->min_subscription_minor ?? [], ['USD' => Money::ofDecimal($data['min_subscription'])->minor]);
        $same = fn ($a, $b) => is_array($b) || is_array($a) ? json_encode($a) === json_encode($b)
            : (is_numeric($a) && is_numeric($b) ? Dec::cmp(Dec::input((string) $a), Dec::input((string) $b)) === 0 : (string) $a === (string) $b);
        $changed = array_filter($set, fn ($v, $k) => ! $same($base->{$k}, $v), ARRAY_FILTER_USE_BOTH);
        if (! $changed && $base->status === 'active') return;

        // An approved version is never edited: a draft is completed, anything else becomes a new version
        if ($base->status === 'draft') {
            $before = $base->toArray();
            $base->update($changed);
            Audit::record('policy.updated', $base, $before, $base->toArray());
            $policy = $base;
        } else {
            $policy = self::newVersion($changed, $adminId);
        }
        $this->approvals->request('policy', $policy->fresh(), $adminId);
    }

    /** A draft copy of the newest version, overlaid with the changes. */
    public static function newVersion(array $changes, int $adminId): Policy
    {
        $base = Policy::orderByDesc('version')->first();
        $attrs = array_merge($base ? collect($base->getAttributes())->except(['id', 'version', 'status', 'approved_by', 'activated_at', 'created_at', 'updated_at'])->all() : [], $changes);
        foreach (['min_subscription_minor', 'alert_thresholds', 'charge_policy'] as $j) if (isset($attrs[$j]) && is_string($attrs[$j])) $attrs[$j] = json_decode($attrs[$j], true);
        $p = Policy::create($attrs + ['version' => (int) Policy::max('version') + 1, 'status' => 'draft', 'created_by' => $adminId]);
        Audit::record('policy.created', $p, null, $p->toArray());

        return $p->fresh();
    }

    private function saveStaffRate(string $kind, ?string $cost, int $adminId): void
    {
        if ($cost === null || $cost === '') return;
        $role = CalculatorDefaults::role($kind);
        $micros = Micros::ofDecimal($cost)->value;
        $current = $this->catalog->staffRate($role);
        if ($current && (int) $current->hourly_cost_micros === (int) $micros) return;
        $today = now()->toDateString();
        $rate = StaffRate::where('role', $role)->whereDate('effective_from', $today)->first();
        if ($rate) $rate->update(['hourly_cost_micros' => $micros]);
        else $rate = StaffRate::create(['role' => $role, 'hourly_cost_micros' => $micros, 'currency' => 'USD', 'effective_from' => $today, 'created_by' => $adminId]);
        Audit::record('staff_rates.updated', $rate, $current?->toArray(), $rate->toArray());
    }

    private function saveAiCost(string $key, ?string $cost): void
    {
        $action = ActionType::where('key', $key)->where('active', true)->first();
        if (! $action || $cost === null || $cost === '') return;
        $micros = Micros::ofDecimal($cost)->value;
        if ((int) $action->reference_loaded_cost_micros === (int) $micros && $action->reference_loaded_cost_micros !== null) return;
        $before = $action->toArray();
        $action->update(['reference_loaded_cost_micros' => $micros]);
        Audit::record('action_types.updated', $action, $before, $action->toArray());
    }

    private function hourly(string $kind): ?string
    {
        $rate = $this->catalog->staffRate(CalculatorDefaults::role($kind));

        return $rate ? Micros::of((int) $rate->hourly_cost_micros)->toDecimal(2) : null;
    }

    /** @return string[] labels of what still has to be filled in before prices can be recommended */
    private function missing(array $values, array $ai, PricingPolicy $policy): array
    {
        $labels = ['implementation_hourly_cost' => 'one hour of setup work', 'support_hourly_cost' => 'one hour of support', 'contingency_pct' => 'safety margin on costs', 'impl_target_margin_pct' => 'margin on setup',
            'min_gross_margin_pct' => 'lowest margin on a subscription', 'min_subscription' => 'lowest subscription per month', 'fx_rate' => 'KES for one USD'];
        $out = [];
        foreach ($labels as $k => $label) if ($values[$k] === null) $out[] = $label;
        foreach ($ai as $a) if ($a['cost'] === null) $out[] = 'one '.strtolower($a['label']);
        if (! $out && ! $policy->isActive()) $out[] = 'press "Save and use"';

        return $out;
    }
}
