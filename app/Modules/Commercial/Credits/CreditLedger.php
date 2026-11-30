<?php

namespace App\Modules\Commercial\Credits;

use App\Modules\Commercial\Models\Allotment;
use App\Modules\Commercial\Models\Balance;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\LedgerEntry;
use App\Modules\Commercial\Models\Reservation;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Support\Audit;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Append-only credit ledger with one balance row per contract (Principle 7).
 *
 * Every ledger entry is the signed change of AVAILABLE (unreserved) credits:
 *   allot +x · reserve −x · release +x · consume −x · expire −x · adjust ±x · refund −x
 * so  Σ ledger.credits = balance.available  and  balance.reserved = Σ open reservations.  (reconcile() checks both)
 *
 * All changes run in a transaction holding the balance row lock (SELECT … FOR UPDATE) and decrement with a
 * conditional UPDATE (… WHERE available >= x), so two parallel jobs can never spend the same credits and the
 * available balance can never go negative. PAYG usage beyond the balance is not a ledger entry: it is tracked on
 * the balance (payg_credits) and the usage event, and invoiced at period close.
 * Every entry has a unique idempotency key: replaying an operation is a no-op.
 */
class CreditLedger
{
    public const SOURCE_PRIORITY = ['included' => 0, 'rollover' => 1, 'goodwill' => 2, 'adjustment' => 3, 'prepaid_bundle' => 4];

    public function balance(Contract $contract): Balance
    {
        return Balance::firstOrCreate(['contract_id' => $contract->id], ['organization_id' => $contract->organization_id, 'available' => '0', 'reserved' => '0']);
    }

    /** Add credits. Idempotent on $key. */
    public function allot(Contract $contract, string $source, Credits $credits, CarbonInterface $validFrom, ?CarbonInterface $expiresAt, string $key,
        array $extra = []): Allotment
    {
        return $this->locked($contract, function (Balance $balance) use ($contract, $source, $credits, $validFrom, $expiresAt, $key, $extra) {
            if ($existing = Allotment::where('idempotency_key', $key)->first()) return $existing;
            $allotment = Allotment::create(array_merge([
                'organization_id' => $contract->organization_id, 'contract_id' => $contract->id, 'source' => $source,
                'credits_total' => $credits->value, 'credits_remaining' => $credits->value, 'valid_from' => $validFrom, 'expires_at' => $expiresAt,
                'idempotency_key' => $key,
            ], $extra));
            $this->entry($balance, 'allot', $credits, "allot:{$key}", ['allotment_id' => $allotment->id, 'meta' => ['source' => $source]]);
            Audit::record('credits.allotted', $allotment, null, ['source' => $source, 'credits' => $credits->value, 'expires_at' => $expiresAt?->toIso8601String()]);

            return $allotment;
        });
    }

    /** Reserve prepaid credits for an action about to run. Null when the balance is too low. Idempotent on reference key. */
    public function reserve(Contract $contract, string $referenceKey, string $actionType, Credits $credits, int $ttlMinutes, string $basis = 'prepaid'): ?Reservation
    {
        return $this->locked($contract, function (Balance $balance) use ($contract, $referenceKey, $actionType, $credits, $ttlMinutes, $basis) {
            if ($existing = Reservation::where('reference_key', $referenceKey)->first()) {
                return $existing->status === 'open' ? $existing : null;
            }
            if ($basis === 'prepaid') {
                if (! $this->decrement($balance, $credits, 'reserved')) return null;
            }
            $reservation = Reservation::create([
                'contract_id' => $contract->id, 'organization_id' => $contract->organization_id, 'reference_key' => $referenceKey,
                'action_type' => $actionType, 'credits' => $credits->value, 'charge_basis' => $basis, 'status' => 'open',
                'expires_at' => now()->addMinutes($ttlMinutes),
            ]);
            if ($basis === 'prepaid') $this->entry($balance, 'reserve', $credits->negate(), "reserve:{$referenceKey}", ['reservation_id' => $reservation->id], false);

            return $reservation;
        });
    }

    /** Give a reservation back without consuming (action failed, cancelled, or stale). */
    public function release(Reservation $reservation, string $why = 'released'): void
    {
        $contract = Contract::findOrFail($reservation->contract_id);
        $this->locked($contract, function (Balance $balance) use ($reservation, $why) {
            $r = Reservation::whereKey($reservation->id)->lockForUpdate()->first();
            if (! $r || $r->status !== 'open') return;
            $this->releaseLocked($balance, $r, $why);
            $r->update(['status' => 'released']);
        });
    }

    /**
     * Consume credits for a finished action: settle its reservation (if any) and charge the actual amount.
     * Prepaid allotments are used FIFO (earliest expiry, included before bought); any rest is PAYG when allowed.
     * @return array{prepaid:Credits, payg:Credits, uncharged:Credits, allotments:array}
     */
    public function consume(Contract $contract, Credits $credits, string $key, ?string $reservationKey = null, bool $allowPayg = false, ?int $usageEventId = null): array
    {
        return $this->locked($contract, function (Balance $balance) use ($contract, $credits, $key, $reservationKey, $allowPayg, $usageEventId) {
            $done = LedgerEntry::where('idempotency_key', 'like', "consume:{$key}%")->exists() || LedgerEntry::where('idempotency_key', "nocharge:{$key}")->exists();
            if ($done) return ['prepaid' => Credits::zero(), 'payg' => Credits::zero(), 'uncharged' => Credits::zero(), 'allotments' => [], 'duplicate' => true];

            $reservation = $reservationKey ? Reservation::where('reference_key', $reservationKey)->lockForUpdate()->first() : null;
            if ($reservation && $reservation->status === 'open') {
                $allowPayg = $allowPayg || $reservation->charge_basis === 'payg';
                $this->releaseLocked($balance, $reservation, 'settled');
                $reservation->update(['status' => 'settled']);
            }

            $available = Credits::of($balance->fresh()->available);
            $prepaid = $credits->min($available->isNegative() ? Credits::zero() : $available);
            $rest = $credits->sub($prepaid);
            $payg = $allowPayg ? $rest : Credits::zero();
            $uncharged = $allowPayg ? Credits::zero() : $rest;

            $used = [];
            if ($prepaid->isPositive()) {
                if (! $this->decrement($balance, $prepaid, 'available')) throw new \RuntimeException('Concurrent balance change.');
                $left = $prepaid;
                $allotments = Allotment::where('contract_id', $contract->id)->where('credits_remaining', '>', 0)->lockForUpdate()->get()
                    ->sort(fn ($a, $b) => [$a->expires_at?->timestamp ?? PHP_INT_MAX, self::SOURCE_PRIORITY[$a->source] ?? 9, $a->id]
                        <=> [$b->expires_at?->timestamp ?? PHP_INT_MAX, self::SOURCE_PRIORITY[$b->source] ?? 9, $b->id]);
                foreach ($allotments as $a) {
                    if (! $left->isPositive()) break;
                    $take = $left->min(Credits::of($a->credits_remaining));
                    $a->update(['credits_remaining' => Credits::of($a->credits_remaining)->sub($take)->value]);
                    $balance->refresh();
                    $this->entry($balance, 'consume', $take->negate(), "consume:{$key}:a{$a->id}", ['allotment_id' => $a->id, 'usage_event_id' => $usageEventId], false);
                    $used[] = ['allotment_id' => $a->id, 'source' => $a->source, 'credits' => $take->value];
                    $left = $left->sub($take);
                }
            }
            if ($payg->isPositive()) {
                $this->rollPaygPeriod($balance);
                $balance->update([
                    'payg_credits' => Credits::of($balance->payg_credits)->add($payg)->value,
                    'payg_uninvoiced_credits' => Credits::of($balance->payg_uninvoiced_credits)->add($payg)->value,
                ]);
            }
            if (! $prepaid->isPositive()) {
                // Mark the key as processed even when nothing came from allotments (idempotency)
                LedgerEntry::create(['organization_id' => $balance->organization_id, 'contract_id' => $balance->contract_id, 'entry_type' => 'consume',
                    'credits' => '0', 'usage_event_id' => $usageEventId, 'idempotency_key' => "nocharge:{$key}", 'balance_after' => $balance->fresh()->available,
                    'meta' => ['payg' => $payg->value, 'uncharged' => $uncharged->value], 'created_at' => now()]);
            }

            return ['prepaid' => $prepaid, 'payg' => $payg, 'uncharged' => $uncharged, 'allotments' => $used, 'duplicate' => false];
        });
    }

    /** Expire one allotment's unused credits (never below 0 available; reserved credits stay until settled). */
    public function expire(Allotment $allotment): Credits
    {
        $contract = Contract::findOrFail($allotment->contract_id);

        return $this->locked($contract, function (Balance $balance) use ($allotment) {
            $a = Allotment::whereKey($allotment->id)->lockForUpdate()->first();
            if ($a->expired_at) return Credits::zero();
            $remaining = Credits::of($a->credits_remaining);
            $available = Credits::of($balance->available);
            $amount = $remaining->min($available->isNegative() ? Credits::zero() : $available);
            if ($amount->isPositive()) {
                $this->decrement($balance, $amount, 'available');
                $balance->refresh();
                $this->entry($balance, 'expire', $amount->negate(), "expire:a{$a->id}", ['allotment_id' => $a->id], false);
            }
            $a->update(['credits_remaining' => $remaining->sub($amount)->value, 'expired_at' => now()]);

            return $amount;
        });
    }

    /** Staff adjustment (approved elsewhere). Positive adds to an adjustment allotment; negative removes from available. */
    public function adjust(Contract $contract, Credits $credits, string $key, string $reason, ?int $adminId): void
    {
        if ($credits->isPositive()) {
            $this->allot($contract, 'adjustment', $credits, now(), null, $key, ['note' => $reason, 'created_by' => $adminId]);

            return;
        }
        $this->locked($contract, function (Balance $balance) use ($credits, $key, $reason, $contract) {
            if (LedgerEntry::where('idempotency_key', "adjust:{$key}")->exists()) return;
            $amount = $credits->negate();
            if (! $this->decrement($balance, $amount, 'available')) throw new \DomainException('The adjustment is larger than the available balance.');
            $this->takeFifo($contract, $amount);
            $balance->refresh();
            $this->entry($balance, 'adjust', $credits, "adjust:{$key}", ['meta' => ['reason' => $reason]], false);
        });
    }

    /** Balance rows vs ledger sums and open reservations. @return array<int,array> drifts */
    public function reconcile(): array
    {
        $drift = [];
        foreach (Balance::all() as $b) {
            $ledger = Dec::fixed((string) (LedgerEntry::where('contract_id', $b->contract_id)->sum('credits') ?: '0'), 4);
            $reserved = Dec::fixed((string) (Reservation::where('contract_id', $b->contract_id)->where('status', 'open')->where('charge_basis', 'prepaid')->sum('credits') ?: '0'), 4);
            $allotments = Dec::fixed((string) (Allotment::where('contract_id', $b->contract_id)->sum('credits_remaining') ?: '0'), 4);
            $available = Dec::fixed(Dec::input($b->available), 4);
            $expectAllot = Dec::fixed(Dec::add($available, Dec::input($b->reserved)), 4);
            if (Dec::cmp($ledger, $available) !== 0 || Dec::cmp($reserved, Dec::input($b->reserved)) !== 0 || Dec::cmp($allotments, $expectAllot) !== 0) {
                $drift[] = ['contract_id' => $b->contract_id, 'available' => $available, 'ledger_sum' => $ledger, 'reserved' => Dec::fixed(Dec::input($b->reserved), 4),
                    'open_reservations' => $reserved, 'allotments_remaining' => $allotments];
            }
        }

        return $drift;
    }

    public function paygCreditsThisMonth(Contract $contract): Credits
    {
        $b = $this->balance($contract);

        return $b->payg_period === now()->format('Y-m') ? Credits::of($b->payg_credits) : Credits::zero();
    }

    // ── internals ──────────────────────────────────────────────────────────────────

    private function locked(Contract $contract, callable $fn)
    {
        return DB::transaction(function () use ($contract, $fn) {
            $this->balance($contract);
            $balance = Balance::where('contract_id', $contract->id)->lockForUpdate()->first();

            return $fn($balance);
        }, 3);
    }

    /** Atomic conditional decrement of available; for 'reserved' also increments reserved. */
    private function decrement(Balance $balance, Credits $credits, string $purpose): bool
    {
        $q = DB::table('commercial_balances')->where('id', $balance->id)->where('available', '>=', $credits->value);
        $changes = ['available' => DB::raw('available - '.$credits->value), 'updated_at' => now()];
        if ($purpose === 'reserved') $changes['reserved'] = DB::raw('reserved + '.$credits->value);
        $ok = $q->update($changes) === 1;
        $balance->refresh();

        return $ok;
    }

    private function releaseLocked(Balance $balance, Reservation $r, string $why): void
    {
        if ($r->charge_basis !== 'prepaid') return;
        DB::table('commercial_balances')->where('id', $balance->id)->update([
            'available' => DB::raw('available + '.Credits::of($r->credits)->value),
            'reserved' => DB::raw('reserved - '.Credits::of($r->credits)->value), 'updated_at' => now(),
        ]);
        $balance->refresh();
        $this->entry($balance, 'release', Credits::of($r->credits), "release:{$r->reference_key}", ['reservation_id' => $r->id, 'meta' => ['why' => $why]], false);
    }

    private function takeFifo(Contract $contract, Credits $amount): void
    {
        $left = $amount;
        foreach (Allotment::where('contract_id', $contract->id)->where('credits_remaining', '>', 0)->orderBy('expires_at')->orderBy('id')->lockForUpdate()->get() as $a) {
            if (! $left->isPositive()) break;
            $take = $left->min(Credits::of($a->credits_remaining));
            $a->update(['credits_remaining' => Credits::of($a->credits_remaining)->sub($take)->value]);
            $left = $left->sub($take);
        }
    }

    private function rollPaygPeriod(Balance $balance): void
    {
        $period = now()->format('Y-m');
        if ($balance->payg_period !== $period) $balance->update(['payg_period' => $period, 'payg_credits' => '0']);
    }

    /** Write one ledger entry. When $applyToAvailable, also add the credits to the balance (allot). */
    private function entry(Balance $balance, string $type, Credits $credits, string $key, array $attrs = [], bool $applyToAvailable = true): ?LedgerEntry
    {
        if (LedgerEntry::where('idempotency_key', $key)->exists()) return null;
        if ($applyToAvailable) {
            DB::table('commercial_balances')->where('id', $balance->id)->update(['available' => DB::raw('available + '.$credits->value), 'updated_at' => now()]);
            $balance->refresh();
        }

        return LedgerEntry::create(array_merge([
            'organization_id' => $balance->organization_id, 'contract_id' => $balance->contract_id, 'entry_type' => $type,
            'credits' => $credits->value, 'idempotency_key' => $key, 'balance_after' => Credits::of($balance->available)->value, 'created_at' => now(),
        ], $attrs));
    }
}
