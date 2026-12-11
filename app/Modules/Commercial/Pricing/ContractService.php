<?php

namespace App\Modules\Commercial\Pricing;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Commercial\Billing\InvoiceBuilder;
use App\Modules\Commercial\Credits\AllotmentService;
use App\Modules\Commercial\Credits\PausedWork;
use App\Modules\Commercial\Models\Allotment;
use App\Modules\Commercial\Models\Balance;
use App\Modules\Commercial\Models\BundleOption;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Models\Payment;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\PilotReview;
use App\Modules\Commercial\Models\Proposal;
use App\Modules\Commercial\Models\RateCard;
use App\Modules\Commercial\Policy\PricingPolicy;
use App\Modules\Commercial\Support\Audit;
use App\Service\Misc\ErrorLogService;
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

        $organizationId = $data['organization_id'] ?? $proposal->organization_id ?? app(CustomerAccount::class)->organizationFor($proposal->lead)?->id;

        return DB::transaction(function () use ($proposal, $data, $adminId, $sub, $impl, $start, $policy, $card, $organizationId) {
            $contract = Contract::create([
                'organization_id' => $organizationId, 'proposal_id' => $proposal->id, 'lead_id' => $proposal->lead_id,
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

    /**
     * The contract of an accepted proposal, prepared by itself with the accepted terms (staff only launch it). It starts on
     * the proposal's start date, or on the day of acceptance when that is later. Never breaks the acceptance.
     */
    public function prepare(Proposal $proposal, ?int $adminId = null): ?Contract
    {
        try {
            $start = Carbon::today();
            if ($proposal->pilot_start && $proposal->pilot_start->gt($start)) $start = $proposal->pilot_start->copy();

            return $this->createFromProposal($proposal, ['start_date' => $start->toDateString()], (int) $adminId);
        } catch (\DomainException $e) {
            return Contract::where('proposal_id', $proposal->id)->first();
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['area' => 'commercial.contract_prepare', 'proposal_id' => $proposal->id]);

            return null;
        }
    }

    /** Links the customer's organization once they have one. */
    public function autoLink(Contract $contract): Contract
    {
        if ($contract->organization_id || $contract->status !== 'pending') return $contract;
        $org = app(CustomerAccount::class)->organizationFor($contract->lead_id ? Lead::find($contract->lead_id) : null);

        return $org ? $this->update($contract, ['organization_id' => $org->id]) : $contract;
    }

    /** @return array<int,array{key:string,label:string,ok:bool}> */
    public function checklist(Contract $contract): array
    {
        $terms = $contract->credit_terms ?? [];
        // Launching links the customer's organization by itself
        $organizationId = $contract->organization_id ?: ($contract->status === 'pending' && $contract->lead_id ? app(CustomerAccount::class)->organizationFor(Lead::find($contract->lead_id))?->id : null);

        $running = $this->others($contract, $organizationId)->first(fn (Contract $c) => ! $c->end_date || $c->end_date->gte(Carbon::today()));

        return [
            ['key' => 'control_selected', 'label' => 'Choose what happens when AI credits run out (pay as you go needs a monthly cap)', 'ok' => in_array($contract->control_mode, self::AVAILABLE_CONTROLS, true)
                && ($contract->control_mode !== 'capped_payg' || (int) $contract->monthly_cap_minor > 0)],
            ['key' => 'billing_contact', 'label' => 'Add the email invoices go to', 'ok' => (bool) ($contract->billing_contact_user_id || $contract->billing_email)],
            $this->accountItem($contract, $organizationId),
            ['key' => 'rate_card_pinned', 'label' => 'Fill in and save Pricing settings (what AI credits cost)', 'ok' => $contract->rate_card_id || RateCard::where('status', 'active')->exists()],
            ['key' => 'credit_terms', 'label' => 'Set how long included credits stay valid', 'ok' => ! empty($terms['validity_days']) && array_key_exists('rollover', $terms)],
            ['key' => 'dates_valid', 'label' => 'The end date has to be after the start date', 'ok' => ! $contract->end_date || $contract->end_date->gt($contract->start_date)],
            ['key' => 'no_other_active_contract', 'label' => ! $running ? 'No other contract is running' : 'Their current contract runs '.($running->end_date ? 'until '.$running->end_date->format('j M Y').': launch after that day, or end it first' : 'without an end date: end it first'),
                'ok' => ! $running, 'contract_id' => $running?->id],
        ];
    }

    /**
     * The customer's account. A demo customer has none yet and needs none to launch: the launch emails the first invoice
     * with a pay link, and their full account opens once it is paid (owner, 2026-12-08: no account until payment).
     */
    private function accountItem(Contract $contract, ?int $organizationId): array
    {
        if ($organizationId && Organization::whereKey($organizationId)->exists()) return ['key' => 'organization_linked', 'label' => 'The customer has an account', 'ok' => true];
        $lead = $contract->lead_id ? Lead::find($contract->lead_id) : null;
        if ($lead && app(CustomerAccount::class)->demoOnly($lead)) {
            return ['key' => 'organization_linked', 'ok' => true, 'pay_first' => true,
                'label' => 'Demo customer: launching emails the first invoice to '.($contract->billing_email ?: 'the billing address').' with a pay link; their full account opens once it is paid and links here by itself'];
        }

        return ['key' => 'organization_linked', 'label' => 'The customer needs an account (linked by itself once they have one)', 'ok' => false];
    }

    /**
     * After sign-up (from the link sent when the first invoice was paid): the new organization takes over the customer's
     * contracts that have none yet, with their invoices and payments, and the credits start.
     */
    public function linkAfterSignUp(User $user): void
    {
        $org = $user->organization_id ? Organization::find($user->organization_id) : null;
        if (! $org || $org->is_trial) return;
        $email = strtolower((string) $user->email);
        $leads = Lead::whereRaw('LOWER(contact_email) = ?', [$email])->pluck('id');
        $contracts = Contract::whereIn('lead_id', $leads)->whereNull('organization_id')->whereIn('status', ['pending', 'active'])->get();
        foreach ($contracts as $contract) {
            DB::transaction(function () use ($contract, $org) {
                $contract->update(['organization_id' => $org->id]);
                Invoice::where('contract_id', $contract->id)->whereNull('organization_id')->update(['organization_id' => $org->id]);
                Payment::whereIn('invoice_id', Invoice::where('contract_id', $contract->id)->select('id'))->whereNull('organization_id')->update(['organization_id' => $org->id]);
                Balance::where('contract_id', $contract->id)->delete(); // opened again for the organization
                Audit::record('contract.linked_after_sign_up', $contract, ['organization_id' => null], ['organization_id' => $org->id], ['system', null]);
            });
            if ($contract->lead_id) Lead::whereKey($contract->lead_id)->whereNull('organization_id')->update(['organization_id' => $org->id]);
            if ($contract->fresh()->status === 'active') $this->allotments->allotIncluded($contract->fresh(), Carbon::parse($contract->start_date)->max(now()));
        }
    }

    /** Other active contracts: a running one blocks the launch, one whose end date has passed is ended by it. */
    private function others(Contract $contract, ?int $organizationId): \Illuminate\Support\Collection
    {
        return $organizationId ? Contract::where('organization_id', $organizationId)->where('status', 'active')->where('id', '!=', $contract->id)->orderByDesc('id')->get() : collect();
    }

    /** @param bool $endCurrent ends the contract the customer has now, instead of waiting for its end date */
    /**
     * The customer chose the 7-day trial and already works in their own Tujitume account: the trial starts at once, with
     * no staff step (owner, 2026-12-11: "you can start your payment after 7 days"). Gaps in the launch checklist get the
     * safe defaults (credits stop when used up, included credits do not roll over); staff and the customer's
     * administrator can change both later. Anything else still blocking (another running contract, no account, a
     * request-only account) leaves the contract for staff to launch. Never breaks the acceptance.
     */
    public function startTrial(Contract $contract): bool
    {
        if ($contract->status !== 'pending' || ! $contract->startsWithTrial()) return false;
        try {
            $contract = $this->autoLink($contract);
            $org = $contract->organization_id ? Organization::find($contract->organization_id) : null;
            if (! $org || $org->is_trial || \App\Modules\Commercial\Intake\RequestOnly::forOrganization((int) $org->id)) return false;
            $terms = $contract->credit_terms ?? [];
            $fill = [];
            if (! in_array($contract->control_mode, self::AVAILABLE_CONTROLS, true)) $fill['control_mode'] = 'hard_stop';
            if (! array_key_exists('rollover', $terms) || empty($terms['validity_days'])) {
                $fill['credit_terms'] = $terms + ['rollover' => false, 'validity_days' => $terms['validity_days'] ?? (PricingPolicy::forContract($contract)->defaultCreditValidityDays() ?: 365)];
            }
            $blocking = array_filter($this->checklist($contract->fill($fill)), fn ($i) => ! $i['ok'] && ! in_array($i['key'], ['control_selected', 'credit_terms'], true));
            $contract->refresh();
            if ($blocking) return false;
            if ($fill) $contract->update($fill);
            $this->launch($contract, null);

            return true;
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['area' => 'commercial.start_trial', 'contract_id' => $contract->id]);

            return false;
        }
    }

    public function launch(Contract $contract, ?int $adminId, bool $endCurrent = false): Contract
    {
        if ($contract->status !== 'pending') throw new \DomainException('contract_not_pending');
        $contract = $this->autoLink($contract);
        $missing = array_values(array_filter($this->checklist($contract), fn ($i) => ! $i['ok'] && ! ($endCurrent && $i['key'] === 'no_other_active_contract')));
        if ($missing) throw new ProposalBlocked('launch_checklist_incomplete', array_map(fn ($i) => ['code' => $i['key'], 'severity' => 'block', 'message' => $i['label']], $missing));

        DB::transaction(function () use ($contract, $adminId) {
            foreach ($this->others($contract, (int) $contract->organization_id) as $over) $this->setStatus($over, 'end');
            // A contract created before any rate card was active is pinned to the active one now
            if (! $contract->rate_card_id) {
                $card = RateCard::where('status', 'active')->orderByDesc('version')->firstOrFail();
                $contract->update(['rate_card_id' => $card->id, 'rate_card_version' => $card->version]);
            }
            $months = InvoiceBuilder::PERIOD_MONTHS[$contract->billing_period] ?? 1;
            $contract->update(['status' => 'active', 'launched_at' => now(), 'launched_by' => $adminId,
                'next_invoice_date' => Carbon::parse($contract->start_date)->addMonthsNoOverflow($months)->toDateString()]);
            PilotReview::firstOrCreate(['contract_id' => $contract->id], ['due_at' => $contract->review_due_at ?? now()->addDays(60), 'status' => 'open']);
            Audit::record('contract.launched', $contract, ['status' => 'pending'], ['status' => 'active']);
        });
        $contract->refresh();
        // The first invoice comes first: until it is paid only the starter credits are given
        $this->invoices->first($contract);
        // No account yet (a demo customer): the credits start when their full account is linked after payment
        if ($contract->organization_id) $this->allotments->allotIncluded($contract, Carbon::parse($contract->start_date)->max(now()));
        if ($contract->lead_id && ($lead = Lead::find($contract->lead_id))) $this->leads->advance($lead, 'launched');

        return $contract->fresh();
    }

    private function checkControls(string $mode, ?int $capMinor): void
    {
        if ($mode === 'auto_recharge') throw new \DomainException('auto_recharge_unavailable');
        if (! in_array($mode, self::AVAILABLE_CONTROLS, true)) throw new \DomainException('invalid_control');
        if ($mode === 'capped_payg' && (! $capMinor || $capMinor <= 0)) throw new \DomainException('cap_required');
    }

    public function updateControls(Contract $contract, string $mode, ?int $capMinor, ?array $actor = null): Contract
    {
        $this->checkControls($mode, $capMinor);
        $before = $contract->only(['control_mode', 'monthly_cap_minor']);
        $contract->update(['control_mode' => $mode, 'monthly_cap_minor' => $mode === 'capped_payg' ? $capMinor : null]);
        Audit::record('contract.controls_changed', $contract, $before, $contract->only(['control_mode', 'monthly_cap_minor']), $actor);
        if ($contract->organization_id) app(PausedWork::class)->resume((int) $contract->organization_id);

        return $contract->fresh();
    }

    public function update(Contract $contract, array $data): Contract
    {
        // Everything is checked before anything is saved
        if (isset($data['control_mode'])) $this->checkControls($data['control_mode'], $data['monthly_cap_minor'] ?? null);
        $allowed = array_intersect_key($data, array_flip(['billing_contact_user_id', 'billing_email', 'end_date', 'review_due_at', 'organization_id', 'credit_terms']));
        // The start can still move before the launch; the end (what the customer accepted) does not move with it
        if (! empty($data['start_date']) && $contract->status === 'pending') {
            $start = Carbon::parse($data['start_date']);
            $end = ! empty($allowed['end_date']) ? Carbon::parse($allowed['end_date']) : $contract->end_date;
            if ($end && $end->lte($start)) throw new \DomainException('end_before_start');
            $allowed['start_date'] = $start->toDateString();
            if (empty($allowed['review_due_at']) && $contract->review_due_at) $allowed['review_due_at'] = $start->copy()->addDays($contract->start_date->diffInDays($contract->review_due_at))->toDateString();
        }
        if (isset($allowed['credit_terms'])) $allowed['credit_terms'] = array_merge($contract->credit_terms ?? [], $allowed['credit_terms']);
        // Credits, invoices and usage belong to the organization from launch (or the first credits) on
        if (array_key_exists('organization_id', $allowed) && (int) $allowed['organization_id'] !== (int) $contract->organization_id
            && ($contract->status !== 'pending' || Allotment::where('contract_id', $contract->id)->exists())) {
            throw new \DomainException('organization_locked');
        }
        if (! empty($allowed['end_date'])) {
            $end = Carbon::parse($allowed['end_date']);
            if ($end->lte($allowed['start_date'] ?? $contract->start_date)) throw new \DomainException('end_before_start');
            // The pilot end follows the contract end while both are the same date
            if ($contract->pilot_end_date && $contract->end_date && $contract->pilot_end_date->isSameDay($contract->end_date)) $allowed['pilot_end_date'] = $end->toDateString();
        }
        $before = $contract->only(array_keys($allowed));
        $contract->update($allowed);
        // Viewing a pending contract opens its (empty) balance row: a changed organization replaces it
        if ($contract->wasChanged('organization_id')) Balance::where('contract_id', $contract->id)->delete();
        Audit::record('contract.updated', $contract, $before, $contract->only(array_keys($allowed)));
        // A corrected end date may open the current period's included credits (idempotent per period)
        if ($contract->status === 'active' && $contract->wasChanged('end_date')) $this->allotments->allotIncluded($contract, Carbon::parse($contract->start_date)->max(now()));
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
        // No period invoice follows: the pay-as-you-go that is left is invoiced now (else by the next invoices task)
        if ($to === 'ended') DB::afterCommit(function () use ($contract) {
            try {
                $this->invoices->usage($contract);
            } catch (\Throwable $e) {
                ErrorLogService::report($e, ['area' => 'commercial.final_invoice', 'contract_id' => $contract->id]);
            }
        });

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
