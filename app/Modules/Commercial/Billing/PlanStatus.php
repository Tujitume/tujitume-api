<?php

namespace App\Modules\Commercial\Billing;

use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Support\MoneyView;
use Carbon\Carbon;

/**
 * Where a customer's plan stands today, in one shape for the Billing page, the dashboard banner and the request page
 * (owner, 2026-12-11: "a banner showing time for it to end", "plan active for so and so days", a button to go and pay).
 *
 *   trial             the 7-day trial runs until the first invoice's due date; paying it keeps the plan
 *   trial_ended       that date passed and the first invoice is still open
 *   awaiting_payment  the customer chose to pay first: nothing runs until the first invoice is paid
 *   overdue           a later invoice is past its due date
 *   active            paid: the plan runs until ends_on (the next invoice date, or the contract's end)
 *   suspended         staff paused the contract
 */
class PlanStatus
{
    public static function of(Contract $contract): array
    {
        $today = Carbon::today();
        $open = Invoice::where('contract_id', $contract->id)->whereIn('status', ['issued', 'overdue'])
            ->whereColumn('amount_paid_minor', '<', 'total_minor')->orderBy('due_date')->orderBy('id')->get();
        $first = $open->firstWhere('kind', 'first');
        $overdue = $open->first(fn (Invoice $i) => $i->kind !== 'bundle' && $i->due_date && $i->due_date->lt($today));

        if ($contract->status === 'suspended') {
            $state = 'suspended';
            $endsOn = null;
            $pay = $overdue ?? $open->first();
        } elseif ($first && $contract->startsWithTrial()) {
            $endsOn = $first->due_date;
            $state = $endsOn && $endsOn->lt($today) ? 'trial_ended' : 'trial';
            $pay = $first;
        } elseif ($first) {
            [$state, $endsOn, $pay] = ['awaiting_payment', $first->due_date, $first];
        } elseif ($overdue) {
            [$state, $endsOn, $pay] = ['overdue', $overdue->due_date, $overdue];
        } else {
            $state = 'active';
            $next = $contract->next_invoice_date ? Carbon::parse($contract->next_invoice_date) : null;
            $end = $contract->end_date ? Carbon::parse($contract->end_date) : null;
            $endsOn = $end && (! $next || $end->lt($next)) ? $end : $next;
            $pay = $open->first(fn (Invoice $i) => $i->kind !== 'bundle');
        }

        return [
            'state' => $state,
            'ends_on' => $endsOn?->toDateString(),
            'days_left' => $endsOn ? max(0, (int) $today->diffInDays($endsOn, false)) : null,
            'trial_days' => (int) config('commercial.starter.days', 7),
            // Opened by Request a Proposal / Start a Pilot: when the trial ends unpaid the account is locked until it is paid
            'locks_after_trial' => $contract->startsWithTrial() && \App\Modules\Commercial\Intake\RequestOnly::openedByRequest($contract->organization_id ? (int) $contract->organization_id : null),
            // The plan stops on ends_on (contract end) instead of renewing with the next invoice
            'renews' => $state === 'active' && $endsOn !== null && (! $contract->end_date || ! Carbon::parse($contract->end_date)->equalTo($endsOn)),
            'invoice' => $pay ? self::invoice($pay) : null,
        ];
    }

    private static function invoice(Invoice $i): array
    {
        $rate = $i->fx_rate_snapshot !== null ? (string) $i->fx_rate_snapshot : null;

        return ['id' => $i->id, 'number' => $i->number, 'kind' => $i->kind, 'due_date' => $i->due_date?->toDateString(),
            'balance_due' => MoneyView::of($i->balanceDueMinor(), $rate, $i->currency), 'can_pay' => $i->isPayable()];
    }
}
