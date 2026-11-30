<?php

namespace App\Modules\Commercial\Credits;

use App\Models\Auth\User;
use App\Modules\Commercial\Billing\InvoiceBuilder;
use App\Modules\Commercial\Models\BundleOption;
use App\Modules\Commercial\Models\ContinuationRequest;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Money;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use App\Modules\Commercial\Policy\PricingPolicy;
use App\Modules\Commercial\Support\Audit;
use App\Modules\Commercial\Support\OrgAccess;
use Illuminate\Support\Facades\DB;

/**
 * admin_approval control: when credits run out, ONE open continuation request exists per contract; the account
 * administrator approves a prepaid bundle (an issued invoice; credits arrive when it is paid) or a limited,
 * time-limited PAYG continuation (approved_up_to_minor), or declines. Work stays paused until then.
 */
class ContinuationService
{
    public function openFor(Contract $contract, string $reason = 'credits_exhausted'): ContinuationRequest
    {
        return DB::transaction(function () use ($contract, $reason) {
            Contract::whereKey($contract->id)->lockForUpdate()->first();
            $open = ContinuationRequest::where('contract_id', $contract->id)->where('status', 'open')->first();
            if ($open) return $open;
            $request = ContinuationRequest::create([
                'contract_id' => $contract->id, 'organization_id' => $contract->organization_id, 'status' => 'open', 'reason' => $reason,
                'requested_at' => now(), 'expires_at' => now()->addDays((int) config('commercial.continuation.request_ttl_days', 7)),
            ]);
            Audit::record('continuation.opened', $request, null, ['reason' => $reason], ['system', null]);
            DB::afterCommit(fn () => app(CommercialNotifier::class)->customer('commercial.continuation_requested', OrgAccess::accountAdmins((int) $contract->organization_id), ['request_id' => $request->id]));

            return $request;
        });
    }

    /** An approved PAYG continuation with headroom for $credits more (at the PAYG price). */
    public function activePayg(Contract $contract, ?Credits $credits = null): ?ContinuationRequest
    {
        $req = ContinuationRequest::where('contract_id', $contract->id)->where('status', 'approved')->where('type', 'payg_continuation')
            ->where('expires_at', '>', now())->orderByDesc('id')->first();
        if (! $req) return null;
        $price = (PricingPolicy::active() ?? PricingPolicy::forCalculator())->paygPricePerCredit();
        $used = Credits::of($req->payg_used_credits)->add($credits ?? Credits::zero());
        $spend = Money::ofDecimal(Dec::mul($used->value, $price));

        return $spend->minor <= (int) $req->approved_up_to_minor ? $req : null;
    }

    public function recordPaygUse(Contract $contract, Credits $credits): void
    {
        if (! $credits->isPositive()) return;
        $req = ContinuationRequest::where('contract_id', $contract->id)->where('status', 'approved')->where('type', 'payg_continuation')
            ->where('expires_at', '>', now())->orderByDesc('id')->lockForUpdate()->first();
        $req?->update(['payg_used_credits' => Credits::of($req->payg_used_credits)->add($credits)->value]);
    }

    /** @return array{request:ContinuationRequest, invoice:?Invoice} */
    public function approve(ContinuationRequest $request, User $by, string $type, ?int $bundleOptionId = null, ?int $approvedUpToMinor = null, ?int $validDays = null): array
    {
        return DB::transaction(function () use ($request, $by, $type, $bundleOptionId, $approvedUpToMinor, $validDays) {
            $r = ContinuationRequest::whereKey($request->id)->lockForUpdate()->first();
            if ($r->status !== 'open') throw new \DomainException('request_not_open');
            $contract = Contract::findOrFail($r->contract_id);
            $invoice = null;
            $before = $r->toArray();
            if ($type === 'bundle') {
                $option = BundleOption::where('contract_id', $contract->id)->where('active', true)->findOrFail($bundleOptionId);
                $invoice = app(InvoiceBuilder::class)->bundle($contract, $option, "continuation:{$r->id}", $r->id);
                $r->update(['type' => 'bundle', 'bundle_option_id' => $option->id, 'invoice_id' => $invoice->id, 'status' => 'approved', 'decided_by' => $by->id, 'decided_at' => now()]);
                $summary = 'A prepaid bundle of '.Credits::of($option->credits)->display().' credits was approved. AI resumes when invoice '.$invoice->number.' is paid.';
            } else {
                if (! $approvedUpToMinor || $approvedUpToMinor <= 0) throw new \DomainException('approved_up_to_required');
                $days = max(1, min(31, $validDays ?? (int) config('commercial.continuation.payg_default_days', 7)));
                $r->update(['type' => 'payg_continuation', 'approved_up_to_minor' => $approvedUpToMinor, 'status' => 'approved',
                    'decided_by' => $by->id, 'decided_at' => now(), 'expires_at' => now()->addDays($days)]);
                $summary = 'Pay-as-you-go continuation approved up to '.Money::minor($approvedUpToMinor)->format().' for '.$days.' days.';
            }
            Audit::record('continuation.approved', $r, $before, $r->fresh()->toArray());
            DB::afterCommit(function () use ($contract, $summary) {
                app(CommercialNotifier::class)->customer('commercial.continuation_decided', OrgAccess::accountAdmins((int) $contract->organization_id), ['decision' => 'approved', 'summary' => $summary]);
                app(\App\Modules\Commercial\Credits\PausedWork::class)->resume((int) $contract->organization_id);
            });

            return ['request' => $r->fresh(), 'invoice' => $invoice];
        });
    }

    public function decline(ContinuationRequest $request, User $by): ContinuationRequest
    {
        $r = ContinuationRequest::whereKey($request->id)->first();
        if ($r->status !== 'open') throw new \DomainException('request_not_open');
        $before = $r->toArray();
        $r->update(['status' => 'declined', 'decided_by' => $by->id, 'decided_at' => now()]);
        Audit::record('continuation.declined', $r, $before, $r->toArray());
        app(CommercialNotifier::class)->customer('commercial.continuation_decided', OrgAccess::accountAdmins((int) $r->organization_id), ['decision' => 'declined', 'summary' => 'The request was declined. AI actions stay paused until credits are added.']);

        return $r;
    }

    public function expireOld(): int
    {
        return ContinuationRequest::where('status', 'open')->where('expires_at', '<', now())->update(['status' => 'expired', 'updated_at' => now()]);
    }
}
