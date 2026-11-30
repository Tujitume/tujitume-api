<?php

namespace App\Modules\Commercial\Http\Controllers\Org;

use App\Modules\Commercial\Billing\InvoiceBuilder;
use App\Modules\Commercial\Credits\ContinuationService;
use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Http\Resources\Customer\BillingResource;
use App\Modules\Commercial\Http\Resources\Customer\InvoiceResource;
use App\Modules\Commercial\Models\BundleOption;
use App\Modules\Commercial\Models\ContinuationRequest;
use App\Modules\Commercial\Money\Fx;
use App\Modules\Commercial\Policy\PricingPolicy;
use App\Modules\Commercial\Support\OrgAccess;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Bundles (prepaid credits) and continuation requests for the organization's contract. */
class BundleController extends Controller
{
    use Responds;

    public function index(Request $request)
    {
        $contract = OrgAccess::contractFor($this->org($request));
        if (! $contract) return $this->ok('Bundle options.', []);
        $rate = $this->rate();

        return $this->ok('Bundle options.', BundleOption::where('contract_id', $contract->id)->where('active', true)->orderBy('price_minor')->get()
            ->map(fn ($b) => BillingResource::bundle($b, $rate))->values()->all());
    }

    public function purchase(Request $request, int $bundleOption)
    {
        $contract = OrgAccess::contractFor($this->org($request));
        if (! $contract || $contract->status !== 'active') return $this->fail('no_contract', 'Your organization has no active contract.', 404);
        $option = BundleOption::where('contract_id', $contract->id)->where('active', true)->find($bundleOption);
        if (! $option) return $this->fail('not_found', 'Bundle option not found.', 404);
        $invoice = app(InvoiceBuilder::class)->bundle($contract, $option, 'purchase:'.$contract->id.':'.$option->id.':'.now()->format('YmdHis').':'.$request->user()->id);

        return $this->ok('Invoice issued. Pay it to add the credits.', ['invoice' => InvoiceResource::shape($invoice->load('lines'))], 201);
    }

    public function continuations(Request $request)
    {
        $contract = OrgAccess::contractFor($this->org($request));
        if (! $contract) return $this->ok('Continuation requests.', []);
        $rate = $this->rate();
        $bundles = BundleOption::where('contract_id', $contract->id)->where('active', true)->orderBy('price_minor')->get();
        $payg = PricingPolicy::forContract($contract)->paygPricePerCredit();

        return $this->ok('Continuation requests.', ContinuationRequest::where('contract_id', $contract->id)->orderByDesc('id')->limit(50)->get()
            ->map(fn ($r) => BillingResource::continuation($r, $bundles, $rate, $payg))->values()->all());
    }

    public function approve(Request $request, int $continuationRequest)
    {
        $data = $request->validate([
            'type' => 'required|in:bundle,payg_continuation', 'bundle_option_id' => 'required_if:type,bundle|nullable|integer',
            'approved_up_to_minor' => 'required_if:type,payg_continuation|nullable|integer|min:1|max:100000000000', 'valid_days' => 'nullable|integer|min:1|max:31',
        ]);
        $req = $this->request($request, $continuationRequest);
        if (! $req) return $this->fail('not_found', 'Request not found.', 404);
        try {
            $result = app(ContinuationService::class)->approve($req, $request->user(), $data['type'], $data['bundle_option_id'] ?? null, $data['approved_up_to_minor'] ?? null, $data['valid_days'] ?? null);
        } catch (\DomainException $e) {
            return $this->domain($e);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return $this->fail('not_found', 'Bundle option not found.', 404);
        }
        $rate = $this->rate();
        $contract = OrgAccess::contractFor($this->org($request));

        return $this->ok('Request approved.', [
            'request' => BillingResource::continuation($result['request'], BundleOption::where('contract_id', $contract->id)->where('active', true)->get(), $rate, PricingPolicy::forContract($contract)->paygPricePerCredit()),
            'invoice' => $result['invoice'] ? InvoiceResource::shape($result['invoice']->load('lines')) : null,
        ]);
    }

    public function decline(Request $request, int $continuationRequest)
    {
        $req = $this->request($request, $continuationRequest);
        if (! $req) return $this->fail('not_found', 'Request not found.', 404);
        try {
            $r = app(ContinuationService::class)->decline($req, $request->user());
        } catch (\DomainException $e) {
            return $this->domain($e);
        }
        $contract = OrgAccess::contractFor($this->org($request));

        return $this->ok('Request declined.', BillingResource::continuation($r, [], $this->rate(), PricingPolicy::forContract($contract)->paygPricePerCredit()));
    }

    private function request(Request $request, int $id): ?ContinuationRequest
    {
        return ContinuationRequest::where('organization_id', $this->org($request))->find($id);
    }

    private function org(Request $request): int { return (int) $request->attributes->get('commercial_organization_id'); }

    private function rate(): ?string
    {
        $r = app(Fx::class)->current();

        return $r ? (string) $r->rate : null;
    }
}
