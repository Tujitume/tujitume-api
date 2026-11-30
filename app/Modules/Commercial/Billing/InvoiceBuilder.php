<?php

namespace App\Modules\Commercial\Billing;

use App\Modules\Commercial\Credits\CreditLedger;
use App\Modules\Commercial\Models\Balance;
use App\Modules\Commercial\Models\BundleOption;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Models\ProposalLine;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Fx;
use App\Modules\Commercial\Money\Money;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use App\Modules\Commercial\Policy\PricingPolicy;
use App\Modules\Commercial\Support\Audit;
use App\Modules\Commercial\Support\MoneyView;
use App\Modules\Commercial\Support\OrgAccess;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Invoices: first (implementation + first subscription period + separately priced one-time lines), period
 * (subscription at the date-effective price + PAYG usage since the last invoice), bundle, manual.
 * Half-up rounding happens only here, once per invoice line. Tax lines are policy-driven (Q-TAX): none until finance
 * sets a rule — never hard-coded. Every issued invoice stores its FX snapshot.
 */
class InvoiceBuilder
{
    public const PERIOD_MONTHS = ['monthly' => 1, 'quarterly' => 3, 'annual' => 12];

    public function __construct(private Fx $fx = new Fx())
    {
    }

    public function first(Contract $contract): Invoice
    {
        return $this->idempotent("first:c{$contract->id}", function () use ($contract) {
            $start = Carbon::parse($contract->start_date);
            [$end, $sub] = $this->subscriptionFor($contract, $start);
            $lines = [];
            if ($contract->implementation_fee_minor > 0) {
                $lines[] = ['kind' => 'implementation_fee', 'description' => 'Implementation fee (one time)', 'quantity' => '1', 'unit_price_minor' => (int) $contract->implementation_fee_minor];
            }
            foreach ($this->oneTimeProposalLines($contract) as $l) $lines[] = $l;
            $lines[] = $sub;

            return $this->create($contract, 'first', $lines, $start, $end, "first:c{$contract->id}");
        });
    }

    /** Subscription for the period starting at $start, plus PAYG credits used and not yet invoiced. */
    public function period(Contract $contract, Carbon $start): Invoice
    {
        return $this->idempotent("period:c{$contract->id}:{$start->toDateString()}", function () use ($contract, $start) {
            [$end, $sub] = $this->subscriptionFor($contract, $start);
            $lines = [$sub];
            $payg = $this->takePayg($contract);
            if ($payg) $lines[] = $payg;

            return $this->create($contract, 'period', $lines, $start, $end, "period:c{$contract->id}:{$start->toDateString()}");
        });
    }

    public function bundle(Contract $contract, BundleOption $option, string $key, ?int $continuationId = null): Invoice
    {
        return $this->idempotent("bundle:{$key}", function () use ($contract, $option, $key, $continuationId) {
            $lines = [['kind' => 'prepaid_bundle', 'description' => 'Prepaid AI credits: '.$option->name.' ('.Credits::of($option->credits)->display().' credits'
                .($option->validity_days ? ', valid '.$option->validity_days.' days' : '').')', 'quantity' => '1', 'unit_price_minor' => (int) $option->price_minor]];

            return $this->create($contract, 'bundle', $lines, null, null, "bundle:{$key}", ['bundle_option_id' => $option->id, 'continuation_request_id' => $continuationId]);
        });
    }

    /** @param array<int,array{kind?:string,description:string,quantity?:string,unit_price_minor:int}> $lines */
    public function manual(Contract $contract, array $lines, ?int $adminId, bool $issue = true): Invoice
    {
        $invoice = $this->create($contract, 'manual', $lines, null, null, null, ['created_by' => $adminId], $issue);
        Audit::record('invoice.manual_created', $invoice, null, ['lines' => $lines]);

        return $invoice;
    }

    /** Draft → issued: number, FX snapshot, dates, notification. */
    public function issue(Invoice $invoice): Invoice
    {
        if ($invoice->status !== 'draft') return $invoice;

        DB::transaction(function () use ($invoice) {
            $rate = $this->fx->current();
            $invoice->update([
                'number' => InvoiceNumbering::next((string) config('commercial.invoices.number_prefix', 'INV')),
                'status' => 'issued', 'issue_date' => now()->toDateString(), 'due_date' => now()->addDays((int) config('commercial.invoices.due_days', 14))->toDateString(),
                'fx_rate_snapshot' => $rate?->rate, 'fx_rate_id' => $rate?->id,
            ]);
        });
        $invoice->refresh();
        Audit::record('invoice.issued', $invoice, null, ['number' => $invoice->number, 'total_minor' => $invoice->total_minor]);
        if ($invoice->organization_id) {
            $rate = $invoice->fx_rate_snapshot !== null ? (string) $invoice->fx_rate_snapshot : null;
            app(CommercialNotifier::class)->customer('commercial.invoice_issued', OrgAccess::accountAdmins((int) $invoice->organization_id), [
                'number' => $invoice->number, 'total' => Money::minor((int) $invoice->total_minor)->format(),
                'total_kes' => MoneyView::of((int) $invoice->total_minor, $rate)['kes_display'] ?? '—', 'due_date' => $invoice->due_date?->toDateString(),
            ]);
        }

        return $invoice;
    }

    public function void(Invoice $invoice, string $reason): Invoice
    {
        if ($invoice->status === 'paid') throw new \DomainException('A paid invoice cannot be voided.');
        $before = $invoice->toArray();
        $invoice->update(['status' => 'void', 'voided_at' => now(), 'void_reason' => $reason]);
        Audit::record('invoice.voided', $invoice, $before, $invoice->toArray());

        return $invoice;
    }

    public function markOverdue(): int
    {
        return Invoice::where('status', 'issued')->whereDate('due_date', '<', now()->toDateString())->update(['status' => 'overdue', 'updated_at' => now()]);
    }

    /** Contracts whose next period starts today or earlier get their period invoice; next_invoice_date advances. */
    public function runDue(): int
    {
        $n = 0;
        Contract::where('status', 'active')->whereNotNull('next_invoice_date')->whereDate('next_invoice_date', '<=', now()->toDateString())->each(function (Contract $c) use (&$n) {
            while ($c->next_invoice_date && $c->next_invoice_date->lte(now()) && (! $c->end_date || $c->next_invoice_date->lte($c->end_date))) {
                $start = Carbon::parse($c->next_invoice_date);
                $this->period($c, $start);
                $c->update(['next_invoice_date' => $start->copy()->addMonthsNoOverflow(self::PERIOD_MONTHS[$c->billing_period] ?? 1)->toDateString()]);
                $c->refresh();
                $n++;
            }
        });

        return $n;
    }

    // ── internals ─────────────────────────────────────────────────────────────────

    /** @return array{0:Carbon,1:array} period end and the subscription line (monthly price summed month by month) */
    private function subscriptionFor(Contract $contract, Carbon $start): array
    {
        $months = self::PERIOD_MONTHS[$contract->billing_period] ?? 1;
        $end = $start->copy()->addMonthsNoOverflow($months)->subDay();
        $total = 0;
        $discounted = false;
        for ($i = 0; $i < $months; $i++) {
            $monthStart = $start->copy()->addMonthsNoOverflow($i);
            $total += $contract->subscriptionMinorOn($monthStart);
            $discounted = $discounted || $contract->discountActiveOn($monthStart);
        }
        $label = 'Subscription '.$start->format('j M Y').' – '.$end->format('j M Y');
        if ($discounted) $label .= ' (pilot price until '.$contract->discount_expiry_date->format('j M Y').'; normal '.Money::minor((int) $contract->subscription_minor)->format().' per month)';

        return [$end, ['kind' => 'subscription', 'description' => $label, 'quantity' => '1', 'unit_price_minor' => $total]];
    }

    private function oneTimeProposalLines(Contract $contract): array
    {
        if (! $contract->proposal_id) return [];

        return ProposalLine::where('proposal_id', $contract->proposal_id)->whereIn('kind', ['custom_development', 'integration'])->where('is_recurring', false)->get()
            ->map(fn ($l) => ['kind' => $l->kind, 'description' => $l->description, 'quantity' => (string) $l->quantity, 'unit_price_minor' => (int) ($l->pilot_price_minor ?? $l->normal_price_minor)])
            ->all();
    }

    /** PAYG credits used since the last invoice → one line, rounded once (half-up). */
    private function takePayg(Contract $contract): ?array
    {
        return DB::transaction(function () use ($contract) {
            (new CreditLedger())->balance($contract);
            $b = Balance::where('contract_id', $contract->id)->lockForUpdate()->first();
            $credits = Credits::of($b->payg_uninvoiced_credits);
            if (! $credits->isPositive()) return null;
            $price = PricingPolicy::forContract($contract)->paygPricePerCredit();
            $b->update(['payg_uninvoiced_credits' => '0']);

            return ['kind' => 'payg_usage', 'description' => 'Pay-as-you-go AI usage: '.$credits->display().' credits at '.MoneyView::unit($price, null)['display'].' per credit',
                'quantity' => $credits->value, 'unit_price_minor' => null, 'amount_minor' => Money::ofDecimal(Dec::mul($credits->value, $price))->minor,
                'usage_summary' => ['credits' => $credits->value, 'price_per_credit' => Dec::fixed($price, 4)]];
        });
    }

    private function create(Contract $contract, string $kind, array $lines, ?Carbon $start, ?Carbon $end, ?string $key, array $extra = [], bool $issue = true): Invoice
    {
        $invoice = DB::transaction(function () use ($contract, $kind, $lines, $start, $end, $key, $extra) {
            $invoice = Invoice::create(array_merge([
                'organization_id' => $contract->organization_id, 'contract_id' => $contract->id, 'kind' => $kind, 'status' => 'draft',
                'currency' => $contract->currency ?: 'USD', 'period_start' => $start?->toDateString(), 'period_end' => $end?->toDateString(),
                'idempotency_key' => $key,
            ], $extra));
            $subtotal = 0;
            foreach ($lines as $l) {
                $qty = Dec::input($l['quantity'] ?? '1');
                $amount = $l['amount_minor'] ?? Dec::toInt(Dec::mul((int) $l['unit_price_minor'], $qty)); // half-up at line level only
                $invoice->lines()->create([
                    'kind' => $l['kind'] ?? 'other', 'description' => mb_substr((string) $l['description'], 0, 500), 'quantity' => $qty,
                    'unit_price_minor' => (int) ($l['unit_price_minor'] ?? $amount), 'amount_minor' => (int) $amount, 'usage_summary' => $l['usage_summary'] ?? null,
                ]);
                $subtotal += (int) $amount;
            }
            $tax = 0; // Q-TAX: policy-driven, legal/finance decision; no rule configured
            $invoice->update(['subtotal_minor' => $subtotal, 'tax_minor' => $tax, 'total_minor' => $subtotal + $tax]);

            return $invoice;
        });

        return $issue ? $this->issue($invoice->fresh()) : $invoice->fresh();
    }

    private function idempotent(string $key, callable $make): Invoice
    {
        return Invoice::where('idempotency_key', $key)->first() ?? $make();
    }
}
