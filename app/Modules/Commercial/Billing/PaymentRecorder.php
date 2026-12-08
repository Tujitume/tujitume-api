<?php

namespace App\Modules\Commercial\Billing;

use App\Modules\Commercial\Credits\AllotmentService;
use App\Modules\Commercial\Credits\CreditLedger;
use App\Modules\Commercial\Credits\PausedWork;
use App\Modules\Commercial\Models\BundleOption;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Models\Payment;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Money\Money;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use App\Modules\Commercial\Support\Audit;
use App\Modules\Commercial\Support\OrgAccess;
use Illuminate\Support\Facades\DB;

/**
 * Payments against invoices (manual/bank by finance staff, or M-Pesa via CommercialMpesaController). Applying a
 * payment is idempotent per payment (status succeeded once). When a bundle invoice is fully paid its credits are
 * allotted (prepaid_bundle) and paused AI work resumes.
 */
class PaymentRecorder
{
    public function recordManual(Invoice $invoice, int $amountMinor, string $method, ?string $reference, int $adminId, ?string $receivedAt = null): Payment
    {
        if (! $invoice->isPayable()) throw new \DomainException('invoice_not_payable');
        if ($amountMinor <= 0) throw new \DomainException('amount_invalid');
        $payment = Payment::create([
            'invoice_id' => $invoice->id, 'organization_id' => $invoice->organization_id, 'amount_minor' => $amountMinor, 'currency' => $invoice->currency,
            'method' => $method, 'reference' => $reference ?: null, 'status' => 'pending', 'recorded_by_admin_id' => $adminId,
            'received_at' => $receivedAt ? \Carbon\Carbon::parse($receivedAt) : now(),
        ]);
        Audit::record('payment.recorded', $payment, null, $payment->toArray());

        return $this->succeed($payment);
    }

    /** Mark a pending payment succeeded and apply it (idempotent). */
    public function succeed(Payment $payment, array $meta = []): Payment
    {
        $applied = DB::transaction(function () use ($payment, $meta) {
            $p = Payment::whereKey($payment->id)->lockForUpdate()->first();
            if ($p->status === 'succeeded') return null;
            $invoice = Invoice::whereKey($p->invoice_id)->lockForUpdate()->first();
            $p->update(['status' => 'succeeded', 'received_at' => $p->received_at ?? now(), 'meta' => array_merge($p->meta ?? [], $meta)]);
            $paid = (int) $invoice->amount_paid_minor + (int) $p->amount_minor;
            $updates = ['amount_paid_minor' => $paid];
            if ($paid >= (int) $invoice->total_minor && $invoice->status !== 'paid') {
                $updates += ['status' => 'paid', 'paid_at' => now()];
            }
            $invoice->update($updates);

            return [$p->fresh(), $invoice->fresh()];
        });
        if (! $applied) return $payment->fresh();
        [$payment, $invoice] = $applied;

        $this->afterPaid($invoice, $payment);

        return $payment;
    }

    public function fail(Payment $payment, string $reason): Payment
    {
        if ($payment->status === 'pending') $payment->update(['status' => 'failed', 'failure_reason' => mb_substr($reason, 0, 500)]);

        return $payment->fresh();
    }

    private function afterPaid(Invoice $invoice, Payment $payment): void
    {
        $admins = $invoice->organization_id ? OrgAccess::accountAdmins((int) $invoice->organization_id) : collect();
        $amount = ['number' => $invoice->number, 'amount' => Money::minor((int) $payment->amount_minor, $payment->currency)->format()];
        $byRequest = $invoice->organization_id && (bool) \App\Models\Organizations\Organization::whereKey($invoice->organization_id)->value('opened_by_request');
        if ($invoice->organization_id && ! ($byRequest && $invoice->kind === 'first')) {
            app(CommercialNotifier::class)->customer('commercial.payment_received', $admins, $amount);
        } elseif ($invoice->organization_id) {
            // An account opened by a request paid its first invoice: the dashboard opens now; say so with a sign-in link
            app(CommercialNotifier::class)->customer('commercial.payment_received', $admins, $amount + ['pay_url' => $invoice->payUrl()]);
            if ($invoice->status === 'paid' && ($contract = Contract::find($invoice->contract_id))) app(\App\Modules\Commercial\Pricing\CustomerAccount::class)->accountReadyAfterPayment($contract);
        } else {
            // No account yet (a demo customer paying from the emailed link): the receipt goes to the billing address and,
            // once the first invoice is fully paid, the link to open their full account (owner: no account until payment)
            $contract = Contract::find($invoice->contract_id);
            $opens = $invoice->status === 'paid' && $invoice->kind === 'first';
            if ($contract?->billing_email) {
                app(CommercialNotifier::class)->customer('commercial.payment_received', [$contract->billing_email], $amount + ['pay_url' => $invoice->payUrl(), 'opens_account' => $opens]);
            }
            if ($opens && $contract) app(\App\Modules\Commercial\Pricing\CustomerAccount::class)->openAfterFirstPayment($contract);
        }

        if ($invoice->status !== 'paid') return;
        // AI paused for the overdue invoice continues (the gate decides again)
        if (! $invoice->bundle_option_id) {
            // The first invoice paid: the rest of the period's credits after the starter ones
            // (no account yet: the credits start when their account is linked)
            if ($invoice->kind === 'first' && ($contract = Contract::find($invoice->contract_id)) && $contract->organization_id) app(AllotmentService::class)->allotIncluded($contract);
            if ($invoice->organization_id) app(PausedWork::class)->resume((int) $invoice->organization_id);

            return;
        }
        $option = BundleOption::find($invoice->bundle_option_id);
        $contract = Contract::find($invoice->contract_id);
        if (! $option || ! $contract) return;
        $expires = $option->validity_days ? now()->addDays((int) $option->validity_days) : null;
        (new CreditLedger())->allot($contract, 'prepaid_bundle', Credits::of($option->credits), now(), $expires, "bundle:inv{$invoice->id}", [
            'price_minor' => (int) $invoice->total_minor, 'invoice_id' => $invoice->id, 'bundle_option_id' => $option->id,
        ]);
        app(CommercialNotifier::class)->customer('commercial.bundle_purchased', $admins, ['credits' => Credits::of($option->credits)->display(), 'expires' => $expires?->toDateString()]);
        app(PausedWork::class)->resume((int) $contract->organization_id);
    }
}
