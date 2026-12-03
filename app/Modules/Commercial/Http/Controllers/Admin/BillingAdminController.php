<?php

namespace App\Modules\Commercial\Http\Controllers\Admin;

use App\Models\Organizations\Organization;
use App\Modules\Commercial\Billing\InvoiceBuilder;
use App\Modules\Commercial\Billing\PaymentRecorder;
use App\Modules\Commercial\Documents\InvoicePdf;
use App\Modules\Commercial\Documents\Pdf;
use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Http\Resources\Customer\InvoiceResource;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\FxRate;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Models\Payment;
use App\Modules\Commercial\Money\Fx;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Finance: invoices (list, manual, issue, void, PDF), payments (record manually), FX rates. */
class BillingAdminController extends Controller
{
    use Responds;

    public function invoices(Request $request)
    {
        $q = Invoice::query()->when($request->query('status'), fn ($q, $s) => $q->whereIn('status', explode(',', $s)))
            ->when($request->integer('organization_id'), fn ($q, $id) => $q->where('organization_id', $id))
            ->when($request->integer('contract_id'), fn ($q, $id) => $q->where('contract_id', $id))->orderByDesc('id');
        $page = $q->paginate($this->perPage());
        $names = $this->names($page->items());

        return $this->ok('Invoices.', $this->paginated($page, fn ($i) => InvoiceResource::shape($i, false) + ['organization_id' => $i->organization_id, 'organization_name' => $names[$i->organization_id] ?? null, 'contract_id' => $i->contract_id]));
    }

    public function show(int $invoice)
    {
        $i = Invoice::with('lines', 'payments')->findOrFail($invoice);

        return $this->ok('Invoice.', InvoiceResource::shape($i) + ['payments' => $i->payments->map(fn ($p) => InvoiceResource::payment($p))->all(), 'contract_id' => $i->contract_id,
            'organization_id' => $i->organization_id, 'organization_name' => $this->names([$i])[$i->organization_id] ?? null]);
    }

    public function store(Request $request, InvoiceBuilder $builder)
    {
        $data = $request->validate(['contract_id' => 'required|integer|exists:commercial_contracts,id', 'issue' => 'nullable|boolean', 'lines' => 'required|array|min:1',
            'lines.*.description' => 'required|string|max:500', 'lines.*.kind' => 'nullable|string|max:30', 'lines.*.quantity' => ['nullable', 'regex:/^\d{1,8}(\.\d{1,4})?$/'],
            'lines.*.unit_price_minor' => 'required|integer']);
        $invoice = $builder->manual(Contract::findOrFail($data['contract_id']), $data['lines'], (int) $request->user('admin')->id, (bool) ($data['issue'] ?? false));

        return $this->ok('Invoice created.', InvoiceResource::shape($invoice->load('lines')), 201);
    }

    public function issue(int $invoice, InvoiceBuilder $builder)
    {
        return $this->ok('Invoice issued.', InvoiceResource::shape($builder->issue(Invoice::findOrFail($invoice))->load('lines')));
    }

    public function void(Request $request, int $invoice, InvoiceBuilder $builder)
    {
        $request->validate(['reason' => 'required|string|max:500']);
        try {
            return $this->ok('Invoice voided.', InvoiceResource::shape($builder->void(Invoice::findOrFail($invoice), $request->input('reason'))->load('lines')));
        } catch (\DomainException $e) {
            return $this->fail('invoice_paid', $e->getMessage(), 409);
        }
    }

    public function pdf(int $invoice)
    {
        $i = Invoice::findOrFail($invoice);
        app(InvoicePdf::class)->ensure($i);

        return $this->ok('Invoice PDF.', ['url' => Pdf::signedUrl('invoice', $i->id)]);
    }

    public function payments(Request $request)
    {
        $q = Payment::with('invoice:id,number')->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))->orderByDesc('id');
        $page = $q->paginate($this->perPage());
        $names = $this->names($page->items());

        return $this->ok('Payments.', $this->paginated($page, fn ($p) => InvoiceResource::payment($p) + ['organization_id' => $p->organization_id, 'organization_name' => $names[$p->organization_id] ?? null]));
    }

    public function recordPayment(Request $request, int $invoice, PaymentRecorder $recorder)
    {
        $data = $request->validate(['amount_minor' => 'required|integer|min:1', 'method' => 'required|in:bank,manual,mpesa', 'reference' => 'nullable|string|max:120|unique:commercial_payments,reference',
            'received_at' => 'nullable|date']);
        try {
            $p = $recorder->recordManual(Invoice::findOrFail($invoice), $data['amount_minor'], $data['method'], $data['reference'] ?? null, (int) $request->user('admin')->id, $data['received_at'] ?? null);
        } catch (\DomainException $e) {
            return $this->domain($e);
        }

        return $this->ok('Payment recorded.', InvoiceResource::payment($p), 201);
    }

    public function fx()
    {
        return $this->ok('FX rates.', FxRate::orderByDesc('effective_at')->limit(50)->get());
    }

    public function storeFx(Request $request, Fx $fx)
    {
        $data = $request->validate(['rate' => ['required', 'regex:/^\d{1,6}(\.\d{1,8})?$/']]);

        return $this->ok('Rate stored.', $fx->store($data['rate'], 'manual', (int) $request->user('admin')->id), 201);
    }

    /** @return array<int,string> organization names by id */
    private function names(array $rows): array
    {
        return Organization::whereIn('id', collect($rows)->pluck('organization_id')->filter()->unique())->pluck('name', 'id')->all();
    }
}
