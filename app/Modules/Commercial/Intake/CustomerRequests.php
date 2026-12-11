<?php

namespace App\Modules\Commercial\Intake;

use App\Models\Auth\User;
use App\Service\Account\ActionAcknowledgement;
use App\Models\Organizations\Organization;
use App\Modules\Commercial\Billing\InvoiceNumbering;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\Proposal;
use App\Modules\Commercial\Pricing\LeadService;
use App\Modules\Commercial\Pricing\ProposalService;
use App\Modules\Commercial\Support\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The private "Start a Pilot" / "Request a Proposal" form of an organization: what it starts from, the saved draft, sending
 * it, and where the request stands. Sending it fills the scope for staff; it never sets or shows a price.
 *
 *   new | draft → submitted (may still be changed) → in_review → proposal_sent → accepted → active
 * A closed (lost) or running (active) request does not block a new one.
 */
class CustomerRequests
{
    public const TYPES = ['pilot', 'proposal'];

    private const OPEN = ['new', 'contacted', 'discovery', 'scoping', 'costing', 'proposal_draft', 'pending_approval'];

    public function __construct(
        private LeadService $leads = new LeadService(),
        private RequestPrefill $prefill = new RequestPrefill(),
        private AutoScope $scopes = new AutoScope(),
    ) {
    }

    /** The organization's newest request of this kind. */
    public function current(string $type, User $user, int $orgId): ?Lead
    {
        return $this->query($user, $orgId)->where('source', RequestForm::SOURCES[$type])->latest('id')->first();
    }

    public function state(?Lead $lead): string
    {
        if (! $lead || $lead->status === 'lost') return 'new';
        $started = $lead->draft ? 'draft' : 'new';

        return match (true) {
            in_array($lead->status, ['launched', 'pilot_review', 'renewal'], true) => 'active',
            in_array($lead->status, ['accepted', 'contracted'], true) => 'accepted',
            $lead->status === 'proposal_sent' => 'proposal_sent',
            ! $lead->form_submitted_at => $started,
            in_array($lead->status, ['proposal_draft', 'pending_approval'], true) => 'in_review',
            default => 'submitted',
        };
    }

    public function show(string $type, User $user, int $orgId): array
    {
        $lead = $this->current($type, $user, $orgId);

        return $this->row($type, $lead) + [
            'schema' => RequestForm::schema($type),
            'answers' => $this->answers($type, $user, $orgId, $lead) ?: (object) [],
            'step' => $lead && $this->editable($lead) ? (int) ($lead->draft['step'] ?? 0) : 0,
            'organization' => Organization::whereKey($orgId)->value('name'),
        ];
    }

    /** Both kinds, for Billing & AI usage and the dashboard banner. */
    public function summary(User $user, int $orgId): array
    {
        return array_map(fn (string $type) => $this->row($type, $this->current($type, $user, $orgId)), self::TYPES);
    }

    /** The one request the dashboard should point to (null: none open). */
    public function banner(User $user, int $orgId): ?array
    {
        $order = ['proposal_sent', 'draft', 'new', 'submitted', 'in_review', 'accepted'];
        $rows = collect($this->summary($user, $orgId))->filter(fn ($r) => $r['reference'] !== null && in_array($r['state'], $order, true));

        return $rows->sortBy(fn ($r) => array_search($r['state'], $order, true))->first();
    }

    public function saveDraft(string $type, User $user, int $orgId, array $raw, int $step): Lead
    {
        return $this->locked($type, $orgId, function () use ($type, $user, $orgId, $raw, $step) {
            $lead = $this->writable($type, $user, $orgId);
            $lead->update(['draft' => ['answers' => RequestForm::clean($type, $raw), 'step' => max(0, min(20, $step))], 'draft_saved_at' => now()]);

            return $lead;
        });
    }

    public function clearDraft(string $type, User $user, int $orgId): void
    {
        $lead = $this->current($type, $user, $orgId);
        if ($lead && $this->editable($lead)) $lead->update(['draft' => null, 'draft_saved_at' => null]);
    }

    /** @param array $answers from RequestForm::validate */
    public function submit(string $type, User $user, int $orgId, array $answers, string $consentLocale = 'en'): Lead
    {
        return $this->locked($type, $orgId, function () use ($type, $user, $orgId, $answers, $consentLocale) {
            $lead = $this->writable($type, $user, $orgId);
            $updated = $lead->form_submitted_at !== null;
            DB::transaction(function () use ($lead, $type, $user, $answers, $updated, $consentLocale) {
                $before = $lead->only(['qualification', 'contact_email', 'org_name']);
                $lead->update($this->columns($answers) + [
                    'qualification' => ['form' => $type, 'version' => 2, 'answers' => $answers], 'draft' => null, 'draft_saved_at' => null,
                    'form_submitted_at' => now(), 'requested_by_user_id' => $user->id, 'consent_at' => $lead->consent_at ?? now(),
                ]);
                Audit::record($updated ? 'lead.form_updated' : 'lead.form_submitted', $lead, $before, $lead->only(['contact_email', 'org_name']), ['user', $user->id]);
                ActionAcknowledgement::record($user->id, 'enquiry_privacy_notice', $consentLocale === 'sw' ? ActionAcknowledgement::ENQUIRY_NOTICE_SW : ActionAcknowledgement::ENQUIRY_NOTICE, [
                    ['type' => 'privacy_policy', 'url' => 'https://tujitume.com/privacy-policy', 'version' => ActionAcknowledgement::TUJITUME_POLICY_VERSION],
                ], 'commercial_lead', $lead->id);
                $this->scopes->refresh($lead);
            });
            $this->updateOrganization($orgId, $answers);
            $this->leads->notifySubmitted($lead->fresh(), $updated);

            return $lead->fresh();
        });
    }

    // ── internals ───────────────────────────────────────────────────────────

    private function query(User $user, int $orgId)
    {
        // A trial organization is never linked to a request: its request hangs on the account
        return Lead::where(fn ($q) => $q->where('organization_id', $orgId)->orWhere(fn ($w) => $w->whereNull('organization_id')->where('account_user_id', $user->id)));
    }

    private function editable(Lead $lead): bool
    {
        return in_array($lead->status, self::OPEN, true) && in_array($this->state($lead), ['new', 'draft', 'submitted'], true);
    }

    /** The request to write to: the open one, or a new one when there is none (or the last one is closed or running). */
    private function writable(string $type, User $user, int $orgId): Lead
    {
        $lead = $this->current($type, $user, $orgId);
        if ($lead && $this->editable($lead)) return $lead;
        if ($lead && ! in_array($this->state($lead), ['new', 'active'], true)) throw new \DomainException('request_locked');

        $org = Organization::find($orgId);
        $lead = Lead::create([
            'reference' => InvoiceNumbering::next('LEAD'), 'source' => RequestForm::SOURCES[$type], 'org_name' => mb_substr((string) ($org?->display_name ?: $org?->name), 0, 190),
            'contact_name' => mb_substr(trim($user->first_name.' '.$user->last_name) ?: (string) $user->display_name, 0, 120), 'contact_email' => strtolower((string) $user->email),
            'status' => 'new', 'organization_id' => $org && ! $org->is_trial ? $org->id : null, 'account_user_id' => $user->id, 'consent_at' => now(),
        ]);
        Audit::record('lead.created', $lead, null, ['source' => $lead->source], ['user', $user->id]);

        return $lead;
    }

    private function answers(string $type, User $user, int $orgId, ?Lead $lead): array
    {
        $open = $lead && $lead->status !== 'lost' && $this->state($lead) !== 'active';
        if ($open && $lead->draft) return RequestForm::clean($type, (array) ($lead->draft['answers'] ?? []));
        if ($open && $lead->form_submitted_at) {
            $b = RequestBrief::of($lead);
            if ($b->type === $type) return RequestForm::clean($type, $b->answers);
        }
        $other = $this->query($user, $orgId)->whereNotNull('form_submitted_at')->when($open, fn ($q) => $q->where('id', '!=', $lead->id))->latest('form_submitted_at')->get()
            ->pipe(fn (Collection $all) => $all->firstWhere('source', RequestForm::SOURCES[$type]) ?? $all->first());

        $website = $this->query($user, $orgId)->whereNotNull('demo_request_id')->latest('id')->first();

        return $this->prefill->for($type, $user, Organization::find($orgId), $open ? $lead : null, $other, $website);
    }

    private function row(string $type, ?Lead $lead): array
    {
        $state = $this->state($lead);
        $closed = $lead?->status === 'lost';
        $proposal = $lead && ! $closed && in_array($state, ['proposal_sent', 'accepted', 'active'], true)
            ? Proposal::where('lead_id', $lead->id)->whereNotNull('share_token')->whereIn('status', ['sent', 'accepted', 'expired'])->latest('id')->first() : null;

        return [
            'type' => $type, 'state' => $state, 'reference' => $closed ? null : $lead?->reference,
            'can_edit' => $state === 'new' || $state === 'draft' || ($state === 'submitted' && $lead && $this->editable($lead)),
            'can_start_new' => $state === 'active',
            'submitted_at' => $closed ? null : $lead?->form_submitted_at?->toIso8601String(),
            'draft_saved_at' => $closed ? null : $lead?->draft_saved_at?->toIso8601String(),
            'first_invoice' => $lead && ! $closed && $state === 'active' ? $this->firstInvoice($lead) : null,
            // Their plan in their own account: trial days left, or the days the paid period still runs
            'plan' => $lead && ! $closed && $state === 'active' ? $this->plan($lead) : null,
            'proposal' => $proposal ? ['number' => $proposal->number, 'url' => ProposalService::shareUrl($proposal), 'valid_until' => $proposal->valid_until?->toDateString(), 'status' => $proposal->status] : null,
        ];
    }

    /**
     * A customer with no account yet (a demo customer) pays the first invoice from its link before their full account
     * opens: the request page shows it until then (owner, 2026-12-08). Null once they have an account.
     */
    private function firstInvoice(Lead $lead): ?array
    {
        $invoice = \App\Modules\Commercial\Models\Invoice::where('kind', 'first')->whereIn('status', ['issued', 'overdue', 'paid'])
            ->where(fn ($q) => $q->whereNull('organization_id')->orWhereIn('organization_id', \App\Models\Organizations\Organization::where('opened_by_request', true)->select('id')))
            ->whereIn('contract_id', \App\Modules\Commercial\Models\Contract::where('lead_id', $lead->id)->select('id'))->latest('id')->first();
        if (! $invoice) return null;
        $rate = $invoice->fx_rate_snapshot !== null ? (string) $invoice->fx_rate_snapshot : null;

        return ['number' => $invoice->number, 'paid' => $invoice->status === 'paid', 'due_date' => $invoice->due_date?->toDateString(),
            'opens' => $invoice->organization_id ? 'dashboard' : 'account',
            'total' => \App\Modules\Commercial\Support\MoneyView::of((int) $invoice->total_minor, $rate, $invoice->currency), 'url' => $invoice->payUrl()];
    }

    private function plan(Lead $lead): ?array
    {
        $contract = \App\Modules\Commercial\Models\Contract::where('lead_id', $lead->id)->whereNotNull('organization_id')
            ->whereIn('status', ['active', 'suspended'])->latest('id')->first();

        return $contract ? \App\Modules\Commercial\Billing\PlanStatus::of($contract) : null;
    }

    /** Columns staff search and reply by (their lengths are shorter than the form's). */
    private function columns(array $a): array
    {
        $cut = fn (string $id, int $max) => isset($a[$id]) ? mb_substr((string) $a[$id], 0, $max) : null;
        $columns = ['org_name' => $cut('org', 190), 'contact_name' => $cut('contact', 120), 'contact_email' => $cut('email', 190), 'country' => $cut('country', 80),
            'sector' => $cut('sector', 120), 'contact_phone' => $cut('phone', 40), 'contact_role' => $cut('role', 120)];

        return array_filter($columns, fn ($v) => $v !== null && $v !== '');
    }

    /** What an account opened by a request did not know yet about its organization. */
    private function updateOrganization(int $orgId, array $a): void
    {
        $org = Organization::find($orgId);
        if (! $org || $org->is_trial) return;
        $set = [];
        if ($org->organization_type === 'other' && isset($a['orgType'], RequestPrefill::TO_ORGANIZATION[$a['orgType']])) $set['organization_type'] = RequestPrefill::TO_ORGANIZATION[$a['orgType']];
        if (! $org->sector && ! empty($a['sector'])) $set['sector'] = mb_substr($a['sector'], 0, 150);
        if ($set) $org->update($set);
    }

    /** One write at a time per organization and kind (a double click must not open two requests). */
    private function locked(string $type, int $orgId, callable $fn): mixed
    {
        return Cache::lock("commercial-request:{$orgId}:{$type}", 20)->block(8, $fn);
    }
}
