<?php

namespace App\Modules\Commercial\Http\Controllers\Public;

use App\Modules\Commercial\Billing\CommercialMpesaService;
use App\Modules\Commercial\Documents\Pdf;
use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Http\Controllers\Org\CommercialMpesaController;
use App\Modules\Commercial\Http\Resources\Customer\InvoiceResource;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * An invoice paid from its emailed link, without signing in (`/invoice/:token`): a customer with no account yet (a demo
 * customer who accepted a proposal) pays the first invoice here, and the link to open their full account follows
 * (owner, 2026-12-08: no account until payment). Invoices of organizations with an account are paid in Billing.
 */
class PublicInvoiceController extends Controller
{
    use Responds;

    public function show(string $token)
    {
        $invoice = $this->find($token);
        if (! $invoice) return $this->fail('not_found', 'Invoice not found.', 404);

        return $this->ok('Invoice.', $this->view($invoice));
    }

    public function pay(Request $request, string $token)
    {
        $data = $request->validate(['phone' => ['required', 'string', 'regex:/^(\+?254|0)?7\d{8}$|^(\+?254|0)?1\d{8}$/']]);
        $invoice = $this->find($token);
        if (! $invoice) return $this->fail('not_found', 'Invoice not found.', 404);
        if (Payment::where('invoice_id', $invoice->id)->where('method', 'mpesa')->where('status', 'pending')->where('created_at', '>', now()->subMinutes(2))->exists()) {
            return $this->fail('payment_in_progress', 'A payment for this invoice is already waiting for approval on a phone. Try again in two minutes.', 409);
        }
        // Paid by whoever holds the link, never as the account signed in on this browser (a demo there would make it
        // look like test money)
        $request->headers->remove('Authorization');
        auth()->forgetGuards();
        try {
            $payment = app(CommercialMpesaService::class)->initiate($invoice, CommercialMpesaController::msisdn($data['phone']));
        } catch (\DomainException $e) {
            return $this->domain($e, 409);
        }

        return $this->ok('Check your phone to approve the M-Pesa payment.', ['payment' => InvoiceResource::payment($payment)] + $this->view($invoice->fresh()), 201);
    }

    /** POST invoices/{token}/account: the link to create the full account, once the first invoice is paid */
    public function account(string $token)
    {
        $invoice = $this->find($token);
        if (! $invoice) return $this->fail('not_found', 'Invoice not found.', 404);
        if ($invoice->status !== 'paid' || $invoice->kind !== 'first') return $this->fail('not_paid_yet', 'Your account can be created once this invoice is paid.', 409);
        $lead = $invoice->contract?->lead_id ? Lead::find($invoice->contract->lead_id) : null;
        $url = $lead ? app(\App\Modules\Commercial\Pricing\CustomerAccount::class)->accountLink($lead) : null;
        if (! $url) return $this->fail('account_exists', 'Your account is already created. Sign in to continue.', 409);

        return $this->ok('Create your account.', ['url' => $url]);
    }

    private function find(string $token): ?Invoice
    {
        if (strlen($token) < 32) return null;
        $invoice = Invoice::with('lines')->where('pay_token', $token)->first();

        // Only issued invoices (a draft or a void one is not shown)
        return $invoice && in_array($invoice->status, ['issued', 'overdue', 'paid'], true) ? $invoice : null;
    }

    private function view(Invoice $invoice): array
    {
        $contract = $invoice->contract;
        $lead = $contract?->lead_id ? Lead::find($contract->lead_id) : null;
        $last = Payment::where('invoice_id', $invoice->id)->orderByDesc('id')->first();

        return [
            'invoice' => InvoiceResource::shape($invoice),
            'organization_name' => $lead?->org_name,
            'billing_email' => $contract?->billing_email,
            // The first invoice opens the account: a demo customer's full account, or the dashboard of an account a request opened
            'opens_account' => $invoice->kind === 'first' && (! $invoice->organization_id || (bool) \App\Models\Organizations\Organization::whereKey($invoice->organization_id)->value('opened_by_request')),
            'has_dashboard_after' => (bool) $invoice->organization_id,
            'has_account' => (bool) $invoice->organization_id,
            // After payment: 'create' (no account yet: the page offers the sign-up link), 'ready' (made: sign in), or null
            'account' => $invoice->kind === 'first' && $invoice->status === 'paid' ? ($invoice->organization_id ? 'ready' : 'create') : null,
            'last_payment' => $last ? InvoiceResource::payment($last) : null,
            'pdf_url' => Pdf::signedUrl('invoice', $invoice->id),
        ];
    }
}
