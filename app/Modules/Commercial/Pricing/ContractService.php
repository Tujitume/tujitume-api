<?php

namespace App\Modules\Commercial\Pricing;

use App\Models\Organizations\Organization;
use App\Modules\Commercial\Billing\InvoiceBuilder;
use App\Modules\Commercial\Credits\AllotmentService;
use App\Modules\Commercial\Credits\PausedWork;
use App\Modules\Commercial\Models\BundleOption;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\PilotReview;
use App\Modules\Commercial\Models\Proposal;
use App\Modules\Commercial\Models\RateCard;
use App\Modules\Commercial\Policy\PricingPolicy;
use App\Modules\Commercial\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Contracts lock measurable scope. Launch requires the checklist (control selected — never unlimited; billing
 * contact; organization linked; rate card pinned; credit validity set) and creates: included-credit allotment, the
 * contract's bundle options, the first invoice (implementation fee + first subscription period) and the pilot
 * review task. The pilot price reverts to normal on the discount expiry date by itself; it is never extended
 * automatically (a new approved concession and contract change is required).
 */
class ContractService
{
    public const AVAILABLE_CONTROLS = ['hard_stop', 'admin_approval', 'capped_payg']; // auto_recharge hidden: no stored payment methods (Q-PAYRAILS)

    public function __construct(
        private AllotmentService $allotments = new AllotmentService(),
        private InvoiceBuilder $invoices = new InvoiceBuilder(),
        private LeadService $leads = new LeadService(),
    ) {
    }

    public function createFromProposal(Proposal $proposal, array $data, int $adminId): Contract
    {
        if ($proposal->status !== 'accepted') throw new \DomainException('proposal_not_accepted');
        if (Contract::where('proposal_id', $proposal->id)->exists()) throw new \DomainException('contract_exists');
        $lines = $proposal->lines;
        $sub = $lines->firstWhere('kind', 'subscription');
        $impl = $lines->firstWhere('kind', 'implementation_fee');
        $start = Carbon::parse($data['start_date'] ?? $proposal->pilot_start ?? now()->toDateString());
        $policy = PricingPolicy::forCalculator($proposal->policy_id);
        $card = $proposal->rate_card_id ? RateCard::find($proposal->rate_card_id) : RateCard::where('status', 'active')->orderByDesc('version')->first();

        return DB::transaction(function () use ($proposal, $data, $adminId, $sub, $impl, $start, $policy, $card) {
            $contract = Contract::create([
                'organization_id' => $data['organization_id'] ?? $proposal->organization_id, 'proposal_id' => $proposal->id, 'lead_id' => $proposal->lead_id,
                'plan_code' => 'custom', 'status' => 'pending', 'start_date' => $start->toDateString(),
                'end_date' => $data['end_date'] ?? $proposal->pilot_end?->toDateString(), 'pilot_end_date' => $proposal->pilot_end?->toDateString(),
                'billing_period' => $proposal->billing_period, 'subscription_minor' => (int) ($sub?->normal_price_minor ?? 0),
                'pilot_subscription_minor' => $sub?->pilot_price_minor, 'discount_expiry_date' => $sub?->pilot_price_minor !== null ? $proposal->discount_expiry_date?->toDateString() : null,
                'implementation_fee_minor' => (int) ($impl?->normal_price_minor ?? 0), 'currency' => $proposal->currency,
                'control_mode' => $proposal->control_mode, 'monthly_cap_minor' => $proposal->monthly_cap_minor,
                'credit_terms' => array_merge(['validity_days' => $policy->defaultCreditValidityDays()], $proposal->credit_terms ?? []),
                'commitment' => $proposal->commitment, 'policy_id' => $policy->id(), 'policy_version' => $policy->version(),
                'rate_card_id' => $card?->id, 'rate_card_version' => $card?->version,
                'factors_snapshot' => $proposal->calculator_snapshot['output']['factors'] ?? null,
                'billing_contact_user_id' => $data['billing_contact_user_id'] ?? null, 'billing_email' => $data['billing_email'] ?? $proposal->lead?->contact_email,
                'review_due_at' => $start->copy()->addDays((int) $proposal->review_after_days)->toDateString(),
                'signed_at' => $proposal->accepted_at, 'signed_meta' => $proposal->acceptance_meta,
            ]);
            foreach (BundleOption::where('proposal_id', $proposal->id)->get() as $b) {
                BundleOption::create(['contract_id' => $contract->id, 'name' => $b->name, 'credits' => $b->credits, 'price_minor' => $b->price_minor,
                    'currency' => $b->currency, 'factor' => $b->factor, 'validity_days' => $b->validity_days, 'active' => true]);
            }
            if ($contract->organization_id && ! $proposal->organization_id) $proposal->update(['organization_id' => $contract->organization_id]);
            Audit::record('contract.created', $contract, null, $contract->toArray());
            $this->leads->advance($proposal->lead, 'contracted');

            return $contract;
        });
    }

    /** @return array<int,array{key:string,label:string,ok:bool}> */
    public function checklist(Contract $contract): array
    {
        $terms = $contract->credit_terms ?? [];

        return [
            ['key' => 'control_selected', 'label' => 'Usage control selected (never unlimited)', 'ok' => in_array($contract->control_mode, self::AVAILABLE_CONTROLS, true)
                && ($contract->control_mode !== 'capped_payg' || (int) $contract->monthly_cap_minor > 0)],
            ['key' => 'billing_contact', 'label' => 'Billing contact set', 'ok' => (bool) ($contract->billing_contact_user_id || $contract->billing_email)],
            ['key' => 'organization_linked', 'label' => 'Organization linked', 'ok' => (bool) ($contract->organization_id && Organization::whereKey($contract->organization_id)->exists())],
            ['key' => 'rate_card_pinned', 'label' => 'Credit rate card version pinned', 'ok' => (bool) $contract->rate_card_id],
            ['key' => 'credit_terms', 'label' => 'Credit validity and rollover set', 'ok' => ! empty($terms['validity_days']) && array_key_exists('rollover', $terms)],
            ['key' => 'no_other_active_contract', 'label' => 'No other active contract for this organization', 'ok' => ! Contract::where('organization_id', $contract->organization_id)
                ->where('status', 'active')->where('id', '!=', $contract->id)->exists()],
        ];
    }

    public function launch(Contract $contract, int $adminId): Contract
    {
        if ($contract->status !== 'pending') throw new \DomainException('contract_not_pending');
        $missing = array_values(array_filter($this->checklist($contract), fn ($i) => ! $i['ok']));
        if ($missing) throw new ProposalBlocked('launch_checklist_incomplete', array_map(fn ($i) => ['code' => $i['key'], 'severity' => 'block', 'message' => $i['label']], $missing));

        DB::transaction(function () use ($contract, $adminId) {
            $months = InvoiceBuilder::PERIOD_MONTHS[$contract->billing_period] ?? 1;
            $contract->update(['status' => 'active', 'launched_at' => now(), 'launched_by' => $adminId,
                'next_invoice_date' => Carbon::parse($contract->start_date)->addMonthsNoOverflow($months)->toDateString()]);
            PilotReview::firstOrCreate(['contract_id' => $contract->id], ['due_at' => $contract->review_due_at ?? now()->addDays(60), 'status' => 'open']);
            Audit::record('contract.launched', $contract, ['status' => 'pending'], ['status' => 'active']);
        });
        $contract->refresh();
        $this->allotments->allotIncluded($contract, Carbon::parse($contract->start_date)->max(now()));
        $this->invoices->first($contract);
        if ($contract->lead_id && ($lead = \App\Modules\Commercial\Models\Lead::find($contract->lead_id))) $this->leads->advance($lead, 'launched');

        return $contract->fresh();
    }

    public function updateControls(Contract $contract, string $mode, ?int $capMinor, ?array $actor = null): Contract
    {
        if ($mode === 'auto_recharge') throw new \DomainException('auto_recharge_unavailable');
        if (! in_array($mode, self::AVAILABLE_CONTROLS, true)) throw new \DomainException('invalid_control');
        if ($mode === 'capped_payg' && (! $capMinor || $capMinor <= 0)) throw new \DomainException('cap_required');
        $before = $contract->only(['control_mode', 'monthly_cap_minor']);
        $contract->update(['control_mode' => $mode, 'monthly_cap_minor' => $mode === 'capped_payg' ? $capMinor : null]);
        Audit::record('contract.controls_changed', $contract, $before, $contract->only(['control_mode', 'monthly_cap_minor']), $actor);
        if ($contract->organization_id) app(PausedWork::class)->resume((int) $contract->organization_id);

        return $contract->fresh();
    }

    public function update(Contract $contract, array $data): Contract
    {
        $allowed = array_intersect_key($data, array_flip(['billing_contact_user_id', 'billing_email', 'end_date', 'review_due_at', 'organization_id', 'credit_terms']));
        if (isset($allowed['credit_terms'])) $allowed['credit_terms'] = array_merge($contract->credit_terms ?? [], $allowed['credit_terms']);
        $before = $contract->only(array_keys($allowed));
        $contract->update($allowed);
        Audit::record('contract.updated', $contract, $before, $contract->only(array_keys($allowed)));
        if (isset($data['control_mode'])) $this->updateControls($contract, $data['control_mode'], $data['monthly_cap_minor'] ?? null);

        return $contract->fresh();
    }

    public function setStatus(Contract $contract, string $status): Contract
    {
        $allowed = ['suspend' => ['active' => 'suspended'], 'resume' => ['suspended' => 'active'], 'end' => ['active' => 'ended', 'suspended' => 'ended', 'pending' => 'ended']];
        $to = $allowed[$status][$contract->status] ?? null;
        if (! $to) throw new \DomainException('invalid_transition');
        $before = $contract->status;
        $contract->update(['status' => $to]);
        Audit::record('contract.'.$status, $contract, ['status' => $before], ['status' => $to]);
        if ($to === 'active' && $contract->organization_id) app(PausedWork::class)->resume((int) $contract->organization_id);

        return $contract->fresh();
    }

    /** Daily: included credits for the current usage period (idempotent per period). */
    public function allotDueIncluded(): int
    {
        $n = 0;
        Contract::where('status', 'active')->each(function (Contract $c) use (&$n) {
            if ($this->allotments->allotIncluded($c)?->wasRecentlyCreated) $n++;
        });

        return $n;
    }
}
