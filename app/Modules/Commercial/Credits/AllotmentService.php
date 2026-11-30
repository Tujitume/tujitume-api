<?php

namespace App\Modules\Commercial\Credits;

use App\Modules\Commercial\Models\Allotment;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Reservation;
use App\Modules\Commercial\Money\Credits;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Included credits per usage period, expiry and rollover (contract credit_terms; Q-EXPIRY: validity is a required
 * contract field, no default is invented). Rollover moves unused included credits once into the next period.
 */
class AllotmentService
{
    public const PERIOD_MONTHS = ['monthly' => 1, 'quarterly' => 3, 'annual' => 12];

    public function __construct(private CreditLedger $ledger = new CreditLedger())
    {
    }

    /** @return array{start:Carbon,end:Carbon,key:string} the usage period containing $date */
    public function period(Contract $contract, ?CarbonInterface $date = null): array
    {
        $date = Carbon::instance($date ?? now());
        $months = self::PERIOD_MONTHS[$contract->credit_terms['usage_period'] ?? 'monthly'] ?? 1;
        $start = Carbon::parse($contract->start_date ?? $date)->startOfDay();
        if ($date->lt($start)) $date = $start->copy();
        $elapsed = (int) floor($start->diffInMonths($date));
        $index = intdiv($elapsed, $months);
        $pStart = $start->copy()->addMonthsNoOverflow($index * $months);
        if ($pStart->gt($date)) $pStart = $start->copy()->addMonthsNoOverflow(max(0, $index - 1) * $months);
        $pEnd = $pStart->copy()->addMonthsNoOverflow($months)->subDay()->endOfDay();

        return ['start' => $pStart, 'end' => $pEnd, 'key' => $pStart->format('Y-m-d')];
    }

    /** Allot the period's included credits (idempotent per contract and period). */
    public function allotIncluded(Contract $contract, ?CarbonInterface $date = null): ?Allotment
    {
        $credits = Credits::of($contract->includedCreditsPerPeriod());
        if (! $credits->isPositive() || $contract->status !== 'active') return null;
        $p = $this->period($contract, $date);
        if ($contract->end_date && $p['start']->gt(Carbon::parse($contract->end_date)->endOfDay())) return null;

        return $this->ledger->allot($contract, 'included', $credits, $p['start'], $this->expiry($contract, $p), "included:c{$contract->id}:{$p['key']}", [
            'period_key' => $p['key'], 'rollover' => (bool) ($contract->credit_terms['rollover'] ?? false), 'price_minor' => 0,
        ]);
    }

    public function expiry(Contract $contract, array $period): Carbon
    {
        $days = $contract->credit_terms['validity_days'] ?? null;
        $end = $period['end']->copy();
        if ($days) {
            $byDays = $period['start']->copy()->addDays((int) $days)->subSecond();
            if ($byDays->lt($end)) $end = $byDays;
        }

        return $end;
    }

    /** Expire due allotments; included ones with rollover move their unused credits into the next period first. */
    public function expireDue(): array
    {
        $done = [];
        Allotment::whereNull('expired_at')->whereNotNull('expires_at')->where('expires_at', '<=', now())->orderBy('id')->each(function (Allotment $a) use (&$done) {
            $contract = Contract::find($a->contract_id);
            if ($contract && $a->rollover && $a->source === 'included' && Credits::of($a->credits_remaining)->isPositive() && $contract->status === 'active') {
                $next = $this->period($contract, Carbon::parse($a->expires_at)->addSecond());
                $this->ledger->allot($contract, 'rollover', Credits::of($a->credits_remaining), $next['start'], $next['end'], "rollover:a{$a->id}", [
                    'period_key' => $next['key'], 'rollover' => false, 'note' => "Rolled over from allotment #{$a->id}",
                ]);
            }
            $done[$a->id] = $this->ledger->expire($a)->value;
        });

        return $done;
    }

    /** Release stale reservations (reservation_ttl_minutes passed without settlement). */
    public function releaseStale(): int
    {
        $n = 0;
        Reservation::where('status', 'open')->where('expires_at', '<', now())->each(function (Reservation $r) use (&$n) {
            $this->ledger->release($r, 'stale');
            $n++;
        });

        return $n;
    }

    /** Allotments valid in the period around now (included + purchased + rolled over), for alerts and the customer view. */
    public function currentAllotments(Contract $contract)
    {
        $p = $this->period($contract);

        return Allotment::where('contract_id', $contract->id)
            ->where('valid_from', '<=', $p['end'])
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', $p['start']))
            ->orderBy('expires_at')->orderBy('id')->get();
    }
}
