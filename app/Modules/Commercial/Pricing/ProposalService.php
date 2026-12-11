<?php

namespace App\Modules\Commercial\Pricing;

use App\Models\Admin;
use App\Modules\Commercial\Billing\InvoiceNumbering;
use App\Modules\Commercial\Documents\ProposalPdf;
use App\Modules\Commercial\Intake\AutoScope;
use App\Modules\Commercial\Models\Approval;
use App\Modules\Commercial\Models\BundleOption;
use App\Modules\Commercial\Models\Concession;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\Proposal;
use App\Modules\Commercial\Models\RateCard;
use App\Modules\Commercial\Money\Fx;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use App\Modules\Commercial\Policy\PricingPolicy;
use App\Modules\Commercial\Support\Audit;
use App\Modules\Commercial\Support\StaffAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Proposal lifecycle: calculator → draft → submit (ViolationChecker) → approve / reject / request changes (four-eyes)
 * → send (email + shareable link + PDF) → accept (name, time, IP) → contract. Approved proposals are immutable:
 * editing one creates a new version and supersedes the old. Concessions are recorded with the proposal, approved
 * with it, time-limited, and immutable afterwards.
 * One-admin mode: the preparer approves and sends in one step, and an item that needs a concession records it by itself.
 */
class ProposalService
{
    public function __construct(
        private PricingCalculator $calculator = new PricingCalculator(),
        private ProposalBuilder $builder = new ProposalBuilder(),
        private LeadService $leads = new LeadService(),
    ) {
    }

    public function createFromCalculator(Lead $lead, array $input, int $adminId): Proposal
    {
        $input = $this->withConcessions($this->withScope($lead, $input));
        $out = $this->calculator->run($input);

        return DB::transaction(function () use ($lead, $input, $out, $adminId) {
            $proposal = Proposal::create($this->attributes($lead, $input, $out) + [
                'lead_id' => $lead->id, 'number' => InvoiceNumbering::next((string) config('commercial.proposals.number_prefix', 'PRP'), 4),
                'version' => 1, 'status' => 'draft', 'prepared_by' => $adminId,
            ]);
            $this->writeChildren($proposal, $input, $out, $adminId);
            Audit::record('proposal.created', $proposal, null, ['number' => $proposal->number, 'version' => 1]);
            $this->leads->advance($lead, 'proposal_draft');

            return $proposal->fresh(['lines']);
        });
    }

    /** Edit: in place while editable; otherwise a new version that supersedes this one. */
    public function update(Proposal $proposal, array $input, int $adminId): Proposal
    {
        if ($proposal->status === 'accepted') throw new \DomainException('proposal_accepted');
        if ($proposal->status === 'superseded' && Proposal::where('number', $proposal->number)->where('version', '>', $proposal->version)->exists()) throw new \DomainException('proposal_superseded');
        if ($proposal->status === 'pending_approval') {
            if (! StaffAccess::single()) throw new \DomainException('proposal_pending_approval');
            $proposal = $this->reject($proposal, $adminId, 'Taken back to change it.', true); // nobody else decides it any more
        }
        $lead = $proposal->lead;
        $input = $this->withConcessions($this->withScope($lead, $input));
        $out = $this->calculator->run($input);

        return DB::transaction(function () use ($proposal, $lead, $input, $out, $adminId) {
            if ($proposal->isEditable()) {
                $before = $proposal->only(['calculator_snapshot']);
                $proposal->update($this->attributes($lead, $input, $out) + ['status' => 'draft']);
                $proposal->lines()->delete();
                BundleOption::where('proposal_id', $proposal->id)->delete();
                Concession::where('subject_type', 'proposal')->where('subject_id', $proposal->id)->where('status', 'pending')->delete();
                $this->writeChildren($proposal, $input, $out, $adminId);
                Audit::record('proposal.updated', $proposal, $before, ['calculator_snapshot' => $proposal->calculator_snapshot]);

                return $proposal->fresh(['lines']);
            }
            $next = Proposal::create($this->attributes($lead, $input, $out) + [
                'lead_id' => $lead->id, 'organization_id' => $proposal->organization_id, 'number' => $proposal->number,
                'version' => (int) Proposal::where('number', $proposal->number)->max('version') + 1, 'previous_version_id' => $proposal->id,
                'status' => 'draft', 'prepared_by' => $adminId,
            ]);
            $this->writeChildren($next, $input, $out, $adminId);
            $proposal->update(['status' => 'superseded']);
            Audit::record('proposal.new_version', $next, ['superseded_id' => $proposal->id], ['version' => $next->version]);

            return $next->fresh(['lines']);
        });
    }

    public function submit(Proposal $proposal, int $adminId): Proposal
    {
        if (! $proposal->isEditable()) throw new \DomainException('proposal_not_editable');
        // Policy values may have changed since the draft was saved: what it needs is recorded again
        if (StaffAccess::single()) $proposal = $this->update($proposal, $proposal->calculator_snapshot['input'] ?? [], $adminId);
        $out = $this->calculator->run($proposal->calculator_snapshot['input'] ?? []);
        $blocking = ViolationChecker::blocking($out['violations']);
        $blocking = array_values(array_filter($blocking, fn ($v) => $v['code'] !== 'policy_values_missing')); // may be submitted; blocks approval
        if ($blocking) throw new ProposalBlocked('proposal_blocked', $blocking);
        if ($uncovered = ViolationChecker::uncovered($out['violations'])) throw new ProposalBlocked('concession_required', $uncovered);

        return DB::transaction(function () use ($proposal, $adminId, $out) {
            $proposal->update(['status' => 'pending_approval', 'violations' => $out['violations']]);
            Approval::create(['subject_type' => 'proposal', 'subject_id' => $proposal->id, 'requested_by' => $adminId, 'violations' => $out['violations']]);
            Audit::record('proposal.submitted', $proposal, null, ['violations' => count($out['violations'])]);
            $this->leads->advance($proposal->lead, 'pending_approval');
            if (! StaffAccess::single()) DB::afterCommit(fn () => app(CommercialNotifier::class)->internal('commercial.proposal_pending_approval', [
                'number' => $proposal->number, 'version' => $proposal->version, 'org_name' => $proposal->lead?->org_name,
                'violations' => count(array_filter($out['violations'], fn ($v) => $v['severity'] !== 'warn')),
            ]));

            return $proposal->fresh();
        });
    }

    public function approve(Proposal $proposal, int $approverId, ?string $comment = null): Proposal
    {
        if ($proposal->status !== 'pending_approval') throw new \DomainException('proposal_not_pending');
        if (! StaffAccess::single() && (int) $proposal->prepared_by === $approverId) throw new \DomainException('four_eyes');
        $out = $this->calculator->run($proposal->calculator_snapshot['input'] ?? []);
        $policy = PricingPolicy::forCalculator($out['policy']['id']);
        if ($policy->missing($proposal->currency)) {
            throw new ProposalBlocked('policy_values_missing', [['code' => 'policy_values_missing', 'severity' => 'block', 'message' => 'Fill in Pricing settings first: '.$policy->missingText($proposal->currency).'.']]);
        }
        if ($blocking = ViolationChecker::blocking($out['violations'])) throw new ProposalBlocked('proposal_blocked', $blocking);
        if ($uncovered = ViolationChecker::uncovered($out['violations'])) throw new ProposalBlocked('concession_required', $uncovered);

        return DB::transaction(function () use ($proposal, $approverId, $comment, $out) {
            Concession::where('subject_type', 'proposal')->where('subject_id', $proposal->id)->where('status', 'pending')
                ->update(['status' => 'approved', 'approved_by' => $approverId, 'approved_at' => now(), 'updated_at' => now()]);
            $this->decide($proposal, $approverId, 'approved', $comment, $out['violations']);
            $proposal->update(['status' => 'approved', 'approved_by' => $approverId, 'approved_at' => now(), 'violations' => $out['violations']]);
            Audit::record('proposal.approved', $proposal, ['status' => 'pending_approval'], ['status' => 'approved', 'comment' => $comment]);

            return $proposal->fresh();
        });
    }

    public function reject(Proposal $proposal, int $approverId, string $comment, bool $changesRequested = false): Proposal
    {
        if ($proposal->status !== 'pending_approval') throw new \DomainException('proposal_not_pending');
        if (! StaffAccess::single() && (int) $proposal->prepared_by === $approverId) throw new \DomainException('four_eyes');
        $status = $changesRequested ? 'changes_requested' : 'rejected';
        $this->decide($proposal, $approverId, $changesRequested ? 'changes_requested' : 'rejected', $comment, $proposal->violations);
        $proposal->update(['status' => $status]);
        Concession::where('subject_type', 'proposal')->where('subject_id', $proposal->id)->where('status', 'pending')
            ->update(['status' => $changesRequested ? 'pending' : 'rejected', 'updated_at' => now()]);
        Audit::record('proposal.'.$status, $proposal, ['status' => 'pending_approval'], ['status' => $status, 'comment' => $comment]);

        return $proposal->fresh();
    }

    /** One step in one-admin mode: check the guardrails, approve and email the proposal. All or nothing: a draft that is refused stays a draft. */
    public function approveAndSend(Proposal $proposal, int $adminId, ?string $email = null): Proposal
    {
        if (! StaffAccess::single()) throw new \DomainException('four_eyes');

        return DB::transaction(function () use ($proposal, $adminId, $email) {
            if ($proposal->isEditable()) $proposal = $this->submit($proposal, $adminId);
            if ($proposal->status === 'pending_approval') $proposal = $this->approve($proposal, $adminId);

            return $this->send($proposal, $adminId, $email);
        })->fresh();
    }

    public function send(Proposal $proposal, int $adminId, ?string $email = null): Proposal
    {
        if (! in_array($proposal->status, ['approved', 'sent'], true)) throw new \DomainException('proposal_not_approved');
        $rate = app(Fx::class)->current();
        $updates = ['status' => 'sent', 'sent_at' => now(), 'share_token' => $proposal->share_token ?: Str::random(48)];
        // The FX snapshot (KES display) is taken once, at the first send; the USD terms never change
        if ($proposal->fx_rate === null && $rate) $updates += ['fx_rate' => $rate->rate, 'fx_rate_id' => $rate->id];
        $to = $email ?: $proposal->lead?->contact_email;
        DB::transaction(function () use ($proposal, $updates, $to) {
            $proposal->update($updates);
            Audit::record('proposal.sent', $proposal, null, ['to' => $to]);
            $this->leads->advance($proposal->lead, 'proposal_sent');
            DB::afterCommit(fn () => $this->deliver($proposal->fresh(), $to));
        });

        return $proposal->fresh();
    }

    private function deliver(Proposal $proposal, ?string $to): void
    {
        try {
            app(ProposalPdf::class)->store($proposal);
        } catch (\Throwable $e) {
            \App\Service\Misc\ErrorLogService::report($e, ['area' => 'commercial.proposal_pdf', 'proposal_id' => $proposal->id]);
        }
        app(CommercialNotifier::class)->customer('commercial.proposal_ready', array_filter([$to]), [
            'number' => $proposal->number, 'valid_until' => $proposal->valid_until?->toDateString(), 'url' => self::shareUrl($proposal),
        ]);
    }

    /** Click-to-accept (link) or staff recording an acceptance received another way (Q-ACCEPT: both). */
    public function accept(Proposal $proposal, array $who, ?string $ip, ?int $staffId = null): Proposal
    {
        if ($proposal->status !== 'sent' || ($proposal->valid_until && $proposal->valid_until->lt(now()->startOfDay()))) {
            throw new \DomainException('proposal_not_acceptable');
        }
        $meta = ['name' => strip_tags($who['name']), 'title' => isset($who['title']) ? strip_tags($who['title']) : null, 'email' => $who['email'] ?? null,
            'ip' => $ip, 'user_agent' => mb_substr((string) request()?->userAgent(), 0, 255), 'at' => now()->toIso8601String(),
            'method' => $staffId ? 'staff_recorded' : 'link', 'recorded_by_admin_id' => $staffId,
            // trial: starter credits for a few days until the first invoice is paid; pay_now: no credits until it is paid
            'first_payment' => ($who['first_payment'] ?? null) === 'pay_now' ? 'pay_now' : 'trial'];
        // pdf_path cleared: the next download is made again, with the Accepted stamp
        $proposal->update(['status' => 'accepted', 'accepted_at' => now(), 'acceptance_meta' => $meta, 'pdf_path' => null]);
        Audit::record('proposal.accepted', $proposal, ['status' => 'sent'], ['acceptance' => $meta], $staffId ? ['admin', $staffId] : ['system', null]);
        $this->leads->advance($proposal->lead, 'accepted');
        // The customer's own account (opened now when they have none yet), then the contract linked to it
        $signUp = $proposal->lead ? app(CustomerAccount::class)->inviteOnAcceptance($proposal->lead) : '';
        $contract = config('commercial.contracts.auto_create') ? app(ContractService::class)->prepare($proposal->fresh(['lines', 'lead']), $staffId) : null;
        // A trial for a customer who already has their account starts now; its first invoice email is the customer's notice
        $started = $contract && ! $staffId ? app(ContractService::class)->startTrial($contract) : false;
        app(CommercialNotifier::class)->internal('commercial.proposal_accepted', ['sign_up' => $signUp, 'number' => $proposal->number, 'name' => $meta['name'],
            'org_name' => $proposal->lead?->org_name, 'id' => $proposal->id, 'contract_id' => $contract?->id, 'trial_started' => $started]);
        if (! $started) {
            app(CommercialNotifier::class)->customer('commercial.proposal_accepted_customer', array_filter([$meta['email'] ?? $proposal->lead?->contact_email]), [
                'number' => $proposal->number, 'trial' => $meta['first_payment'] === 'trial', 'days' => (int) config('commercial.starter.days', 7)]);
        }

        return $proposal->fresh();
    }

    public function expireOld(): int
    {
        return Proposal::where('status', 'sent')->whereDate('valid_until', '<', now()->toDateString())->get()
            ->each(fn ($p) => $p->update(['status' => 'expired']))->count();
    }

    public static function shareUrl(Proposal $p): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/proposal/'.$p->share_token;
    }

    // ── internals ───────────────────────────────────────────────────────────────

    /**
     * One-admin mode: an item that is only allowed with a recorded reason and end date gets both, so nothing else has to be
     * filled in. Staff can give their own reason ("concession_reason") or concession; the ones made here are made again on
     * every save.
     */
    private function withConcessions(array $input): array
    {
        if (! StaffAccess::single()) return $input;
        $end = $input['subscription']['discount_expiry_date'] ?? null;
        $expires = $end ?: now()->addMonthsNoOverflow((int) config('commercial.estimates.concession_months', 6))->toDateString();
        $reason = trim((string) ($input['concession_reason'] ?? '')) ?: 'Agreed by the admin who prepared this proposal.';
        $own = array_values(array_filter($input['concessions'] ?? [], fn ($c) => empty($c['auto'])));
        foreach ($own as &$c) {
            if (trim((string) ($c['reason'] ?? '')) === '') $c['reason'] = $reason;
            if (empty($c['expires_at'])) $c['expires_at'] = $expires;
        }
        unset($c);
        $input['concessions'] = $own;
        foreach (ViolationChecker::uncovered($this->calculator->run($input)['violations']) as $v) {
            $input['concessions'][] = ['violation_code' => $v['code'], 'type' => ViolationChecker::CONCESSION_TYPES[$v['code']] ?? 'other', 'reason' => $reason, 'expires_at' => $expires, 'auto' => true];
        }

        return $input;
    }

    private function withScope(Lead $lead, array $input): array
    {
        $scope = $lead->latestScope() ?? app(AutoScope::class)->refresh($lead);
        // (what the first contract delivered is not priced again in its renewal)
        if (! empty($input['content']['renewal_of_contract'])) $input['scope_custom_items'] = [];
        elseif ($scope && ! array_key_exists('scope_custom_items', $input)) $input['scope_custom_items'] = $scope->custom_development_items ?? [];
        if ($scope && empty($input['ai']['scenarios']) && ! empty($scope->volumes)) {
            foreach (['normal', 'high', 'exceptional'] as $s) {
                if (isset($scope->volumes[$s]['ai_actions'])) $input['ai']['scenarios'][$s] = $scope->volumes[$s]['ai_actions'];
            }
        }

        return $input;
    }

    /** Included credits, plus the credits per AI action for this customer when the admin set its own cost (the contract keeps them). */
    private static function creditTerms(array $input, array $out): array
    {
        $own = array_keys(array_filter($input['ai']['reference_costs_micros'] ?? []));
        $perUnit = collect($out['credits']['rate_lines'])->whereIn('action_type', $own)->where('is_billable', true)->whereNotNull('credits_per_unit')
            ->pluck('credits_per_unit', 'action_type')->all();
        $terms = array_merge(['included_credits_per_period' => $out['subscription']['included_credits']], array_diff_key($input['credit_terms'] ?? [], ['credits_per_unit' => 1]));

        return $perUnit ? $terms + ['credits_per_unit' => $perUnit] : $terms;
    }

    private function attributes(Lead $lead, array $input, array $out): array
    {
        $scope = $lead->latestScope();

        return [
            'currency' => $out['currency'], 'billing_period' => $input['billing_period'] ?? 'monthly',
            // A draft kept for a long time must not be sent already expired
            'valid_until' => ($input['valid_until'] ?? '') >= now()->toDateString() ? $input['valid_until'] : ProposalBuilder::validUntil(),
            'pilot_start' => $input['pilot_start'] ?? null, 'pilot_end' => $input['pilot_end'] ?? null,
            'discount_expiry_date' => $out['subscription']['pilot_minor'] !== null ? ($input['subscription']['discount_expiry_date'] ?? null) : null,
            'review_after_days' => (int) ($input['review_after_days'] ?? config('commercial.contracts.review_after_days.default', 60)),
            'control_mode' => $input['control_mode'] ?? null, 'monthly_cap_minor' => $input['monthly_cap_minor'] ?? null,
            'credit_terms' => self::creditTerms($input, $out),
            'commitment' => $input['commitment'] ?? null,
            'content' => array_merge(ProposalBuilder::contentFromScope($scope), $input['content'] ?? []),
            'calculator_snapshot' => ['input' => $input, 'output' => $out, 'at' => now()->toIso8601String()],
            'margin_snapshot' => ['implementation' => $out['implementation']['proposed_margin_pct'], 'subscription' => $out['subscription']['proposed_margin_pct'],
                'pilot_subscription' => $out['subscription']['pilot_margin_pct'], 'scenarios' => array_map(fn ($s) => $s['margin_pct'], $out['scenarios']),
                'factors' => $out['factors']],
            'violations' => $out['violations'], 'policy_id' => $out['policy']['id'],
            'rate_card_id' => RateCard::where('status', 'active')->orderByDesc('version')->value('id'),
        ];
    }

    private function writeChildren(Proposal $proposal, array $input, array $out, int $adminId): void
    {
        foreach ($this->builder->lines($input, $out) as $line) $proposal->lines()->create($line);
        foreach ($out['bundles'] as $b) {
            BundleOption::create(['proposal_id' => $proposal->id, 'name' => $b['name'], 'credits' => $b['credits'], 'price_minor' => $b['price_minor'],
                'currency' => $out['currency'], 'factor' => $b['factor'], 'validity_days' => $b['validity_days'], 'active' => true]);
        }
        foreach ($input['concessions'] ?? [] as $c) {
            $code = $c['violation_code'] ?? null;
            Concession::create([
                'subject_type' => 'proposal', 'subject_id' => $proposal->id, 'type' => $c['type'] ?? (ViolationChecker::CONCESSION_TYPES[$code] ?? 'other'),
                'violation_code' => $code, 'standard_value' => $c['standard_value'] ?? null, 'agreed_value' => $c['agreed_value'] ?? null,
                'reason' => (string) ($c['reason'] ?? ''), 'strategic_reason' => $c['strategic_reason'] ?? null, 'commitment' => $c['commitment'] ?? ($input['commitment'] ?? null),
                'status' => 'pending', 'requested_by' => $adminId, 'expires_at' => $c['expires_at'] ?? null,
            ]);
        }
    }

    private function decide(Proposal $proposal, int $by, string $decision, ?string $comment, ?array $violations): void
    {
        $approval = Approval::where('subject_type', 'proposal')->where('subject_id', $proposal->id)->whereNull('decision')->latest('id')->first()
            ?? Approval::create(['subject_type' => 'proposal', 'subject_id' => $proposal->id, 'requested_by' => $proposal->prepared_by]);
        $approval->update(['decided_by' => $by, 'decision' => $decision, 'comment' => $comment, 'violations' => $violations, 'decided_at' => now()]);
        $preparer = (int) $proposal->prepared_by !== $by ? Admin::find($proposal->prepared_by) : null;
        if ($preparer) {
            DB::afterCommit(fn () => app(CommercialNotifier::class)->customer('commercial.proposal_decided', [$preparer->email], ['number' => $proposal->number, 'decision' => str_replace('_', ' ', $decision), 'comment' => $comment, 'id' => $proposal->id]));
        }
    }
}
