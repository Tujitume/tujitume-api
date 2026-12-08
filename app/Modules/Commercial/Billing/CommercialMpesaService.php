<?php

namespace App\Modules\Commercial\Billing;

use App\Models\Auth\User;
use App\Models\Misc\Setting;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Models\Payment;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Fx;
use App\Service\LiprMpesa\LiprAuthService;
use App\Service\LiprMpesa\LiprCallback;
use App\Service\Misc\ErrorLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * M-Pesa (LIPR) STK push for commercial invoices into Tujitume's own LIPR wallet (settings.platform_lipr_wallet),
 * with a dedicated, signed result URL (/lipr-callback/commercial). Requirement 13: this is a new flow, separate from
 * CheckoutMpesaController@initiate_payment; it uses the same STK endpoint
 * config('services.lipr.base_path').'/partners/v1/payments/mobile-money/stk'.
 *
 * Amount: balance due (USD) × the invoice's FX snapshot, rounded UP to whole shillings. Fees are absorbed by
 * Tujitume (Q-MPESA): the customer pays exactly the invoice amount.
 * Idempotency: one pending STK per invoice at a time; a callback for a settled payment changes nothing; the amount
 * received must match before an invoice is marked paid.
 */
class CommercialMpesaService
{
    public function __construct(private PaymentRecorder $payments = new PaymentRecorder(), private Fx $fx = new Fx())
    {
    }

    public static function kesAmount(Invoice $invoice, ?string $rate): int
    {
        if ($rate === null) throw new \DomainException('fx_unavailable');

        // minor USD × rate / 100 → KES, ceil to whole shillings
        return Dec::ceilInt(Dec::div(Dec::mul($invoice->balanceDueMinor(), $rate), 100));
    }

    /** @return array{payment:Payment} */
    /** $user is null when paid from the emailed link (no account yet) */
    public function initiate(Invoice $invoice, string $phone, ?User $user = null): Payment
    {
        if (! $invoice->isPayable()) throw new \DomainException('invoice_not_payable');
        // A demo account has test money only: Tujitume invoices are never paid from one
        if (\App\Service\Demo\DemoMoney::active()) throw new \DomainException('mpesa_unavailable:Invoices cannot be paid from a demo account.');
        if (self::onSandbox() && ! config('commercial.mpesa.allow_sandbox')) {
            ErrorLogService::report(new \RuntimeException('Commercial M-Pesa refused: LIPR is the sandbox (no prompt on the phone). Set the live LIPR_* values in .env.'),
                ['area' => 'commercial.mpesa', 'invoice_id' => $invoice->id]);
            throw new \DomainException('mpesa_unavailable:M-Pesa is not set up for live payments yet. Please pay by bank transfer, or try again later.');
        }
        $rate = $invoice->fx_rate_snapshot !== null ? (string) $invoice->fx_rate_snapshot : $this->fx->current()?->rate;
        $kes = self::kesAmount($invoice, $rate !== null ? (string) $rate : null);
        $wallet = Setting::where('key', 'platform_lipr_wallet')->value('value');
        if (! $wallet) throw new \DomainException('mpesa_unavailable');

        $token = app(LiprAuthService::class)->authorize();
        if (! is_string($token) || $token === '') throw new \DomainException('mpesa_unavailable');

        $requestId = 'tjc-'.now()->format('YmdHis').'-'.$invoice->id.'-'.bin2hex(random_bytes(3));
        $payload = [
            'requestId' => $requestId,
            'resultUrl' => LiprCallback::url((string) config('commercial.mpesa.callback_path')),
            // A prompt that is not answered ends the payment here too (the shared timeout URL only logs it)
            'timeoutUrl' => LiprCallback::url((string) config('commercial.mpesa.callback_path')),
            'metadata' => ['listingId' => 'commercial-invoice-'.$invoice->id],
            'wallet' => $wallet,
            'narration' => 'Tujitume invoice '.$invoice->number,
            'recipients' => [['amount' => $kes, 'account' => $phone]],
        ];
        $url = config('services.lipr.base_path').'/partners/v1/payments/mobile-money/stk';
        try {
            $response = Http::timeout((int) config('commercial.mpesa.stk_timeout_seconds', 30))->acceptJson()->withToken($token)
                ->withHeaders(['Cache-Control' => 'no-cache'])->post($url, $payload);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['area' => 'commercial.mpesa', 'invoice_id' => $invoice->id]);
            throw new \DomainException('mpesa_unavailable');
        }
        $body = $response->json();
        if (! $response->successful() || ! is_array($body) || ($body['success'] ?? true) === false || (($body['data'][0]['success'] ?? true) === false)) {
            $reason = is_array($body) ? (string) ($body['data'][0]['message'] ?? $body['message'] ?? 'The M-Pesa request was refused.') : 'The M-Pesa request was refused.';
            throw new \DomainException('mpesa_unavailable:'.$reason);
        }
        $reference = self::findReference($body) ?? $requestId;

        return Payment::create([
            'invoice_id' => $invoice->id, 'organization_id' => $invoice->organization_id, 'amount_minor' => $invoice->balanceDueMinor(),
            'currency' => $invoice->currency, 'amount_kes' => $kes, 'method' => 'mpesa', 'reference' => $reference, 'phone' => $phone,
            'status' => 'pending', 'initiated_by_user_id' => $user?->id, 'meta' => ['request_id' => $requestId, 'fx_rate' => (string) $rate],
        ]);
    }

    /** The signed LIPR result callback. Returns the payment it settled (or null when unknown). */
    public function callback(array $payload): ?Payment
    {
        $t = $payload['transaction'] ?? [];
        $reference = $t['reference'] ?? null;
        $requestId = $payload['requestId'] ?? null;
        $status = strtolower((string) ($t['transactionStatus'] ?? ''));
        $amount = $t['amount'] ?? null;

        $payment = DB::transaction(function () use ($reference, $requestId) {
            $q = Payment::where('method', 'mpesa')->lockForUpdate();
            $p = $reference ? (clone $q)->where('reference', $reference)->first() : null;

            return $p ?? ($requestId ? Payment::where('method', 'mpesa')->where('meta->request_id', $requestId)->lockForUpdate()->first() : null);
        });
        if (! $payment || $payment->status !== 'pending') return $payment;

        $payment->update(['provider_transaction_id' => $t['id'] ?? null, 'meta' => array_merge($payment->meta ?? [], ['callback_status' => $status])]);
        if (in_array($status, ['successful', 'success', 'completed'], true)) {
            if ($amount !== null && is_numeric($amount) && Dec::cmp(Dec::input((string) $amount), (int) $payment->amount_kes) < 0) {
                return $this->payments->fail($payment, 'Amount received ('.$amount.' KES) is below the amount due ('.$payment->amount_kes.' KES).');
            }

            return $this->payments->succeed($payment, ['provider_amount_kes' => (string) $amount]);
        }
        // Not final yet (the customer may still enter the PIN): keep waiting for the result
        if ($status === '' || in_array($status, self::IN_PROGRESS, true)) return $payment;

        return $this->payments->fail($payment, match (true) {
            in_array($status, ['timeout', 'timedout', 'timed_out', 'expired'], true) => 'The M-Pesa prompt was not answered in time.',
            in_array($status, ['cancelled', 'canceled', 'rejected', 'declined'], true) => 'The payment was cancelled on the phone.',
            default => 'M-Pesa reported: '.($t['transactionStatus'] ?? 'failed'),
        });
    }

    public const IN_PROGRESS = ['pending', 'processing', 'queued', 'initiated', 'in_progress', 'inprogress', 'accepted', 'submitted'];

    /** The LIPR sandbox: accepts the request but sends no real prompt to the phone. */
    public static function onSandbox(): bool
    {
        return str_contains(strtolower((string) config('services.lipr.base_path')), 'sandbox');
    }

    private static function findReference(mixed $node): ?string
    {
        if (! is_array($node)) return null;
        foreach (['reference_id', 'referenceId', 'reference', 'transaction_id', 'transactionId'] as $k) {
            if (isset($node[$k]) && is_scalar($node[$k]) && (string) $node[$k] !== '') return (string) $node[$k];
        }
        foreach ($node as $child) if (is_array($child) && ($r = self::findReference($child))) return $r;

        return null;
    }
}
