<?php

namespace App\Modules\Commercial\Http\Resources\Customer;

use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Models\Payment;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Support\MoneyView;

/** Customer whitelist for invoices and payments. Never toArray() of the model. */
class InvoiceResource
{
    public static function shape(Invoice $i, bool $withLines = true): array
    {
        $rate = $i->fx_rate_snapshot !== null ? (string) $i->fx_rate_snapshot : null;
        $m = fn (int $minor) => MoneyView::of($minor, $rate, $i->currency);
        $out = [
            'id' => $i->id, 'number' => $i->number, 'status' => MoneyView::status('invoice', $i->status), 'kind' => $i->kind,
            'issue_date' => $i->issue_date?->toDateString(), 'due_date' => $i->due_date?->toDateString(),
            'period_start' => $i->period_start?->toDateString(), 'period_end' => $i->period_end?->toDateString(), 'currency' => $i->currency,
            'subtotal' => $m((int) $i->subtotal_minor), 'tax' => $m((int) $i->tax_minor), 'total' => $m((int) $i->total_minor),
            'amount_paid' => $m((int) $i->amount_paid_minor), 'balance_due' => $m($i->balanceDueMinor()),
            'fx' => MoneyView::fx($rate, $i->issue_date), 'can_pay' => $i->isPayable(), 'paid_at' => $i->paid_at?->toIso8601String(),
        ];
        if ($withLines) {
            $out['lines'] = $i->lines->map(fn ($l) => [
                'kind' => $l->kind, 'description' => $l->description, 'quantity' => Dec::trim((string) $l->quantity),
                'unit_price' => $m((int) $l->unit_price_minor), 'amount' => $m((int) $l->amount_minor),
            ])->values()->all();
        }

        return $out;
    }

    public static function payment(Payment $p): array
    {
        return [
            'id' => $p->id, 'invoice_id' => $p->invoice_id, 'invoice_number' => $p->relationLoaded('invoice') ? $p->invoice?->number : null,
            'status' => MoneyView::status('payment', $p->status), 'method' => MoneyView::option($p->method, ['mpesa' => 'M-Pesa', 'bank' => 'Bank transfer', 'manual' => 'Manual', 'stripe' => 'Card']),
            'amount' => MoneyView::of((int) $p->amount_minor, null, $p->currency), 'amount_kes' => $p->amount_kes !== null ? (string) $p->amount_kes : null,
            'reference' => $p->reference, 'received_at' => $p->received_at?->toIso8601String(), 'failure_reason' => $p->status === 'failed' ? $p->failure_reason : null,
            'created_at' => $p->created_at?->toIso8601String(),
        ];
    }
}
