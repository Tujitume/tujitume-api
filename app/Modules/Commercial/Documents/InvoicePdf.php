<?php

namespace App\Modules\Commercial\Documents;

use App\Models\Organizations\Organization;
use App\Modules\Commercial\Http\Resources\Customer\InvoiceResource;
use App\Modules\Commercial\Models\Invoice;

/** Invoice PDF from the customer whitelist (InvoiceResource), USD with KES below. */
class InvoicePdf
{
    public function bytes(Invoice $invoice): string
    {
        $invoice->loadMissing('lines', 'payments');

        return Pdf::render('commercial.pdf.invoice', [
            'invoice' => InvoiceResource::shape($invoice), 'organization' => Organization::find($invoice->organization_id)?->name,
        ]);
    }

    public function ensure(Invoice $invoice): string
    {
        // A file made in an older look (without the current layout tag) is made again
        $current = $invoice->pdf_path && str_ends_with($invoice->pdf_path, '-l'.ProposalPdf::LAYOUT.'.pdf');
        if ($current && Pdf::disk()->exists($invoice->pdf_path) && $invoice->status !== 'paid') return $invoice->pdf_path;
        $path = Pdf::put('commercial/invoices/'.($invoice->number ?: 'draft-'.$invoice->id).'-'.$invoice->status.'-l'.ProposalPdf::LAYOUT.'.pdf', $this->bytes($invoice));
        $invoice->update(['pdf_path' => $path]);

        return $path;
    }
}
