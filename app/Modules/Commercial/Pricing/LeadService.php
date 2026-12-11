<?php

namespace App\Modules\Commercial\Pricing;

use App\Models\DemoRequest;
use App\Modules\Commercial\Billing\InvoiceNumbering;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\Scope;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use App\Modules\Commercial\Support\Audit;
use Illuminate\Support\Facades\Http;

/**
 * Leads: opened by the basic website form ("Start a Pilot" / "Request a Proposal") or by the private form, and the staff
 * pipeline. Nothing here calculates or returns a price (Principle 2). Spam controls of the website form: honeypot, captcha
 * (configurable), disposable-email check, rate limit (route), one open request per customer and kind (RequestAccounts::gate).
 */
class LeadService
{
    public const SOURCES = ['start_pilot' => 'Start a Pilot', 'request_proposal' => 'Request a Proposal'];

    /** Seam S9: pilot / proposal requests from the website form become leads (the demo-request email tells the team). */
    public function fromDemoRequest(DemoRequest $r): ?Lead
    {
        $source = match ($r->request_type) { DemoRequest::TYPE_PILOT => 'start_pilot', DemoRequest::TYPE_PROPOSAL => 'request_proposal', default => null };
        if (! $source) return null;
        if ($existing = Lead::where('demo_request_id', $r->id)->first()) return $existing;
        $lead = Lead::create([
            'reference' => InvoiceNumbering::next('LEAD'), 'source' => $source, 'org_name' => mb_substr((string) ($r->org ?: $r->name), 0, 190), 'contact_name' => mb_substr((string) $r->name, 0, 120),
            'contact_email' => strtolower((string) $r->email), 'qualification' => ['program' => ['type' => $r->type ?? null]], 'notes' => $r->notes ?? null,
            'status' => 'new', 'demo_request_id' => $r->id, 'consent_at' => now(),
        ]);
        Audit::record('lead.created_from_demo_request', $lead, null, ['demo_request_id' => $r->id], ['system', null]);

        return $lead;
    }

    /**
     * The team starts a proposal or a pilot for the person behind a demo (owner, 2026-12-07: the demo convinced them).
     * One open lead per kind: an open one is reused. It is tied to the demo's account, so the customer sees it in their
     * Billing page; nothing is emailed here — the team scopes, prices and sends the proposal from Commercial.
     * @return array{lead_id:int,url:string,created:bool}
     */
    public function forDemo(DemoRequest $demo, string $kind, ?int $adminId): array
    {
        $source = ['pilot' => 'start_pilot', 'proposal' => 'request_proposal'][$kind] ?? throw new \DomainException('invalid_kind');
        if ($demo->request_type !== DemoRequest::TYPE_DEMO) throw new \DomainException('not_a_demo');
        $email = strtolower(trim((string) $demo->email));
        $userId = $demo->trial_user_id && \App\Models\Auth\User::whereKey($demo->trial_user_id)->exists() ? (int) $demo->trial_user_id : null;

        $lead = Lead::where('source', $source)->whereIn('status', Lead::OPEN_STATUSES)
            ->where(fn ($q) => $q->whereRaw('LOWER(contact_email) = ?', [$email])->when($userId, fn ($q) => $q->orWhere('account_user_id', $userId)))
            ->latest('id')->first();
        $created = ! $lead;
        if (! $lead) {
            $lead = Lead::create([
                'reference' => InvoiceNumbering::next('LEAD'), 'source' => $source, 'org_name' => mb_substr((string) ($demo->org ?: $demo->name), 0, 190),
                'contact_name' => mb_substr((string) $demo->name, 0, 120), 'contact_email' => $email,
                'qualification' => ['program' => ['type' => $demo->programIndustry?->name], 'from_demo_request_id' => $demo->id],
                'notes' => $demo->notes ?? null, 'status' => 'new', 'account_user_id' => $userId, 'consent_at' => now(),
            ]);
            Audit::record('lead.started_from_demo', $lead, null, ['demo_request_id' => $demo->id, 'kind' => $kind], ['admin', $adminId]);
        }

        return ['lead_id' => $lead->id, 'url' => \App\Support\AdminUrl::to('/admin/commercial').'#/leads/'.$lead->id, 'created' => $created];
    }

    /** Proposals and pilots for the person behind a demo (its email or its account). */
    public function ofDemo(DemoRequest $demo): array
    {
        $email = strtolower(trim((string) $demo->email));
        $leads = Lead::where(fn ($q) => $q->whereRaw('LOWER(contact_email) = ?', [$email])
            ->when($demo->trial_user_id, fn ($q) => $q->orWhere('account_user_id', $demo->trial_user_id)))
            ->whereIn('source', array_keys(self::SOURCES))->latest('id')->get();
        $steps = NextStep::ofMany($leads);

        return $leads->map(fn (Lead $l) => [
            'url' => \App\Support\AdminUrl::to('/admin/commercial').'#/leads/'.$l->id, 'reference' => $l->reference,
            'source' => self::SOURCES[$l->source] ?? $l->source, 'step' => $steps[$l->id]['label'] ?? $l->status,
        ])->all();
    }

    public function transition(Lead $lead, string $status, ?string $reason = null): Lead
    {
        if (! in_array($status, Lead::STATUSES, true)) throw new \DomainException('invalid_status');
        if ($status === 'lost' && ! $reason) throw new \DomainException('lost_reason_required');
        $before = $lead->only(['status', 'lost_reason']);
        $lead->update(['status' => $status, 'lost_reason' => $status === 'lost' ? $reason : $lead->lost_reason]);
        Audit::record('lead.status_changed', $lead, $before, $lead->only(['status', 'lost_reason']));
        $this->syncDemoRequest($lead);

        return $lead;
    }

    /** Move a lead forward automatically (never backwards, never out of lost). */
    public function advance(Lead $lead, string $status): void
    {
        $order = array_flip(Lead::STATUSES);
        if ($lead->status === 'lost' || ($order[$status] ?? 0) <= ($order[$lead->status] ?? 0)) return;
        $this->transition($lead, $status);
    }

    public function addScope(Lead $lead, array $data, ?int $adminId): Scope
    {
        $version = (int) $lead->scopes()->max('version') + 1;
        $scope = Scope::create(array_merge(array_intersect_key($data, array_flip([
            'summary', 'minimum_outcome', 'inclusions', 'exclusions', 'third_party_dependencies', 'volumes', 'custom_development_items', 'integrations', 'ai_control_preference',
        ])), ['lead_id' => $lead->id, 'version' => $version, 'created_by' => $adminId]));
        Audit::record('scope.created', $scope, null, $scope->toArray());
        $this->advance($lead, 'scoping');

        return $scope;
    }

    public function verifyCaptcha(?string $token, ?string $ip): bool
    {
        $c = config('commercial.intake.captcha');
        if (($c['provider'] ?? 'none') === 'none') return true;
        if (! $token || empty($c['secret'])) return false;
        $url = $c['provider'] === 'turnstile' ? 'https://challenges.cloudflare.com/turnstile/v0/siteverify' : 'https://www.google.com/recaptcha/api/siteverify';
        try {
            return (bool) (Http::asForm()->timeout(8)->post($url, ['secret' => $c['secret'], 'response' => $token, 'remoteip' => $ip])->json('success') ?? false);
        } catch (\Throwable) {
            return false;
        }
    }

    public static function isDisposable(string $email): bool
    {
        $domain = strtolower(substr(strrchr($email, '@') ?: '', 1));

        return $domain !== '' && in_array($domain, config('commercial.intake.disposable_domains', []), true);
    }

    /** The customer sent (or changed) the private form: thank them once, tell staff each time. */
    public function notifySubmitted(Lead $lead, bool $updated): void
    {
        if (! $updated) app(CommercialNotifier::class)->customer('commercial.lead_received', [$lead->contact_email], ['source' => $lead->source, 'name' => $lead->contact_name]);
        app(CommercialNotifier::class)->internal('commercial.new_lead', ['org_name' => $lead->org_name, 'source' => self::SOURCES[$lead->source] ?? $lead->source, 'updated' => $updated,
            'contact_name' => $lead->contact_name, 'contact_email' => $lead->contact_email, 'reference' => $lead->reference, 'id' => $lead->id]);
    }

    /** The website request behind a lead follows it, so Demo Requests shows where it stands. */
    private function syncDemoRequest(Lead $lead): void
    {
        $r = $lead->demo_request_id ? DemoRequest::find($lead->demo_request_id) : null;
        if (! $r || $r->hasTrial() || in_array($r->status, [DemoRequest::STATUS_REJECTED, DemoRequest::STATUS_CONVERTED], true)) return;
        if ($lead->status === 'proposal_sent') $r->update(['status' => DemoRequest::STATUS_PROPOSAL_SENT, 'proposal_sent_at' => $r->proposal_sent_at ?? now()]);
        elseif ($lead->status === 'launched') $r->update(['status' => DemoRequest::STATUS_CONVERTED, 'converted_at' => $r->converted_at ?? now()]);
        elseif ($lead->status === 'lost') $r->update(['status' => DemoRequest::STATUS_CLOSED]);
        elseif ($r->status === DemoRequest::STATUS_CLOSED) $r->update(['status' => DemoRequest::STATUS_PENDING]); // reopened
    }
}
