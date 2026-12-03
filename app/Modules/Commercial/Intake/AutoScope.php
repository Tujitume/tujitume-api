<?php

namespace App\Modules\Commercial\Intake;

use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\Scope;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Pricing\LeadService;

/**
 * The scope written from the customer's answers, so staff only check it: summary, outcome, what is included and what is
 * not, third-party dependencies, monthly AI volumes (normal / high / exceptional), integrations and the preferred control.
 * The texts are customer-facing (they become the proposal). A scope edited by staff is never replaced.
 */
final class AutoScope
{
    public function __construct(private LeadService $leads = new LeadService())
    {
    }

    /** A new version from the current answers, unless staff already wrote the newest one. */
    public function refresh(Lead $lead): ?Scope
    {
        $latest = $lead->latestScope();
        if ($latest && $latest->created_by !== null) return $latest;
        $data = $this->build($lead);
        if ($latest && $this->same($latest, $data)) return $latest;

        return $this->leads->addScope($lead, $data, null);
    }

    public function build(Lead $lead): array
    {
        $b = RequestBrief::of($lead);
        $volumes = $this->volumes($b);

        return [
            'summary' => $this->summary($lead, $b),
            'minimum_outcome' => $this->text($b->get($b->type === 'pilot' ? 'objectives' : 'success'), 2000),
            'inclusions' => $this->inclusions($b),
            'exclusions' => $this->exclusions($b),
            'third_party_dependencies' => $this->dependencies($b),
            'volumes' => $volumes,
            'custom_development_items' => [],
            'integrations' => array_values($this->pricedIntegrations($b)),
            'ai_control_preference' => $b->wantsAi() ? $b->control() : null,
        ];
    }

    /** Monthly AI actions per scenario ([] when no AI review is wanted). */
    public function volumes(RequestBrief $b): array
    {
        $normal = $b->aiPerMonth();
        if ($normal <= 0) return [];
        $factors = config('commercial.estimates.scenario_factors', []);
        $highFactor = $b->peakFactor() ?? Dec::input($factors['high'] ?? '1.5');
        $high = max($normal, Dec::ceilInt(Dec::mul($normal, $highFactor)));
        $exceptional = max(Dec::ceilInt(Dec::mul($normal, Dec::input($factors['exceptional'] ?? '2'))), Dec::ceilInt(Dec::mul($high, '1.25')));
        $documents = $b->documentsPerApplication();
        $actions = function (int $reviews) use ($b, $documents) {
            $out = ['application_review' => $reviews];
            if ($documents && ($b->has('aiTasks', 'documents') || $b->has('aiFeatures', 'document_analysis'))) $out['document_analysis'] = $reviews * $documents;
            if ($documents && ($b->has('aiTasks', 'ocr') || $b->has('aiFeatures', 'ocr'))) $out['ocr_page'] = $reviews * $documents * max(1, (int) $b->get('pages', 1));

            return ['ai_actions' => $out];
        };

        return ['normal' => $actions($normal), 'high' => $actions($high), 'exceptional' => $actions($exceptional)];
    }

    /** Integrations that take work and are priced as their own line: code => customer-facing description. */
    public function pricedIntegrations(RequestBrief $b): array
    {
        $hours = config('commercial.estimates.integration_hours', []);
        $out = [];
        foreach ($b->integrations() as $code) {
            if ((int) ($hours[$code] ?? 0) <= 0) continue;
            $out[$code] = $code === 'other'
                ? mb_substr(preg_replace('/\s+/', ' ', trim((string) $b->get('integrations'))), 0, 200)
                : (RequestForm::fields('proposal')['integrations']['options'][$code] ?? ucfirst($code));
        }

        return $out;
    }

    private function summary(Lead $lead, RequestBrief $b): string
    {
        $term = $b->termMonths();
        $apps = $b->applicationsPerMonth();
        $parts = [$b->programs() === 1 ? '1 program' : $b->programs().' programs'];
        if ($apps !== null) $parts[] = 'about '.Dec::group((string) $apps).' applications per month';
        if ($b->internalUsers()) $parts[] = $b->internalUsers().' team members';
        if ($b->reviewers()) $parts[] = $b->reviewers().' reviewers';
        $lines = [($b->isPilot() ? 'Pilot' : 'Rollout').' for '.$lead->org_name.': '.implode(', ', $parts).', over '.$term.($term === 1 ? ' month.' : ' months.')];
        $scope = $b->type === 'proposal' ? $b->text('initialScope') : $b->text('programType');
        if ($scope) $lines[] = ($b->type === 'proposal' ? 'Initial coverage: ' : 'Program type: ').$scope.'.';
        if ($first = $b->get('initialWorkflows')) $lines[] = 'First phase: '.$this->text($first, 800);
        if ($problem = $b->get('problem')) $lines[] = 'Goal: '.$this->text($problem, 800);

        return implode("\n", $lines);
    }

    private function inclusions(RequestBrief $b): array
    {
        $out = $b->labels('workflows');
        if ($b->rounds() > 1) $out[] = $b->rounds().' review rounds per application';
        if ($b->wantsAi()) {
            $tasks = $b->type === 'proposal' ? $b->labels('aiTasks') : $b->labels('aiFeatures');
            $out[] = 'AI assistance with human decisions'.($tasks ? ': '.implode(', ', $tasks) : '');
        }
        if ($b->internalUsers() || $b->reviewers()) $out[] = 'Access for '.implode(' and ', array_filter([$b->internalUsers() ? $b->internalUsers().' team members' : null, $b->reviewers() ? $b->reviewers().' reviewers' : null]));
        foreach ($b->integrations() as $code) {
            $standard = ['mpesa' => 'M-Pesa payments to awardees and suppliers', 'identity' => 'Identity verification', 'bi' => 'Reporting exports', 'branding' => 'Your own branding'][$code] ?? null;
            if ($standard && (int) config("commercial.estimates.integration_hours.{$code}", 0) <= 0) $out[] = $standard;
        }
        if ($m = $b->migration()) $out[] = 'Data migration: '.($m === 'history' ? 'active and historical records' : 'active programs').($b->get('records') ? ' (about '.Dec::group((string) $b->get('records')).' records)' : '');
        if ($b->type === 'proposal') $out = array_merge($out, array_values(array_diff($b->labels('support'), ['Data preparation / migration'])));
        else $out = array_merge($out, $b->labels('support'));

        return array_values(array_unique(array_filter($out)));
    }

    private function exclusions(RequestBrief $b): array
    {
        $out = ['Custom development and integrations that are not listed in this proposal', 'The funds you disburse, and bank or mobile money charges on them'];
        if ($b->integrations()) $out[] = 'Licences and fees of the systems you connect';
        if ($b->needsFieldVerification() && $b->get('fieldOwner') !== 'help') $out[] = 'Field verification staff and travel';
        if (! $b->migration()) $out[] = 'Migration of existing records';

        return $out;
    }

    private function dependencies(RequestBrief $b): array
    {
        $out = [];
        $systems = trim((string) ($b->get('integrationDetails') ?? ($b->type === 'pilot' ? $b->get('integrations') : '')));
        if (array_intersect($b->integrations(), ['crm', 'accounting', 'payments', 'api', 'other'])) $out[] = 'Access to the systems to connect'.($systems !== '' ? ': '.$this->text($systems, 300) : '');
        if ($b->has('workflows', 'disbursement', 'supplier')) $out[] = 'A funded M-Pesa or bank account for disbursements';
        if (in_array('sso', $b->integrations(), true)) $out[] = 'Your single sign-on provider';
        if ($b->get('fieldOwner') === 'partner') $out[] = 'Your field verification partner';

        return $out;
    }

    private function text(mixed $v, int $max): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    private function same(Scope $scope, array $data): bool
    {
        foreach ($data as $k => $v) if (json_encode($scope->{$k}) !== json_encode($v)) return false;

        return true;
    }
}
