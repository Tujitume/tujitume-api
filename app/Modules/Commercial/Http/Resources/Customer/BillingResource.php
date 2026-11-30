<?php

namespace App\Modules\Commercial\Http\Resources\Customer;

use App\Modules\Commercial\Models\BundleOption;
use App\Modules\Commercial\Models\ContinuationRequest;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Pricing\ContractService;
use App\Modules\Commercial\Pricing\ProposalBuilder;
use App\Modules\Commercial\Support\MoneyView;

/**
 * Customer whitelists for the "Billing & AI usage" workspace. Only customer prices and credits — never cost,
 * factors, margins, provider names or provider prices (tests serialize every response and assert their absence).
 */
class BillingResource
{
    public static function contract(Contract $c, ?string $rate): array
    {
        $current = $c->subscriptionMinorOn(now());

        return [
            'id' => $c->id, 'plan_code' => $c->plan_code, 'status' => MoneyView::status('contract', $c->status),
            'start_date' => $c->start_date?->toDateString(), 'end_date' => $c->end_date?->toDateString(), 'pilot_end_date' => $c->pilot_end_date?->toDateString(),
            'review_due_at' => $c->review_due_at?->toDateString(),
            'billing_period' => MoneyView::option($c->billing_period),
            'subscription' => [
                'normal' => MoneyView::of((int) $c->subscription_minor, $rate, $c->currency),
                'pilot' => $c->pilot_subscription_minor !== null ? MoneyView::of((int) $c->pilot_subscription_minor, $rate, $c->currency) : null,
                'current' => MoneyView::of($current, $rate, $c->currency),
                'discount_expiry_date' => $c->discount_expiry_date?->toDateString(), 'discount_active' => $c->discountActiveOn(now()),
            ],
            'control_mode' => MoneyView::option($c->control_mode, ProposalBuilder::CONTROL_LABELS),
            'available_controls' => ContractService::AVAILABLE_CONTROLS,
            'monthly_cap' => $c->monthly_cap_minor ? MoneyView::of((int) $c->monthly_cap_minor, $rate, $c->currency) : null,
            'credit_terms' => [
                'included_credits_per_period' => MoneyView::credits($c->includedCreditsPerPeriod()),
                'usage_period' => $c->credit_terms['usage_period'] ?? 'monthly', 'rollover' => (bool) ($c->credit_terms['rollover'] ?? false),
                'validity_days' => $c->credit_terms['validity_days'] ?? null,
            ],
        ];
    }

    public static function bundle(BundleOption $b, ?string $rate): array
    {
        return ['id' => $b->id, 'name' => $b->name, 'credits' => MoneyView::credits($b->credits), 'price' => MoneyView::of((int) $b->price_minor, $rate, $b->currency),
            'validity_days' => $b->validity_days];
    }

    public static function continuation(ContinuationRequest $r, $bundles, ?string $rate, string $paygPerCredit): array
    {
        return [
            'id' => $r->id, 'status' => MoneyView::status('continuation', $r->status), 'reason' => $r->reason,
            'requested_at' => $r->requested_at?->toIso8601String(), 'expires_at' => $r->expires_at?->toIso8601String(),
            'decided_at' => $r->decided_at?->toIso8601String(), 'decision' => $r->type,
            'approved_up_to' => $r->approved_up_to_minor ? MoneyView::of((int) $r->approved_up_to_minor, $rate) : null,
            'invoice_id' => $r->invoice_id,
            'bundle_options' => collect($bundles)->map(fn ($b) => self::bundle($b, $rate))->values()->all(),
            'payg_price_per_credit' => MoneyView::unit($paygPerCredit, $rate),
        ];
    }

    public static function allotment($a): array
    {
        $status = $a->expired_at ? 'expired' : (Credits::of($a->credits_remaining)->isZero() ? 'used' : ($a->valid_from?->isFuture() ? 'scheduled' : 'active'));

        return [
            'id' => $a->id, 'source' => MoneyView::option($a->source, ['included' => 'Included', 'prepaid_bundle' => 'Prepaid bundle', 'goodwill' => 'Goodwill', 'adjustment' => 'Adjustment', 'rollover' => 'Rolled over']),
            'credits_total' => MoneyView::credits($a->credits_total), 'credits_remaining' => MoneyView::credits($a->credits_remaining),
            'valid_from' => $a->valid_from?->toDateString(), 'expires_at' => $a->expires_at?->toDateString(), 'rollover' => (bool) $a->rollover,
            'status' => MoneyView::status('allotment', $status),
        ];
    }
}
