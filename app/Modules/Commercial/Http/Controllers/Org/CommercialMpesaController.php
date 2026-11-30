<?php

namespace App\Modules\Commercial\Http\Controllers\Org;

use App\Modules\Commercial\Billing\CommercialMpesaService;
use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Http\Resources\Customer\InvoiceResource;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Models\Payment;
use App\Modules\Commercial\Support\MoneyView;
use App\Service\Misc\ErrorLogService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

/**
 * Subscription / invoice payments by M-Pesa (LIPR STK) into Tujitume's LIPR wallet (requirement 13). A new
 * controller, separate from CheckoutMpesaController@initiate_payment, with its own signed callback URL.
 */
class CommercialMpesaController extends Controller
{
    use Responds;

    /** POST /api/v1/commercial/org/payments/mpesa/initiate */
    public function initiate_payment(Request $request)
    {
        $data = $request->validate(['invoice_id' => 'required|integer', 'phone' => ['required', 'string', 'regex:/^(\+?254|0)?7\d{8}$|^(\+?254|0)?1\d{8}$/']]);
        $invoice = Invoice::where('organization_id', (int) $request->attributes->get('commercial_organization_id'))->find($data['invoice_id']);
        if (! $invoice) return $this->fail('not_found', 'Invoice not found.', 404);
        if (Payment::where('invoice_id', $invoice->id)->where('method', 'mpesa')->where('status', 'pending')->where('created_at', '>', now()->subMinutes(2))->exists()) {
            return $this->fail('payment_in_progress', 'A payment for this invoice is already waiting for approval on a phone. Try again in two minutes.', 409);
        }
        try {
            $payment = app(CommercialMpesaService::class)->initiate($invoice, self::msisdn($data['phone']), $request->user());
        } catch (\DomainException $e) {
            return $this->domain($e, 409);
        }

        return $this->ok('Check your phone to approve the M-Pesa payment.', [
            'payment_id' => $payment->id, 'reference' => $payment->reference, 'status' => MoneyView::status('payment', $payment->status),
            'amount' => MoneyView::of((int) $payment->amount_minor, null, $payment->currency), 'amount_kes' => (string) $payment->amount_kes,
        ], 201);
    }

    /** GET /api/v1/commercial/org/payments/{id}/status */
    public function status(Request $request, int $payment)
    {
        $p = Payment::with('invoice')->where('organization_id', (int) $request->attributes->get('commercial_organization_id'))->find($payment);
        if (! $p) return $this->fail('not_found', 'Payment not found.', 404);

        return $this->ok('Payment status.', InvoiceResource::payment($p) + ['invoice' => $p->invoice ? InvoiceResource::shape($p->invoice->load('lines')) : null]);
    }

    /** POST /api/lipr-callback/commercial (signed; lipr.callback middleware) */
    public function callback(Request $request)
    {
        $payload = $request->all() ?: (json_decode($request->getContent(), true) ?? []);
        Log::info('Commercial LIPR callback', ['reference' => $payload['transaction']['reference'] ?? null, 'status' => $payload['transaction']['transactionStatus'] ?? null]);
        try {
            app(CommercialMpesaService::class)->callback($payload);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['area' => 'commercial.mpesa.callback']);

            return response()->json(['message' => 'Received.'], 200);
        }

        return response()->json(['message' => 'Received.'], 200);
    }

    public static function msisdn(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);
        if (str_starts_with($digits, '0')) $digits = '254'.substr($digits, 1);
        if (strlen($digits) === 9) $digits = '254'.$digits;

        return $digits;
    }
}
