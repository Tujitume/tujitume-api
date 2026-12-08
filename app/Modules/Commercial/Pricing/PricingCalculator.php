<?php

namespace App\Modules\Commercial\Pricing;

use App\Modules\Commercial\Billing\InvoiceBuilder;
use App\Modules\Commercial\Costing\CostCatalog;
use App\Modules\Commercial\Costing\LoadedCostCalculator;
use App\Modules\Commercial\Models\ActionType;
use App\Modules\Commercial\Models\RateCard;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Micros;
use App\Modules\Commercial\Money\Money;
use App\Modules\Commercial\Policy\Guardrails;
use App\Modules\Commercial\Policy\PricingPolicy;
use Carbon\Carbon;

/**
 * THE one internal pricing calculator (Principle 1). Deterministic, recommendation-only, stores nothing.
 * Humans decide prices: `proposed` values are what staff typed; `recommended` values are what the method says.
 *
 * Formulas (Section 5):
 *   prepaid price  = loaded cost × prepaid_factor          PAYG price = loaded cost × payg_factor
 *   credits/unit   = reference loaded cost/unit × prepaid_factor / credit_value
 *   PAYG per credit= credit_value × payg_factor / prepaid_factor
 *   bundle price   = credits × credit_value × bundle_factor / prepaid_factor
 *   impl fee       = Σ(hours × rate) × (1 + contingency) / (1 − impl_target_margin)
 *   subscription   = (platform share + support cost + AI cost of included credits) × (1 + contingency) / (1 − min_margin), ≥ minimum
 */
class PricingCalculator
{
    public function __construct(
        private CostCatalog $catalog = new CostCatalog(),
        private ViolationChecker $checker = new ViolationChecker(),
    ) {
    }

    public function run(array $in): array
    {
        $policy = PricingPolicy::forCalculator($in['policy_id'] ?? null);
        $currency = strtoupper($in['currency'] ?? 'USD');
        $increment = $policy->roundingIncrementMinor();
        $prepaid = Dec::input($in['prepaid_factor'] ?? $policy->prepaidFactor());
        $payg = Dec::input($in['payg_factor'] ?? $policy->paygFactor());
        $creditValue = $policy->creditValue();
        $contingency = $policy->contingencyPct();
        $contingencyMul = $contingency !== null ? Dec::add(1, Dec::div($contingency, 100)) : null;

        // ── Fully loaded AI cost of one usage unit (worked example) ──────────────────────
        $unit = null;
        if (! empty($in['cost_components'])) {
            $lc = LoadedCostCalculator::fromComponents($in['cost_components']);
            $loaded = $lc['loaded'];
            $prepaidPrice = $loaded->multiply($prepaid);
            $paygPrice = $loaded->multiply($payg);
            $unit = [
                'components_micros' => $lc['components'],
                'loaded_cost' => $loaded->toDecimal(2),
                'prepaid_price' => $prepaidPrice->toDecimal(2), 'prepaid_profit' => $prepaidPrice->sub($loaded)->toDecimal(2),
                'prepaid_margin_pct' => Guardrails::marginPct($prepaid), 'prepaid_markup_pct' => Guardrails::markupPct($prepaid),
                'payg_price' => $paygPrice->toDecimal(2), 'payg_profit' => $paygPrice->sub($loaded)->toDecimal(2),
                'payg_margin_pct' => Guardrails::marginPct($payg), 'payg_markup_pct' => Guardrails::markupPct($payg),
                'credits_consumed' => Credits::of(Dec::div(Dec::mul($loaded->toDecimal(), $prepaid), $creditValue))->value,
                'payg_amount' => Dec::fixed(Dec::mul(Dec::div(Dec::mul($loaded->toDecimal(), $prepaid), $creditValue), $policy->paygPricePerCredit()), 2),
            ];
        }

        // ── Credit rate lines (derived from REFERENCE loaded costs, never free-tier actual cost) ──
        $rateLines = $this->rateLines($in, $prepaid, $creditValue);
        $paygPerCredit = Dec::div(Dec::mul($creditValue, $payg), $prepaid);

        // ── Implementation fee ───────────────────────────────────────────────────────────
        $hours = $this->catalog->hoursCost($in['implementation']['hours'] ?? []);
        $implExtra = Micros::of((int) ($in['implementation']['extra_cost_micros'] ?? 0));
        $implCost = $hours['total']->add($implExtra);
        $implTarget = $policy->implTargetMarginPct();
        $implRecommended = ($contingencyMul !== null && $implTarget !== null)
            ? Micros::of(Dec::toInt(Guardrails::priceForMargin(Dec::mul($implCost->value, $contingencyMul), $implTarget)))->toMoney($currency)->ceilTo($increment)
            : null;
        $implProposed = isset($in['implementation_fee_minor']) ? Money::minor((int) $in['implementation_fee_minor'], $currency) : null;

        // ── Subscription ─────────────────────────────────────────────────────────────────
        $sub = $in['subscription'] ?? [];
        $platform = $this->catalog->allocate($sub['drivers'] ?? [], $sub['platform_driver_totals'] ?? null, $sub['customers'] ?? null);
        $support = $this->catalog->hoursCost($sub['support_hours_per_month'] ?? []);
        $included = Credits::of($sub['included_credits'] ?? 0);
        // AI cost of included credits = credits × credit_value / prepaid_factor
        $includedAi = Micros::ofDecimal(Dec::div(Dec::mul($included->value, $creditValue), $prepaid));
        $preContingency = $platform['total']->add($support['total'])->add($includedAi);
        $costBase = $contingencyMul !== null ? $preContingency->multiply($contingencyMul) : $preContingency;
        $minMargin = $policy->minGrossMarginPct();
        $minSub = $policy->minSubscriptionMinor($currency);
        $floor = null;
        if ($minMargin !== null && $contingencyMul !== null) {
            $floor = Micros::of(Dec::toInt(Guardrails::priceForMargin($costBase->value, $minMargin)))->toMoney($currency)->ceilTo($increment);
            if ($minSub !== null && $floor->minor < $minSub) $floor = Money::minor($minSub, $currency);
        }
        $subProposed = isset($sub['proposed_minor']) ? Money::minor((int) $sub['proposed_minor'], $currency) : null;
        $subPilot = isset($sub['pilot_minor']) && $sub['pilot_minor'] !== null ? Money::minor((int) $sub['pilot_minor'], $currency) : null;
        $costBaseMoney = $costBase->toMoney($currency);

        // ── Bundles ──────────────────────────────────────────────────────────────────────
        $bundles = [];
        foreach ($in['bundles'] ?? [] as $b) {
            $factor = Dec::input($b['factor'] ?? $prepaid);
            $credits = Credits::of($b['credits'] ?? 0);
            $price = Money::ofDecimal(Dec::div(Dec::mul(Dec::mul($credits->value, $creditValue), $factor), $prepaid), $currency);
            $bundles[] = [
                'name' => $b['name'] ?? ($credits->display().' credits'), 'credits' => $credits->value, 'factor' => Dec::fixed($factor, 4),
                'price_minor' => $price->minor, 'price' => $price->toDecimal(),
                'price_per_credit' => Dec::fixed(Dec::div(Dec::mul($creditValue, $factor), $prepaid), 4),
                'margin_pct' => Guardrails::marginPct($factor), 'validity_days' => $b['validity_days'] ?? null,
            ];
        }

        // ── Scenarios (normal / high / exceptional) ──────────────────────────────────────
        $scenarios = [];
        $nonAiCost = $platform['total']->add($support['total']);
        foreach (['normal', 'high', 'exceptional'] as $name) {
            $volumes = $in['ai']['scenarios'][$name] ?? null;
            if ($volumes === null) continue;
            $scenarios[$name] = $this->scenario($volumes, $rateLines, $included, $creditValue, $prepaid, $paygPerCredit, $nonAiCost, $contingencyMul, $subProposed ?? $floor, $in, $currency);
        }

        // ── First invoice and the golden variants ───────────────────────────────────────
        $first = $implProposed && ($subPilot ?? $subProposed) ? $implProposed->add($this->firstPeriod($in, $subProposed, $subPilot, $currency)) : null;
        $firstPlusBundle = ($first && $bundles) ? $first->add(Money::minor($bundles[0]['price_minor'], $currency)) : null;
        $firstPlusPayg = ($first && $bundles) ? $first->add(Money::ofDecimal(Dec::mul($bundles[0]['credits'], $paygPerCredit), $currency)) : null;

        $out = [
            'currency' => $currency,
            'policy' => ['id' => $policy->id(), 'version' => $policy->version(), 'status' => $policy->model->status, 'missing' => $policy->missing($currency)],
            'rate_card_version' => RateCard::where('status', 'active')->max('version'),
            'factors' => [
                'prepaid' => Dec::fixed($prepaid, 4), 'prepaid_markup_pct' => Guardrails::markupPct($prepaid), 'prepaid_margin_pct' => Guardrails::marginPct($prepaid),
                'payg' => Dec::fixed($payg, 4), 'payg_markup_pct' => Guardrails::markupPct($payg), 'payg_margin_pct' => Guardrails::marginPct($payg),
            ],
            'unit_economics' => $unit,
            'credits' => [
                'credit_value' => Dec::fixed($creditValue, 4), 'payg_price_per_credit' => Dec::fixed($paygPerCredit, 4),
                'rate_lines' => array_values($rateLines),
            ],
            'implementation' => [
                'hours' => $hours['lines'], 'unknown_roles' => $hours['unknown_roles'], 'cost' => $implCost->toDecimal(2),
                'contingency_pct' => $contingency, 'target_margin_pct' => $implTarget,
                'recommended_minor' => $implRecommended?->minor, 'proposed_minor' => $implProposed?->minor,
                'proposed_margin_pct' => $implProposed ? Guardrails::marginOf($implProposed->minor, $implCost->toMoney($currency)->minor) : null,
            ],
            'subscription' => [
                'platform_cost' => $platform['total']->toDecimal(2), 'platform_items' => $platform['items'],
                'support_cost' => $support['total']->toDecimal(2), 'support_unknown_roles' => $support['unknown_roles'],
                'included_credits' => $included->value, 'included_credits_ai_cost' => $includedAi->toDecimal(2),
                'contingency_pct' => $contingency, 'cost_base' => $costBase->toDecimal(2), 'cost_base_minor' => $costBaseMoney->minor,
                'min_gross_margin_pct' => $minMargin, 'min_subscription_minor' => $minSub,
                'recommended_floor_minor' => $floor?->minor,
                'proposed_minor' => $subProposed?->minor, 'pilot_minor' => $subPilot?->minor,
                'proposed_margin_pct' => $subProposed ? Guardrails::marginOf($subProposed->minor, $costBaseMoney->minor) : null,
                'pilot_margin_pct' => $subPilot ? Guardrails::marginOf($subPilot->minor, $costBaseMoney->minor) : null,
            ],
            'bundles' => $bundles,
            'scenarios' => $scenarios,
            'invoices' => [
                'first_minor' => $first?->minor,
                'first_with_one_bundle_minor' => $firstPlusBundle?->minor,
                'first_with_equivalent_payg_minor' => $firstPlusPayg?->minor,
            ],
            'control' => ['mode' => $in['control_mode'] ?? null, 'monthly_cap_minor' => $in['monthly_cap_minor'] ?? null, 'default' => $policy->defaultControl()],
        ];
        $out['violations'] = $this->checker->check($in, $out, $policy);

        return $out;
    }

    /** The first invoice after the setup fee: one-time lines, and the subscription and monthly add-ons of one billing period (as InvoiceBuilder bills them). */
    private function firstPeriod(array $in, ?Money $normal, ?Money $pilot, string $currency): Money
    {
        $price = fn (array $l) => (int) ($l['price_minor'] ?? 0);
        $months = InvoiceBuilder::PERIOD_MONTHS[$in['billing_period'] ?? 'monthly'] ?? 1;
        $start = Carbon::parse($in['pilot_start'] ?? Carbon::today());
        $until = ! empty($in['subscription']['discount_expiry_date']) ? Carbon::parse($in['subscription']['discount_expiry_date'])->toDateString() : null;
        $total = 0;
        for ($i = 0; $i < $months; $i++) {
            $discounted = $pilot && (! $until || $start->copy()->addMonthsNoOverflow($i)->toDateString() <= $until);
            $total += ($discounted ? $pilot : ($normal ?? $pilot))->minor;
        }
        foreach (array_merge($in['custom_development'] ?? [], $in['integrations'] ?? []) as $l) $total += $price($l);
        foreach ($in['support_addons'] ?? [] as $l) $total += $price($l) * (($l['is_recurring'] ?? true) ? $months : 1);

        return Money::minor($total, $currency);
    }

    /** @return array<string,array> keyed by action_type */
    private function rateLines(array $in, string $prepaid, string $creditValue): array
    {
        $overrides = $in['ai']['reference_costs_micros'] ?? [];
        $lines = [];
        foreach (ActionType::where('active', true)->orderBy('id')->get() as $a) {
            $ref = $overrides[$a->key] ?? $a->reference_loaded_cost_micros;
            $lines[$a->key] = [
                'action_type' => $a->key, 'label' => $a->label, 'unit' => $a->unit, 'is_billable' => $a->is_billable,
                'reference_loaded_cost_micros' => $ref !== null ? (int) $ref : null, 'standard_cost_micros' => $a->reference_loaded_cost_micros,
                'credits_per_unit' => $ref !== null ? self::creditsPerUnit((int) $ref, $prepaid, $creditValue) : null,
                'factor_used' => Dec::fixed($prepaid, 4),
            ];
        }

        return $lines;
    }

    public static function creditsPerUnit(int $referenceLoadedMicros, string $prepaid, string $creditValue): string
    {
        return Credits::of(Dec::div(Dec::mul(Micros::of($referenceLoadedMicros)->toDecimal(), $prepaid), $creditValue))->value;
    }

    private function scenario(array $volumes, array $rateLines, Credits $included, string $creditValue, string $prepaid, string $paygPerCredit,
        Micros $nonAiCost, ?string $contingencyMul, ?Money $subscription, array $in, string $currency): array
    {
        $needed = Credits::zero();
        $unpriced = [];
        foreach ($volumes as $action => $units) {
            $line = $rateLines[$action] ?? null;
            if (! $line || $line['credits_per_unit'] === null) { $unpriced[] = $action; continue; }
            if (! $line['is_billable']) continue;
            $needed = $needed->add(Credits::of(Dec::mul(Dec::input($units), $line['credits_per_unit'])));
        }
        $overage = $needed->gt($included) ? $needed->sub($included) : Credits::zero();
        // AI cost at reference = credits × credit_value / prepaid
        $aiCost = Micros::ofDecimal(Dec::div(Dec::mul($needed->value, $creditValue), $prepaid));
        $mode = $in['control_mode'] ?? null;
        $cap = isset($in['monthly_cap_minor']) ? Money::minor((int) $in['monthly_cap_minor'], $currency) : null;
        $revenue = $subscription ?? Money::zero($currency);
        $served = $needed;
        $exhaustion = 'Included credits cover expected usage.';
        if ($overage->isPositive()) {
            switch ($mode) {
                case 'hard_stop':
                    $served = $included;
                    $exhaustion = 'AI actions pause after '.$included->display().' credits until credits are added ('.$overage->display().' credits of work waits).';
                    break;
                case 'capped_payg':
                    $paygAmount = Money::ofDecimal(Dec::mul($overage->value, $paygPerCredit), $currency);
                    if ($cap && $paygAmount->gt($cap)) {
                        $paygAmount = $cap;
                        $served = $included->add(Credits::of(Dec::div($cap->toDecimal(), $paygPerCredit)));
                        $exhaustion = 'Pay-as-you-go continues until the monthly cap, then AI actions pause.';
                    } else {
                        $exhaustion = 'Pay-as-you-go covers '.$overage->display().' credits.';
                    }
                    $revenue = $revenue->add($paygAmount);
                    break;
                case 'admin_approval':
                case 'auto_recharge':
                    $revenue = $revenue->add(Money::ofDecimal(Dec::mul($overage->value, $creditValue), $currency));
                    $exhaustion = $mode === 'admin_approval'
                        ? 'AI pauses and the administrator is asked to approve a bundle ('.$overage->display().' credits at the prepaid rate assumed).'
                        : 'A bundle is bought automatically at the threshold.';
                    break;
                default:
                    $exhaustion = 'No control selected: exhaustion behavior undefined (cannot be sent).';
            }
        }
        $servedAi = Micros::ofDecimal(Dec::div(Dec::mul($served->value, $creditValue), $prepaid));
        $cost = $nonAiCost->add($servedAi);
        if ($contingencyMul !== null) $cost = $cost->multiply($contingencyMul);
        $costMoney = $cost->toMoney($currency);

        return [
            'volumes' => $volumes, 'credits_needed' => $needed->value, 'included_credits' => $included->value, 'overage_credits' => $overage->value,
            'ai_cost_reference' => $aiCost->toDecimal(2), 'cost_minor' => $costMoney->minor, 'revenue_minor' => $revenue->minor,
            'margin_pct' => Guardrails::marginOf($revenue->minor, $costMoney->minor), 'at_exhaustion' => $exhaustion, 'unpriced_actions' => $unpriced,
        ];
    }
}
