<?php

namespace App\Modules\Commercial\Credits;

use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Money;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use App\Modules\Commercial\Policy\PricingPolicy;
use App\Modules\Commercial\Pricing\RateCards;
use App\Modules\Commercial\Support\OrgAccess;

/**
 * Pre-flight for an AI action. Estimation uses the contract's rate card and RESERVES credits atomically; after the
 * action UsageMeter settles (consume) and releases the difference.
 *
 *   enforcement off   → always allow, nothing reserved (shadow metering)
 *   enforcement warn  → reserve when possible, never pause; exhaustion is reported but work continues
 *   enforcement enforce → reserve, else apply the contract's control:
 *       hard_stop       pause (credits_exhausted)
 *       admin_approval  one open continuation request + pause, until a bundle or a limited PAYG continuation
 *       capped_payg     allow at the PAYG rate until the monthly cap, then pause (monthly_cap_reached)
 *       auto_recharge   not offered (no stored payment method); behaves as hard_stop
 *   overdue invoice (not a bundle) → paused until it is paid, whatever the control and the credits left
 *   first invoice not paid yet → only the starter credits; when they run out, paused whatever the control
 *       (the customer chose to pay first: no starter credits, paused until it is paid)
 *   no active contract → Q-UNCONTRACTED: allow, meter in shadow
 */
class CreditGate
{
    public const PAY_FIRST = 'Your AI credits are added when the first invoice is paid. Pay it under Billing & AI usage → Invoices.';

    public function __construct(
        private CreditLedger $ledger = new CreditLedger(),
        private RateCards $rateCards = new RateCards(),
        private ContinuationService $continuations = new ContinuationService(),
    ) {
    }

    public function authorize(?int $organizationId, string $actionType, string|int $estimatedUnits, array $context = []): GateDecision
    {
        if (! config('commercial.enabled') || ! $organizationId) return GateDecision::allow('none', shadow: true);
        $contract = OrgAccess::contractFor($organizationId);
        $mode = OrgAccess::enforcement($organizationId);
        if (! $contract) return GateDecision::allow('none', shadow: true);
        if ($mode === 'off') return GateDecision::allow('none', shadow: true, contractId: $contract->id);
        if (OrgAccess::isInternal($organizationId)) return GateDecision::allow('none', shadow: true, contractId: $contract->id);

        if ($contract->status === 'suspended') {
            return $mode === 'enforce' ? GateDecision::pause('contract_suspended', $contract->id) : GateDecision::allow('none', warning: 'contract_suspended', contractId: $contract->id);
        }
        if ($contract->hasOverdueInvoice()) {
            if ($mode === 'enforce') return GateDecision::pause('invoice_overdue', $contract->id);
            $overdue = 'invoice_overdue';
        }

        $credits = $this->rateCards->credits($contract, $actionType, $estimatedUnits);
        if (! $credits->isPositive()) return GateDecision::allow('none', contractId: $contract->id);

        $policy = PricingPolicy::forContract($contract);
        $key = (string) ($context['reference_key'] ?? ('gate:'.$actionType.':'.uniqid('', true)));
        $reservation = $this->ledger->reserve($contract, $key, $actionType, $credits, $policy->reservationTtlMinutes());
        if ($reservation) return GateDecision::allow('prepaid', $reservation->id, $key, warning: $overdue ?? null, contractId: $contract->id);

        // Not enough prepaid credits
        $decision = $this->exhausted($contract, $policy, $credits, $key);
        if (! $decision->allowed() && $mode === 'warn') {
            return GateDecision::allow('none', warning: $decision->reason, contractId: $contract->id);
        }

        return $decision;
    }

    private function exhausted(Contract $contract, PricingPolicy $policy, Credits $credits, string $key): GateDecision
    {
        // Before the first invoice is paid only the starter credits can be used, whatever the control
        // (a customer who chose to pay first has no credits yet: nothing ran out, so no email)
        if ($contract->awaitsFirstPayment()) {
            if ($contract->startsWithTrial()) $this->notifyOnce($contract, 'exhausted', 'commercial.credits_exhausted', ['behaviour' => 'AI actions are paused until the first invoice is paid. Paying it adds the rest of your credits.']);

            return GateDecision::pause('credits_exhausted', $contract->id);
        }
        $this->notifyExhausted($contract);
        $control = $contract->control_mode ?? 'hard_stop';

        if ($control === 'capped_payg') {
            $cap = $contract->monthly_cap_minor;
            if (! $cap) return GateDecision::pause('monthly_cap_reached', $contract->id); // never unlimited
            $used = $this->ledger->paygCreditsThisMonth($contract)->add($credits);
            $spend = Money::ofDecimal(Dec::mul($used->value, $policy->paygPricePerCredit()));
            if ($spend->minor > (int) $cap) {
                $this->notifyOnce($contract, 'cap_reached', 'commercial.credits_exhausted', ['behaviour' => 'This month\'s pay-as-you-go spending cap is reached, so AI actions are paused until next month or until credits are added.']);

                return GateDecision::pause('monthly_cap_reached', $contract->id);
            }
            $r = $this->ledger->reserve($contract, $key, 'payg', $credits, $policy->reservationTtlMinutes(), 'payg');

            return GateDecision::allow('payg', $r?->id, $key, contractId: $contract->id);
        }

        if ($control === 'admin_approval') {
            if ($this->continuations->activePayg($contract, $credits)) {
                $r = $this->ledger->reserve($contract, $key, 'payg', $credits, $policy->reservationTtlMinutes(), 'payg');

                return GateDecision::allow('payg', $r?->id, $key, contractId: $contract->id);
            }
            $this->continuations->openFor($contract);

            return GateDecision::pendingApproval($contract->id);
        }

        return GateDecision::pause('credits_exhausted', $contract->id);
    }

    private function notifyExhausted(Contract $contract): void
    {
        $behaviour = match ($contract->control_mode) {
            'admin_approval' => 'AI actions are paused. Your account administrator has been asked to approve more credits.',
            'capped_payg' => 'AI actions continue at the pay-as-you-go rate until your monthly spending cap.',
            default => 'AI actions are paused until credits are added.',
        };
        $this->notifyOnce($contract, 'exhausted', 'commercial.credits_exhausted', ['behaviour' => $behaviour]);
    }

    private function notifyOnce(Contract $contract, string $alert, string $event, array $data): void
    {
        $period = (new AllotmentService($this->ledger))->period($contract)['key'];
        if (ThresholdAlerts::once($contract->id, $period, $alert)) {
            app(CommercialNotifier::class)->customer($event, OrgAccess::accountAdmins((int) $contract->organization_id), $data);
        }
    }

    /** Why a round cannot be switched to AI review now (no credits to run it), or null when it can. */
    public function aiChoiceBlocked(int $organizationId): ?string
    {
        $state = $this->pauseState($organizationId);

        return $state['paused'] ? 'AI review needs AI credits, and none are available now. '.$state['message'].' Choose Manual review, or add credits first.' : null;
    }

    /** Is AI paused for this organization right now (for banners and resume checks)? */
    public function pauseState(?int $organizationId): array
    {
        $none = ['paused' => false, 'reason' => null, 'message' => null];
        if (! config('commercial.enabled') || ! $organizationId) return $none;
        $contract = OrgAccess::contractFor($organizationId);
        if (! $contract || OrgAccess::enforcement($organizationId) !== 'enforce' || OrgAccess::isInternal($organizationId)) return $none;
        if ($contract->status === 'suspended') {
            $d = GateDecision::pause('contract_suspended');

            return ['paused' => true, 'reason' => $d->reason, 'message' => $d->message()];
        }
        if ($contract->hasOverdueInvoice()) {
            $d = GateDecision::pause('invoice_overdue');

            return ['paused' => true, 'reason' => $d->reason, 'message' => $d->message()];
        }
        $available = Credits::of($this->ledger->balance($contract)->available);
        $min = $this->rateCards->credits($contract, 'application_review', 1);
        if ($available->gte($min) && $available->isPositive()) return $none;
        if ($contract->awaitsFirstPayment()) {
            $d = GateDecision::pause('credits_exhausted');

            return ['paused' => true, 'reason' => $d->reason, 'message' => $contract->startsWithTrial() ? $d->message() : self::PAY_FIRST];
        }
        if ($contract->control_mode === 'capped_payg' && $contract->monthly_cap_minor) {
            $policy = PricingPolicy::forContract($contract);
            $spend = Money::ofDecimal(Dec::mul($this->ledger->paygCreditsThisMonth($contract)->add($min)->value, $policy->paygPricePerCredit()));
            if ($spend->minor <= (int) $contract->monthly_cap_minor) return $none;
            $d = GateDecision::pause('monthly_cap_reached');

            return ['paused' => true, 'reason' => $d->reason, 'message' => $d->message()];
        }
        if ($contract->control_mode === 'admin_approval' && $this->continuations->activePayg($contract, $min)) return $none;
        $d = $contract->control_mode === 'admin_approval' ? GateDecision::pendingApproval() : GateDecision::pause('credits_exhausted');

        return ['paused' => true, 'reason' => $d->reason, 'message' => $d->message()];
    }
}
