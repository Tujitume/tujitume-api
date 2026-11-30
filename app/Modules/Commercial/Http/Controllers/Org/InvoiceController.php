<?php

namespace App\Modules\Commercial\Http\Controllers\Org;

use App\Modules\Commercial\Documents\InvoicePdf;
use App\Modules\Commercial\Documents\Pdf;
use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Http\Resources\Customer\InvoiceResource;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Invoices and payments of the caller's organization only. Drafts are never shown to customers. */
class InvoiceController extends Controller
{
    use Responds;

    public function index(Request $request)
    {
        $q = Invoice::where('organization_id', $this->org($request))->where('status', '!=', 'draft')
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))->orderByDesc('issue_date')->orderByDesc('id');

        return $this->ok('Invoices.', $this->paginated($q->paginate($this->perPage()), fn ($i) => InvoiceResource::shape($i, false)));
    }

    public function show(Request $request, int $invoice)
    {
        $i = $this->find($request, $invoice);

        return $i ? $this->ok('Invoice.', InvoiceResource::shape($i->load('lines'))) : $this->fail('not_found', 'Invoice not found.', 404);
    }

    public function pdf(Request $request, int $invoice)
    {
        $i = $this->find($request, $invoice);
        if (! $i) return $this->fail('not_found', 'Invoice not found.', 404);
        app(InvoicePdf::class)->ensure($i);

        return $this->ok('Invoice PDF.', ['url' => Pdf::signedUrl('invoice', $i->id)]);
    }

    public function payments(Request $request)
    {
        $q = Payment::with('invoice:id,number')->where('organization_id', $this->org($request))->orderByDesc('id');

        return $this->ok('Payments.', $this->paginated($q->paginate($this->perPage()), fn ($p) => InvoiceResource::payment($p)));
    }

    private function find(Request $request, int $id): ?Invoice
    {
        return Invoice::where('organization_id', $this->org($request))->where('status', '!=', 'draft')->find($id);
    }

    private function org(Request $request): int { return (int) $request->attributes->get('commercial_organization_id'); }
}
