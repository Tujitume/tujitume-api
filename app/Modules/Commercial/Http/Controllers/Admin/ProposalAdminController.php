<?php

namespace App\Modules\Commercial\Http\Controllers\Admin;

use App\Modules\Commercial\Documents\Pdf;
use App\Modules\Commercial\Documents\ProposalPdf;
use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Http\Controllers\Public\PublicProposalController;
use App\Modules\Commercial\Intake\CalculatorDefaults;
use App\Modules\Commercial\Models\Approval;
use App\Modules\Commercial\Models\Concession;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\Proposal;
use App\Modules\Commercial\Policy\RecordApprovals;
use App\Modules\Commercial\Pricing\PricingCalculator;
use App\Modules\Commercial\Pricing\ProposalBuilder;
use App\Modules\Commercial\Pricing\ProposalService;
use App\Modules\Commercial\Support\MoneyView;
use App\Modules\Commercial\Support\StaffAccess;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

/** Calculator, proposals (CRUD, approval workflow, send, PDF, manual acceptance, versions), approvals queue, concessions register. */
class ProposalAdminController extends Controller
{
    use Responds;

    /** With "auto": the values that still follow the recommendations are worked out again and sent back in "input". */
    public function calculate(Request $request, PricingCalculator $calculator, CalculatorDefaults $defaults)
    {
        $input = $this->input($request);
        if (! array_key_exists('auto', $input)) return $this->ok('Calculated (nothing saved).', $calculator->run($input));
        [$input, $out] = $defaults->recalculate($input, (array) $input['auto']);

        return $this->ok('Calculated (nothing saved).', $out + ['input' => $input]);
    }

    public function index(Request $request)
    {
        $q = Proposal::with('lead:id,org_name,reference')->when($request->query('status'), fn ($q, $s) => $q->whereIn('status', explode(',', $s)))
            ->when($request->integer('lead_id'), fn ($q, $id) => $q->where('lead_id', $id))->orderByDesc('id');

        return $this->ok('Proposals.', $this->paginated($q->paginate($this->perPage()), fn ($p) => $this->row($p)));
    }

    public function show(int $proposal)
    {
        $p = Proposal::with('lead', 'lines', 'bundleOptions', 'concessions', 'approvals')->findOrFail($proposal);

        return $this->ok('Proposal.', $this->row($p) + [
            'internal' => ['calculator_snapshot' => $p->calculator_snapshot, 'margin_snapshot' => $p->margin_snapshot, 'violations' => $p->violations,
                'bundle_options' => $p->bundleOptions, 'concessions' => $p->concessions, 'approvals' => $p->approvals],
            'lines' => $p->lines, 'content' => $p->content, 'credit_terms' => $p->credit_terms,
            'customer_preview' => app(ProposalBuilder::class)->sections($p), 'pilot' => ProposalBuilder::isPilot($p),
            'accepted_by' => $p->acceptance_meta['name'] ?? null,
            'contact' => ['name' => $p->lead?->contact_name, 'role' => $p->lead?->contact_role, 'email' => $p->lead?->contact_email],
            'contract' => Contract::where('proposal_id', $p->id)->latest('id')->first()?->only(['id', 'status']),
            'share_url' => $p->share_token ? ProposalService::shareUrl($p) : null,
            'versions' => Proposal::where('number', $p->number)->orderBy('version')->get(['id', 'version', 'status', 'created_at']),
        ]);
    }

    public function store(Request $request, ProposalService $proposals)
    {
        $request->validate(['lead_id' => 'required|integer|exists:commercial_leads,id']);
        $p = $proposals->createFromCalculator(Lead::findOrFail($request->integer('lead_id')), $this->input($request), (int) $request->user('admin')->id);

        return $this->ok('Proposal draft saved.', $this->row($p) + ['violations' => $p->violations], 201);
    }

    public function update(Request $request, int $proposal, ProposalService $proposals)
    {
        try {
            $p = $proposals->update(Proposal::findOrFail($proposal), $this->input($request), (int) $request->user('admin')->id);
        } catch (\DomainException $e) {
            return $this->domain($e);
        }

        return $this->ok($p->id === $proposal ? 'Proposal updated.' : 'A new version was created; the approved one is superseded.', $this->row($p) + ['violations' => $p->violations]);
    }

    public function submit(Request $request, int $proposal, ProposalService $proposals)
    {
        return $this->act(fn () => $proposals->submit(Proposal::findOrFail($proposal), (int) $request->user('admin')->id), 'Submitted for approval.');
    }

    public function approve(Request $request, int $proposal, ProposalService $proposals)
    {
        return $this->act(fn () => $proposals->approve(Proposal::findOrFail($proposal), (int) $request->user('admin')->id, $request->input('comment')), 'Proposal approved.');
    }

    /** One-admin mode: check, approve and email in one step (an invalid draft stays a draft and says what to fix). */
    public function approveAndSend(Request $request, int $proposal, ProposalService $proposals)
    {
        $request->validate(['email' => 'nullable|email']);

        return $this->act(fn () => $proposals->approveAndSend(Proposal::findOrFail($proposal), (int) $request->user('admin')->id, $request->input('email')), 'Proposal sent to the customer.',
            fn ($p) => ['share_url' => ProposalService::shareUrl($p)]);
    }

    public function reject(Request $request, int $proposal, ProposalService $proposals)
    {
        $request->validate(['comment' => 'required|string|max:2000']);

        return $this->act(fn () => $proposals->reject(Proposal::findOrFail($proposal), (int) $request->user('admin')->id, $request->input('comment')), 'Proposal rejected.');
    }

    public function requestChanges(Request $request, int $proposal, ProposalService $proposals)
    {
        $request->validate(['comment' => 'required|string|max:2000']);

        return $this->act(fn () => $proposals->reject(Proposal::findOrFail($proposal), (int) $request->user('admin')->id, $request->input('comment'), true), 'Changes requested.');
    }

    public function send(Request $request, int $proposal, ProposalService $proposals)
    {
        $request->validate(['email' => 'nullable|email']);

        return $this->act(fn () => $proposals->send(Proposal::findOrFail($proposal), (int) $request->user('admin')->id, $request->input('email')), 'Proposal sent.', fn ($p) => ['share_url' => ProposalService::shareUrl($p)]);
    }

    public function accept(Request $request, int $proposal, ProposalService $proposals)
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'title' => 'nullable|string|max:120', 'email' => 'nullable|email',
            'first_payment' => 'nullable|in:trial,pay_now']);

        return $this->act(fn () => $proposals->accept(Proposal::findOrFail($proposal), $data, $request->ip(), (int) $request->user('admin')->id), 'Acceptance recorded.');
    }

    public function pdf(int $proposal)
    {
        $p = Proposal::findOrFail($proposal);
        app(ProposalPdf::class)->store($p);

        return $this->ok('Proposal PDF.', ['url' => Pdf::signedUrl('proposal', $p->id)]);
    }

    public function preview(int $proposal)
    {
        return $this->ok('Customer view.', PublicProposalController::view(Proposal::with('lead', 'lines')->findOrFail($proposal)));
    }

    public function approvals(Request $request)
    {
        $q = Approval::query()->when(! $request->boolean('all'), fn ($q) => $q->whereNull('decision'))->orderByDesc('id');

        return $this->ok('Approvals.', $this->paginated($q->paginate($this->perPage()), fn ($a) => $a->toArray() + ['subject' => $this->subject($a)]));
    }

    public function decide(Request $request, int $approval, RecordApprovals $records)
    {
        $data = $request->validate(['decision' => 'required|in:approved,rejected', 'comment' => 'nullable|string|max:2000']);
        $a = Approval::findOrFail($approval);
        if ($a->subject_type === 'proposal') return $this->fail('use_proposal_endpoint', 'Decide proposals with the proposal approve/reject endpoints.', 422);
        if (! StaffAccess::has((int) $request->user('admin')->id, 'approve')) return $this->fail('forbidden', 'You need the approve permission.', 403);
        try {
            return $this->ok('Decision recorded.', $records->decide($a, (int) $request->user('admin')->id, $data['decision'] === 'approved', $data['comment'] ?? null));
        } catch (\DomainException $e) {
            return $this->domain($e);
        }
    }

    public function concessions(Request $request)
    {
        $q = Concession::query()->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('type'), fn ($q, $t) => $q->where('type', $t))->orderByDesc('id');

        return $this->ok('Concession register.', $this->paginated($q->paginate($this->perPage()), fn ($c) => $c->toArray()));
    }

    private function act(callable $fn, string $message, ?callable $extra = null)
    {
        try {
            $p = $fn();
        } catch (\DomainException $e) {
            return $this->domain($e);
        }

        return $this->ok($message, $this->row($p) + ($extra ? $extra($p) : []) + ['violations' => $p->violations]);
    }

    private function input(Request $request): array
    {
        $request->validate([
            'currency' => 'nullable|in:USD', 'billing_period' => 'nullable|in:monthly,quarterly,annual', 'policy_id' => 'nullable|integer|exists:commercial_policies,id',
            'implementation_fee_minor' => 'nullable|integer|min:0', 'implementation.hours' => 'nullable|array', 'implementation.hours.*.role' => 'required|string',
            'implementation.hours.*.hours' => ['required', 'regex:/^\d{1,6}(\.\d{1,2})?$/'],
            'subscription' => 'nullable|array', 'subscription.proposed_minor' => 'nullable|integer|min:0', 'subscription.pilot_minor' => 'nullable|integer|min:0',
            'subscription.discount_expiry_date' => 'nullable|date', 'subscription.included_credits' => ['nullable', 'regex:/^\d{1,12}(\.\d{1,4})?$/'],
            'bundles' => 'nullable|array', 'bundles.*.credits' => ['required', 'regex:/^\d{1,12}(\.\d{1,4})?$/'], 'bundles.*.factor' => ['nullable', 'regex:/^\d(\.\d{1,4})?$/'],
            'prepaid_factor' => ['nullable', 'regex:/^\d(\.\d{1,4})?$/'], 'payg_factor' => ['nullable', 'regex:/^\d(\.\d{1,4})?$/'],
            'control_mode' => 'nullable|in:hard_stop,admin_approval,capped_payg,auto_recharge', 'monthly_cap_minor' => 'nullable|integer|min:1',
            'custom_development' => 'nullable|array', 'integrations' => 'nullable|array', 'support_addons' => 'nullable|array', 'concessions' => 'nullable|array',
            'concessions.*.expires_at' => 'nullable|date', 'cost_components' => 'nullable|array', 'credit_terms' => 'nullable|array',
            'credit_terms.validity_days' => 'nullable|integer|min:1|max:3650', 'credit_terms.rollover' => 'nullable|boolean', 'credit_terms.usage_period' => 'nullable|in:monthly,quarterly,annual',
            'pilot_start' => 'nullable|date', 'pilot_end' => ['nullable', 'date', ...($request->filled('pilot_start') ? ['after:pilot_start'] : [])], 'valid_until' => 'nullable|date', 'review_after_days' => 'nullable|integer|min:60|max:90',
            'content' => 'nullable|array', 'commitment' => 'nullable|array', 'ai' => 'nullable|array', 'concession_reason' => 'nullable|string|max:1000',
            'auto' => 'nullable|array', 'auto.*' => Rule::in(CalculatorDefaults::AUTO),
            'subscription.support_hours_per_month' => 'nullable|array', 'subscription.support_hours_per_month.*.role' => 'required|string',
            'subscription.support_hours_per_month.*.hours' => ['required', 'regex:/^\d{1,6}(\.\d{1,2})?$/'],
            'subscription.drivers' => 'nullable|array', 'subscription.drivers.*' => ['nullable', 'regex:/^\d{1,12}(\.\d{1,4})?$/'],
            'subscription.platform_driver_totals.*' => ['nullable', 'regex:/^\d{1,12}(\.\d{1,4})?$/'],
            'cost_components.*' => ['nullable', 'regex:/^\d{1,12}(\.\d{1,6})?$/'],
            'ai.reference_costs_micros' => 'nullable|array', 'ai.reference_costs_micros.*' => 'nullable|integer|min:1|max:100000000',
            'ai.scenarios' => 'nullable|array','ai.scenarios.*' => 'nullable|array', 'ai.scenarios.*.*' => ['nullable', 'regex:/^\d{1,12}(\.\d{1,4})?$/'],
        ]);

        // JSON decimals (10.5) arrive as PHP floats; the money classes accept exact strings only
        $input = $request->except(['lead_id']);
        array_walk_recursive($input, function (&$v) {
            if (is_float($v)) $v = rtrim(rtrim(sprintf('%.6F', $v), '0'), '.');
        });

        return $input;
    }

    private function row(Proposal $p): array
    {
        return ['id' => $p->id, 'lead_id' => $p->lead_id, 'org_name' => $p->lead?->org_name, 'number' => $p->number, 'version' => $p->version,
            'status' => MoneyView::status('proposal', $p->status), 'currency' => $p->currency, 'valid_until' => $p->valid_until?->toDateString(),
            'prepared_by' => $p->prepared_by, 'approved_by' => $p->approved_by, 'sent_at' => $p->sent_at?->toIso8601String(), 'accepted_at' => $p->accepted_at?->toIso8601String(),
            'control_mode' => $p->control_mode, 'created_at' => $p->created_at?->toIso8601String()];
    }

    private function subject(Approval $a): ?array
    {
        $class = RecordApprovals::TYPES[$a->subject_type] ?? ($a->subject_type === 'proposal' ? Proposal::class : null);
        if (! $class) return ['type' => $a->subject_type, 'id' => $a->subject_id, 'payload' => $a->violations];
        $m = $class::find($a->subject_id);

        return $m ? ['type' => $a->subject_type, 'id' => $m->id, 'status' => $m->status, 'version' => $m->version ?? null, 'number' => $m->number ?? null] : null;
    }
}
