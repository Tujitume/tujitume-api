<?php

namespace App\Modules\Commercial\Credits;

use App\Modules\Commercial\Models\AlertSent;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use App\Modules\Commercial\Policy\PricingPolicy;
use App\Modules\Commercial\Support\OrgAccess;

/**
 * 70 / 85 / 100 % alerts of the period's total available credits (included + purchased + rolled over), each fired
 * exactly once per contract and period: the unique (contract, period_key, alert) row is the guard, so the
 * event-driven check after every consume and the daily check can both run without duplicates.
 */
class ThresholdAlerts
{
    public function __construct(private AllotmentService $allotments = new AllotmentService())
    {
    }

    /** @return array{total:string,used:string,remaining:string,percent:string,period_key:string} */
    public function usage(Contract $contract): array
    {
        $current = $this->allotments->currentAllotments($contract);
        $total = Credits::zero();
        $remaining = Credits::zero();
        foreach ($current as $a) {
            $total = $total->add(Credits::of($a->credits_total));
            if (! $a->expired_at) $remaining = $remaining->add(Credits::of($a->credits_remaining));
        }
        $used = $total->sub($remaining);
        $percent = $total->isPositive() ? Dec::fixed(Dec::mul(Dec::div($used->value, $total->value), 100), 1) : '0.0';

        return ['total' => $total->value, 'used' => $used->value, 'remaining' => $remaining->value, 'percent' => $percent,
            'period_key' => $this->allotments->period($contract)['key']];
    }

    /** @return int[] thresholds newly fired */
    public function check(Contract $contract): array
    {
        $u = $this->usage($contract);
        if (Dec::cmp($u['total'], 0) <= 0) return [];
        $thresholds = (PricingPolicy::active() ?? PricingPolicy::forCalculator())->alertThresholds();
        $fired = [];
        foreach ($thresholds as $t) {
            if (Dec::cmp($u['percent'], $t) < 0) continue;
            $inserted = AlertSent::query()->insertOrIgnore(['contract_id' => $contract->id, 'period_key' => $u['period_key'], 'alert' => "threshold_{$t}", 'sent_at' => now()]);
            if ($inserted < 1) continue;
            $fired[] = (int) $t;
            app(CommercialNotifier::class)->customer('commercial.credit_alert', OrgAccess::accountAdmins((int) $contract->organization_id), [
                'threshold' => $t, 'percent_used' => $u['percent'], 'used' => Credits::of($u['used'])->display(), 'total' => Credits::of($u['total'])->display(),
            ]);
        }

        return $fired;
    }

    /** Alerts already reached this period (for banners). */
    public function current(Contract $contract): ?array
    {
        $u = $this->usage($contract);
        $reached = AlertSent::where('contract_id', $contract->id)->where('period_key', $u['period_key'])->where('alert', 'like', 'threshold_%')
            ->pluck('alert')->map(fn ($a) => (int) str_replace('threshold_', '', $a))->max();

        return $reached ? ['threshold' => $reached, 'percent_used' => $u['percent']] : null;
    }

    /** Fire-once helper for other alerts (exhausted, discount reminders, deadline notices). */
    public static function once(int $contractId, string $periodKey, string $alert): bool
    {
        return AlertSent::query()->insertOrIgnore(['contract_id' => $contractId, 'period_key' => $periodKey, 'alert' => $alert, 'sent_at' => now()]) > 0;
    }
}
