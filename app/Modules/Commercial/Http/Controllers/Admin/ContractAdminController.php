<?php

namespace App\Modules\Commercial\Http\Controllers\Admin;

use App\Modules\Commercial\Billing\InvoiceBuilder;
use App\Modules\Commercial\Credits\CreditLedger;
use App\Modules\Commercial\Credits\ThresholdAlerts;
use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\LedgerEntry;
use App\Modules\Commercial\Models\PilotReview;
use App\Modules\Commercial\Models\Proposal;
use App\Modules\Commercial\Policy\RecordApprovals;
use App\Modules\Commercial\Pricing\ContractService;
use App\Modules\Commercial\Pricing\CustomerAccount;
use App\Modules\Commercial\Pricing\RenewalAdvisor;
use App\Modules\Commercial\Support\Audit;
use App\Modules\Commercial\Support\MoneyView;
use App\Modules\Commercial\Support\StaffAccess;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Contracts (create from proposal, launch checklist, controls, suspend/resume/end), pilot review, renewal draft, credits (ledger, adjustments, reconcile). */
class ContractAdminController extends Controller
{
    use Responds;

    public function index(Request $request)
    {
        $q = Contract::with('organization:id,name')->when($request->query('status'), fn ($q, $s) => $q->whereIn('status', explode(',', $s)))->orderByDesc('id');
        $page = $q->paginate($this->perPage());
        $customers = Lead::whereIn('id', collect($page->items())->pluck('lead_id')->filter())->pluck('org_name', 'id');

        return $this->ok('Contracts.', $this->paginated($page, fn ($c) => $this->row($c) + ['customer_name' => $customers[$c->lead_id] ?? null]));
    }

    public function show(int $contract, ContractService $contracts)
    {
        $c = Contract::with('organization:id,name', 'bundleOptions', 'allotments')->findOrFail($contract);
        $lead = $c->lead_id ? Lead::find($c->lead_id) : null;
        // No credits before an organization is linked (every credit record belongs to one)
        $balance = $c->organization_id ? app(CreditLedger::class)->balance($c)
            : new \App\Modules\Commercial\Models\Balance(['contract_id' => $c->id, 'available' => '0', 'reserved' => '0', 'payg_credits' => '0']);

        return $this->ok('Contract.', $this->row($c) + [
            'detail' => $c->toArray(), 'checklist' => $contracts->checklist($c), 'balance' => $balance->toArray(),
            'usage' => $c->status === 'active' ? app(ThresholdAlerts::class)->usage($c) : null,
            'pilot_review' => PilotReview::where('contract_id', $c->id)->first(),
            'customer' => app(CustomerAccount::class)->summary($lead), 'customer_name' => $lead?->org_name,
            'first_invoice_minor' => $c->status === 'pending' ? app(InvoiceBuilder::class)->firstTotalMinor($c) : null,
        ]);
    }

    public function store(Request $request, ContractService $contracts)
    {
        $data = $request->validate(['proposal_id' => 'required|integer|exists:commercial_proposals,id', 'organization_id' => 'nullable|integer|exists:organizations,id',
            'start_date' => 'nullable|date', 'end_date' => 'nullable|date|after:start_date', 'billing_contact_user_id' => 'nullable|integer|exists:users,id', 'billing_email' => 'nullable|email']);
        try {
            $c = $contracts->createFromProposal(Proposal::with('lines', 'lead')->findOrFail($data['proposal_id']), $data, (int) $request->user('admin')->id);
        } catch (\DomainException $e) {
            return $this->domain($e);
        }

        return $this->ok('Contract created. Complete the launch checklist.', $this->row($c) + ['checklist' => $contracts->checklist($c)], 201);
    }

    public function update(Request $request, int $contract, ContractService $contracts)
    {
        $data = $request->validate(['billing_contact_user_id' => 'nullable|integer|exists:users,id', 'billing_email' => 'nullable|email', 'start_date' => 'nullable|date', 'end_date' => 'nullable|date',
            'review_due_at' => 'nullable|date', 'organization_id' => 'nullable|integer|exists:organizations,id', 'control_mode' => 'nullable|in:hard_stop,admin_approval,capped_payg,auto_recharge',
            'monthly_cap_minor' => 'nullable|integer|min:1', 'credit_terms' => 'nullable|array', 'credit_terms.validity_days' => 'nullable|integer|min:1|max:3650',
            'credit_terms.rollover' => 'nullable|boolean', 'credit_terms.usage_period' => 'nullable|in:monthly,quarterly,annual']);
        try {
            $c = $contracts->update(Contract::findOrFail($contract), $data);
        } catch (\DomainException $e) {
            return $this->domain($e, 422);
        }

        return $this->ok('Contract updated.', $this->row($c) + ['checklist' => $contracts->checklist($c)]);
    }

    public function launch(Request $request, int $contract, ContractService $contracts)
    {
        $data = $request->validate(['end_current' => ['sometimes', 'boolean']]);
        try {
            $c = $contracts->launch(Contract::findOrFail($contract), (int) $request->user('admin')->id, (bool) ($data['end_current'] ?? false));
        } catch (\DomainException $e) {
            return $this->domain($e, 422);
        }

        return $this->ok($c->startsWithTrial()
            ? 'Launched. The first invoice was sent. The customer has '.config('commercial.starter.share_pct').'% of their AI credits for '.config('commercial.starter.days').' days; paying the invoice gives the rest.'
            : 'Launched. The first invoice was sent. The customer chose to pay first: their AI credits are added when it is paid.', $this->row($c));
    }

    public function status(Request $request, int $contract, string $action, ContractService $contracts)
    {
        try {
            $c = $contracts->setStatus(Contract::findOrFail($contract), $action);
        } catch (\DomainException $e) {
            return $this->domain($e, 409);
        }

        return $this->ok('Contract '.$c->status.'.', $this->row($c));
    }

    public function pilotReview(int $contract, RenewalAdvisor $advisor)
    {
        return $this->ok('Pilot review report.', $advisor->report(Contract::findOrFail($contract)));
    }

    public function completeReview(Request $request, int $contract)
    {
        $data = $request->validate(['outcome_notes' => 'required|string|max:10000']);
        $review = PilotReview::firstOrCreate(['contract_id' => $contract], ['due_at' => now()->toDateString()]);
        $review->update(['status' => 'done', 'outcome_notes' => $data['outcome_notes'], 'completed_by' => $request->user('admin')->id, 'completed_at' => now(),
            'report' => app(RenewalAdvisor::class)->report(Contract::findOrFail($contract))]);
        Audit::record('pilot_review.completed', $review, null, ['outcome_notes' => $data['outcome_notes']]);

        return $this->ok('Pilot review completed.', $review);
    }

    public function renewalDraft(Request $request, int $contract, RenewalAdvisor $advisor)
    {
        $result = $advisor->draft(Contract::with('proposal', 'organization')->findOrFail($contract), (int) $request->user('admin')->id);

        return $this->ok(StaffAccess::single() ? 'The renewal is filled in from how it went. Check the price and send it.' : 'Renewal draft created (suggestions only; edit and submit for approval).', ['proposal_id' => $result['proposal']->id, 'suggestions' => $result['suggestions']], 201);
    }

    public function ledger(Request $request, int $contract)
    {
        $q = LedgerEntry::where('contract_id', $contract)->orderByDesc('id');

        return $this->ok('Ledger.', $this->paginated($q->paginate($this->perPage()), fn ($e) => $e->toArray()));
    }

    public function adjust(Request $request, int $contract, RecordApprovals $approvals)
    {
        $data = $request->validate(['source' => 'required|in:goodwill,adjustment', 'credits' => ['required', 'regex:/^-?\d{1,12}(\.\d{1,4})?$/'],
            'reason' => 'required|string|max:1000', 'expires_at' => 'nullable|date|after:today']);
        if ($data['source'] === 'goodwill' && str_starts_with($data['credits'], '-')) return $this->fail('validation_failed', 'Goodwill credits must be positive.', 422);
        if (! Contract::findOrFail($contract)->organization_id) return $this->domain(new \DomainException('organization_not_linked'), 422);

        return $this->ok(StaffAccess::single() ? 'Credits updated.' : 'Adjustment requested; another approver must approve it.', $approvals->requestAdjustment(Contract::findOrFail($contract), $data['source'], $data['credits'],
            $data['reason'], $data['expires_at'] ?? null, (int) $request->user('admin')->id), 201);
    }

    public function reconcile(CreditLedger $ledger)
    {
        $drift = $ledger->reconcile();

        return $this->ok($drift ? 'Drift detected.' : 'Ledger and balances agree.', ['drift' => $drift]);
    }

    private function row(Contract $c): array
    {
        return ['id' => $c->id, 'organization_id' => $c->organization_id, 'organization_name' => $c->organization?->name, 'proposal_id' => $c->proposal_id,
            'status' => MoneyView::status('contract', $c->status), 'plan_code' => $c->plan_code, 'start_date' => $c->start_date?->toDateString(),
            'end_date' => $c->end_date?->toDateString(), 'control_mode' => $c->control_mode, 'subscription_minor' => $c->subscription_minor,
            'pilot_subscription_minor' => $c->pilot_subscription_minor, 'discount_expiry_date' => $c->discount_expiry_date?->toDateString(),
            'review_due_at' => $c->review_due_at?->toDateString(), 'rate_card_version' => $c->rate_card_version, 'policy_version' => $c->policy_version];
    }
}
