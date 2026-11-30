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
 * Website intake ("Start a Pilot" / "Request a Proposal") and the staff pipeline. Intake never calculates or returns
 * a price (Principle 2). Spam controls: honeypot, captcha (configurable), disposable-email check, rate limit (route),
 * duplicate detection (same email + organization while a lead is open).
 */
class LeadService
{
    public const SOURCES = ['start_pilot' => 'Start a Pilot', 'request_proposal' => 'Request a Proposal'];

    public const QUALIFICATION_AREAS = ['organization', 'program', 'volume', 'workflow', 'technology', 'ai', 'support'];

    /** @return array{lead:?Lead, duplicate:bool, spam:bool} */
    public function intake(array $data, ?string $ip): array
    {
        if (trim((string) ($data['website'] ?? '')) !== '') return ['lead' => null, 'duplicate' => false, 'spam' => true];

        $org = $data['organization'];
        $email = strtolower(trim($org['contact_email']));
        $existing = Lead::whereRaw('LOWER(contact_email) = ?', [$email])->whereRaw('LOWER(org_name) = ?', [mb_strtolower(trim($org['name']))])
            ->whereIn('status', Lead::OPEN_STATUSES)->latest('id')->first();
        if ($existing) return ['lead' => $existing, 'duplicate' => true, 'spam' => false];

        $qualification = [];
        foreach (self::QUALIFICATION_AREAS as $area) {
            $qualification[$area] = array_map(fn ($v) => is_string($v) ? strip_tags(trim($v)) : $v, (array) ($data[$area] ?? []));
        }
        $lead = Lead::create([
            'reference' => InvoiceNumbering::next('LEAD'), 'source' => $data['source'], 'org_name' => strip_tags(trim($org['name'])),
            'country' => strip_tags((string) ($org['country'] ?? '')) ?: null, 'sector' => strip_tags((string) ($org['sector'] ?? '')) ?: null,
            'contact_name' => strip_tags(trim($org['contact_name'])), 'contact_email' => $email,
            'contact_phone' => strip_tags((string) ($org['contact_phone'] ?? '')) ?: null, 'contact_role' => strip_tags((string) ($org['contact_role'] ?? '')) ?: null,
            'qualification' => $qualification, 'notes' => isset($data['notes']) ? strip_tags((string) $data['notes']) : null,
            'status' => 'new', 'consent_at' => now(), 'ip' => $ip, 'utm' => array_intersect_key((array) ($data['utm'] ?? []), array_flip(['source', 'medium', 'campaign', 'term', 'content'])) ?: null,
        ]);
        Audit::record('lead.created', $lead, null, ['source' => $lead->source], ['system', null]);

        app(CommercialNotifier::class)->customer('commercial.lead_received', [$email], ['source' => $lead->source, 'name' => $lead->contact_name]);
        $this->notifyStaff($lead);

        return ['lead' => $lead, 'duplicate' => false, 'spam' => false];
    }

    /** Seam S9: pilot / proposal requests from the existing landing form also become leads (no second auto-reply). */
    public function fromDemoRequest(DemoRequest $r): ?Lead
    {
        $source = match ($r->request_type) { DemoRequest::TYPE_PILOT => 'start_pilot', DemoRequest::TYPE_PROPOSAL => 'request_proposal', default => null };
        if (! $source) return null;
        if ($existing = Lead::where('demo_request_id', $r->id)->first()) return $existing;
        $lead = Lead::create([
            'reference' => InvoiceNumbering::next('LEAD'), 'source' => $source, 'org_name' => (string) ($r->org ?: $r->name), 'contact_name' => (string) $r->name,
            'contact_email' => strtolower((string) $r->email), 'qualification' => ['program' => ['type' => $r->type ?? null]], 'notes' => $r->notes ?? null,
            'status' => 'new', 'demo_request_id' => $r->id, 'consent_at' => now(),
        ]);
        Audit::record('lead.created_from_demo_request', $lead, null, ['demo_request_id' => $r->id], ['system', null]);
        $this->notifyStaff($lead);

        return $lead;
    }

    public function transition(Lead $lead, string $status, ?string $reason = null): Lead
    {
        if (! in_array($status, Lead::STATUSES, true)) throw new \DomainException('invalid_status');
        if ($status === 'lost' && ! $reason) throw new \DomainException('lost_reason_required');
        $before = $lead->only(['status', 'lost_reason']);
        $lead->update(['status' => $status, 'lost_reason' => $status === 'lost' ? $reason : $lead->lost_reason]);
        Audit::record('lead.status_changed', $lead, $before, $lead->only(['status', 'lost_reason']));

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

    private function notifyStaff(Lead $lead): void
    {
        app(CommercialNotifier::class)->internal('commercial.new_lead', ['org_name' => $lead->org_name, 'source' => self::SOURCES[$lead->source] ?? $lead->source,
            'contact_name' => $lead->contact_name, 'contact_email' => $lead->contact_email, 'reference' => $lead->reference, 'id' => $lead->id]);
    }
}
