<?php

namespace App\Modules\Commercial\Pricing;

use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Money;
use App\Modules\Commercial\Policy\PricingPolicy;
use Carbon\Carbon;

/**
 * Guardrails (Appendix A). Severities:
 *   block           the proposal cannot be submitted / approved / sent
 *   needs_approval  allowed only with a recorded, reasoned, time-limited concession approved by someone else
 *   warn            shown to staff, does not stop anything
 * A needs_approval violation is `covered` when the input carries a concession for its code with a reason and an expiry.
 */
class ViolationChecker
{
    /** violation code → concession type */
    public const CONCESSION_TYPES = [
        'prepaid_factor_below_standard' => 'factor_below_standard',
        'payg_factor_below_standard' => 'factor_below_standard',
        'volume_factor_out_of_range' => 'volume_pricing',
        'volume_pricing' => 'volume_pricing',
        'subscription_below_minimum' => 'subscription_below_minimum',
        'margin_below_floor' => 'other',
        'implementation_below_recommendation' => 'waived_fee',
        'pilot_discount_over_max_months' => 'extended_pilot',
        'pilot_discount' => 'discount',
    ];

    public function check(array $in, array $out, PricingPolicy $policy): array
    {
        $v = [];
        $add = function (string $code, string $severity, string $message, ?string $field = null) use (&$v) {
            $v[] = ['code' => $code, 'severity' => $severity, 'message' => $message, 'field' => $field];
        };
        $currency = $out['currency'];

        // Policy
        if ($policy->missing($currency)) {
            $add('policy_values_missing', 'block', 'Fill in Pricing settings first: '.$policy->missingText($currency).'.', 'policy');
        } elseif (! $policy->isActive()) {
            $add('policy_values_missing', 'block', 'The pricing settings are not in use yet: save them in Pricing settings.', 'policy');
        }

        // Controls (never unlimited by default)
        $mode = $in['control_mode'] ?? null;
        if (! $mode) $add('control_not_selected', 'block', 'Choose what happens when AI credits run out before this can be sent.', 'control_mode');
        if ($mode === 'capped_payg' && empty($in['monthly_cap_minor'])) $add('unlimited_payg', 'block', 'Enter the monthly cap for extra AI use (pay as you go always needs one).', 'monthly_cap_minor');
        if ($mode === 'auto_recharge') $add('auto_recharge_unavailable', 'block', 'Auto-recharge needs a stored payment method, which is not available yet.', 'control_mode');

        // Factors
        if (Dec::cmp($out['factors']['prepaid'], $policy->prepaidFactor()) < 0) {
            $add('prepaid_factor_below_standard', 'needs_approval', 'Prepaid factor '.$out['factors']['prepaid'].' is below the standard '.Dec::fixed($policy->prepaidFactor(), 2).'.', 'prepaid_factor');
        }
        if (Dec::cmp($out['factors']['payg'], $policy->paygFactor()) < 0) {
            $add('payg_factor_below_standard', 'needs_approval', 'PAYG factor '.$out['factors']['payg'].' is below the standard '.Dec::fixed($policy->paygFactor(), 2).'.', 'payg_factor');
        }
        foreach ($out['bundles'] as $i => $b) {
            $f = $b['factor'];
            if (Dec::cmp($f, $policy->prepaidFactor()) >= 0) continue;
            if (Dec::cmp($f, $policy->volumeFactorMin()) < 0) {
                $strategic = $this->concession($in, 'volume_factor_out_of_range')['strategic_reason'] ?? null;
                $add('volume_factor_out_of_range', $strategic ? 'needs_approval' : 'block',
                    "Bundle '{$b['name']}' factor {$f} is below the minimum ".Dec::fixed($policy->volumeFactorMin(), 2).($strategic ? ' (strategic override requested).' : '; only a strategic override can allow it.'), "bundles.{$i}.factor");
            } else {
                $add('volume_pricing', 'needs_approval', "Bundle '{$b['name']}' uses volume pricing (factor {$f}).", "bundles.{$i}.factor");
            }
            if (empty($in['commitment'])) {
                $add('volume_pricing_without_commitment', 'block', "Volume pricing on '{$b['name']}' needs a binding usage commitment.", 'commitment');
            }
        }

        // Subscription
        $sub = $out['subscription'];
        $minSub = $sub['min_subscription_minor'];
        foreach (array_filter(['proposed_minor' => $sub['proposed_minor'], 'pilot_minor' => $sub['pilot_minor']], fn ($x) => $x !== null) as $field => $amount) {
            if ($minSub !== null && $amount < $minSub) {
                $add('subscription_below_minimum', 'needs_approval', 'The subscription ('.Money::minor($amount)->format().') is below the lowest price of '.Money::minor($minSub)->format().' per month.', "subscription.{$field}");
                break;
            }
        }
        if ($sub['proposed_minor'] !== null && $sub['min_gross_margin_pct'] !== null && $sub['proposed_margin_pct'] !== null
            && Dec::cmp($sub['proposed_margin_pct'], $sub['min_gross_margin_pct']) < 0) {
            $add('margin_below_floor', 'needs_approval', 'The subscription keeps a margin of '.Dec::trim($sub['proposed_margin_pct']).'%; the lowest is '.Dec::trim($sub['min_gross_margin_pct']).'%.', 'subscription.proposed_minor');
        }
        if ($sub['proposed_minor'] === null) $add('subscription_missing', 'block', 'Enter the subscription price.', 'subscription.proposed_minor');

        $impl = $out['implementation'];
        if ($impl['proposed_minor'] === null) {
            $add('implementation_fee_missing', 'block', 'Enter the setup fee (0 when there is none).', 'implementation_fee_minor');
        } elseif ($impl['recommended_minor'] !== null && $impl['proposed_minor'] < $impl['recommended_minor']) {
            $add('implementation_below_recommendation', 'needs_approval', 'The setup fee ('.Money::minor($impl['proposed_minor'])->format().') is below the recommended '.Money::minor($impl['recommended_minor'])->format().'.', 'implementation_fee_minor');
        }
        if ($impl['unknown_roles'] || $sub['support_unknown_roles']) {
            $add('staff_rate_missing', 'warn', 'The hourly cost is not set for: '.implode(', ', array_unique(array_merge($impl['unknown_roles'], $sub['support_unknown_roles']))).'.', 'implementation');
        }

        // Pilot discount
        $pilot = $sub['pilot_minor'];
        $isDiscount = $pilot !== null && $sub['proposed_minor'] !== null && $pilot < $sub['proposed_minor'];
        if ($isDiscount) {
            $expiry = $in['subscription']['discount_expiry_date'] ?? null;
            $start = $in['subscription']['pilot_start'] ?? $in['pilot_start'] ?? null;
            if (! $expiry) {
                $add('pilot_discount_without_expiry', 'block', 'Enter the date the pilot price ends.', 'subscription.discount_expiry_date');
            } else {
                $months = $start ? Carbon::parse($start)->diffInMonths(Carbon::parse($expiry)->addDay()) : null;
                $contractEnd = $in['contract_end'] ?? null;
                $lifetime = ($months !== null && $months >= 12) || ($contractEnd && Carbon::parse($expiry)->gte(Carbon::parse($contractEnd)));
                if ($lifetime) {
                    $add('lifetime_discount', 'block', 'The pilot price lasts as long as the contract. End it earlier, or make it the normal price.', 'subscription.discount_expiry_date');
                } elseif ($months !== null && $months > $policy->maxPilotDiscountMonths()) {
                    $add('pilot_discount_over_max_months', 'needs_approval', "The pilot price lasts {$months} months; the longest is {$policy->maxPilotDiscountMonths()}.", 'subscription.discount_expiry_date');
                }
            }
            $add('pilot_discount', 'needs_approval', 'The pilot price is a discount on the normal price, until '.($expiry ? Carbon::parse($expiry)->format('j M Y') : 'its end date').'.', 'subscription.pilot_minor');
        }

        // Custom development must never be buried in the subscription
        $flagged = array_filter($in['scope_custom_items'] ?? [], fn ($i) => ($i['separately_priced'] ?? true));
        if ($flagged && empty($in['custom_development'])) {
            $add('custom_dev_bundled_in_subscription', 'block', count($flagged).' scoped custom development item(s) have no separate priced line.', 'custom_development');
        }

        foreach (['custom_development', 'integrations', 'support_addons'] as $field) {
            foreach ($in[$field] ?? [] as $l) {
                if ((int) ($l['price_minor'] ?? 0) <= 0) $add('line_without_price', 'warn', 'No price for "'.($l['description'] ?? '').'": the customer would see 0.00.', $field);
            }
        }

        // Concessions themselves
        foreach ($in['concessions'] ?? [] as $i => $c) {
            if (trim((string) ($c['reason'] ?? '')) === '') $add('concession_without_reason', 'block', 'Every concession needs a written reason.', "concessions.{$i}.reason");
            if (empty($c['expires_at'])) $add('concession_not_time_limited', 'block', 'Every concession needs an expiry date.', "concessions.{$i}.expires_at");
        }

        // Coverage of needs_approval by concessions
        foreach ($v as &$item) {
            $item['concession_type'] = self::CONCESSION_TYPES[$item['code']] ?? null;
            $item['covered'] = $item['severity'] === 'needs_approval' ? $this->covered($in, $item['code']) : null;
        }
        unset($item);

        return $v;
    }

    public static function blocking(array $violations): array
    {
        return array_values(array_filter($violations, fn ($v) => $v['severity'] === 'block'));
    }

    public static function uncovered(array $violations): array
    {
        return array_values(array_filter($violations, fn ($v) => $v['severity'] === 'needs_approval' && ! $v['covered']));
    }

    private function concession(array $in, string $code): ?array
    {
        foreach ($in['concessions'] ?? [] as $c) if (($c['violation_code'] ?? null) === $code) return $c;

        return null;
    }

    private function covered(array $in, string $code): bool
    {
        $c = $this->concession($in, $code);

        return $c && trim((string) ($c['reason'] ?? '')) !== '' && ! empty($c['expires_at']);
    }
}
