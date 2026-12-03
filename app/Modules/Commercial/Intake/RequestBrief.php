<?php

namespace App\Modules\Commercial\Intake;

use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Money\Dec;

/**
 * The answers behind a request in one shape, whichever form they came from (pilot, proposal, or the earlier public form),
 * with the labels staff read and the numbers the scope and calculator are filled from. Volumes are whole numbers.
 */
final class RequestBrief
{
    private function __construct(public readonly string $type, public readonly array $answers)
    {
    }

    public static function of(Lead $lead): self
    {
        $q = $lead->qualification ?? [];
        $type = RequestForm::typeOf($lead->source) ?? 'proposal';
        if (isset($q['answers'])) return new self(in_array($q['form'] ?? null, ['pilot', 'proposal'], true) ? $q['form'] : $type, (array) $q['answers']);
        if (isset($q['organization']) || isset($q['volume'])) return new self('pilot', self::fromEarlierForm($lead, $q));

        // Only the basic website form so far (or the private form not sent yet)
        return new self($type, RequestForm::clean($type, ['org' => $lead->org_name, 'contact' => $lead->contact_name, 'email' => $lead->contact_email,
            $type === 'pilot' ? 'objectives' : 'problem' => mb_substr((string) $lead->notes, 0, 3000)]));
    }

    public static function from(string $type, array $answers): self
    {
        return new self($type, $answers);
    }

    public function get(string $id, mixed $default = null): mixed
    {
        return $this->answers[$id] ?? $default;
    }

    public function has(string $id, string ...$codes): bool
    {
        return (bool) array_intersect((array) $this->get($id, []), $codes);
    }

    public function isEmpty(): bool
    {
        return array_diff_key($this->answers, array_flip(['org', 'country', 'sector', 'contact', 'email', 'phone', 'role', 'orgType'])) === [];
    }

    /** English label of one answer (options and lists resolved). */
    public function text(string $id): ?string
    {
        $value = $this->get($id);
        $field = RequestForm::fields($this->type)[$id] ?? null;
        if ($value === null || $value === '' || $value === [] || ! $field) return null;
        if ($field['type'] === 'checks') return implode(', ', array_map(fn ($c) => $field['options'][$c] ?? $c, (array) $value));
        if ($field['type'] === 'select') return $field['options'][$value] ?? (string) $value;
        if ($field['type'] === 'number') return Dec::group(Dec::trim((string) $value));
        if ($field['type'] === 'date' && ($t = strtotime((string) $value)) !== false) return date('j M Y', $t);

        return (string) $value;
    }

    /** @return string[] labels chosen in a list of checks */
    public function labels(string $id): array
    {
        $field = RequestForm::fields($this->type)[$id] ?? null;

        return $field ? array_values(array_map(fn ($c) => $field['options'][$c] ?? $c, (array) $this->get($id, []))) : [];
    }

    /** Answered questions by section, for staff. */
    public function display(): array
    {
        $out = [];
        foreach (RequestForm::sections($this->type) as $section) {
            $rows = [];
            foreach ($section['fields'] as $f) {
                if ($f['type'] === 'break') continue;
                $text = $this->text($f['id']);
                if ($text !== null) $rows[] = ['label' => $f['label'], 'value' => $text];
            }
            if ($rows) $out[] = ['key' => $section['key'], 'label' => $section['label'], 'rows' => $rows];
        }

        return $out;
    }

    /** Figures that do not add up; staff confirm them with the customer. */
    public function warnings(): array
    {
        $w = [];
        if ($this->type !== 'proposal') return $w;
        $n = fn (string $id) => $this->get($id) !== null ? (int) $this->get($id) : null;
        if ($n('programs') !== null && $n('concurrent') !== null && $n('concurrent') > $n('programs')) $w[] = 'Peak concurrent programs exceed distinct programs in the reporting period.';
        if ($n('applications') !== null && $n('peakMonth') !== null && $n('peakMonth') > $n('applications')) $w[] = 'The busiest month exceeds total applications in the selected reporting period.';
        if ($this->wantsAi() && $n('aiApplications') !== null && $n('applications') !== null && $n('aiApplications') > $n('applications')) $w[] = 'AI application volume exceeds total applications.';

        return $w;
    }

    // ── Numbers ─────────────────────────────────────────────────────────────

    /** Months the customer's totals cover. */
    public function periodMonths(): int
    {
        if ($this->type === 'pilot') return $this->termMonths();

        return max(1, match ($this->get('period')) {
            '3m' => 3, '1m' => 1, 'custom' => (int) $this->get('months', 12), default => 12,
        });
    }

    /** A focused first phase rather than the whole organisation. */
    public function isPilot(): bool
    {
        return $this->type === 'pilot' || $this->get('readiness') === 'pilot';
    }

    /** Length of the first contract, in months. */
    public function termMonths(): int
    {
        $months = $this->type === 'pilot' ? (int) $this->get('durationMonths', 0) : (int) $this->get('initialMonths', 0);
        if ($months > 0 && $this->isPilot()) return min(120, $months);

        return (int) config($this->isPilot() ? 'commercial.estimates.pilot_months' : 'commercial.estimates.contract_months', $this->isPilot() ? 3 : 12);
    }

    public function programs(): int
    {
        $n = $this->type === 'pilot' ? (int) $this->get('activePrograms', 0) : (int) ($this->get('initialPrograms') ?? ($this->get('initialScope') === 'one' ? 1 : $this->get('programs', 0)));

        return max(1, $n);
    }

    /** Applications expected per month in the scope being priced (null when the customer gave no number). */
    public function applicationsPerMonth(): ?int
    {
        if ($this->type === 'pilot') return $this->perMonth($this->get('applications'), $this->termMonths());
        if ($this->get('initialApps') !== null) {
            $months = (int) $this->get('initialMonths', 0);

            return $this->perMonth($this->get('initialApps'), $months > 0 ? $months : $this->termMonths());
        }

        return $this->perMonth($this->get('applications'), $this->periodMonths());
    }

    /** Busiest month against an average month, as a factor (never below 1). */
    public function peakFactor(): ?string
    {
        if ($this->type !== 'proposal' || ! $this->get('peakMonth') || ! $this->get('applications')) return null;
        $average = Dec::div((int) $this->get('applications'), $this->periodMonths());

        return Dec::isZero($average) ? null : Dec::max('1', Dec::div((int) $this->get('peakMonth'), $average));
    }

    public function wantsAi(): bool
    {
        return $this->type === 'pilot' ? $this->has('aiFeatures', 'ai_reviews') : in_array($this->get('reviewMode'), RequestForm::AI_MODES, true);
    }

    /** AI-reviewed applications per month in the scope being priced. */
    public function aiPerMonth(): int
    {
        if (! $this->wantsAi()) return 0;
        $apps = $this->applicationsPerMonth();
        if ($this->type === 'pilot') {
            // "about 800 applications": the first number of the answer is the total for the pilot
            $stated = preg_match('/\d[\d,]*/', (string) $this->get('aiVolume'), $m) ? (int) str_replace(',', '', $m[0]) : 0;

            return $stated > 0 ? $this->perMonth($stated, $this->termMonths()) : (int) $apps;
        }
        $ai = $this->get('aiApplications');
        if ($ai === null) return (int) $apps;
        $total = (int) $this->get('applications', 0);
        // Part of the portfolio: the same share of the first phase's applications
        if ($apps !== null && $total > 0 && $this->get('initialApps') !== null) return Dec::ceilInt(Dec::mul($apps, Dec::min('1', Dec::div((int) $ai, $total))));

        return $this->perMonth($ai, $this->periodMonths());
    }

    public function documentsPerApplication(): ?int
    {
        return $this->get('documents') !== null ? (int) $this->get('documents') : null;
    }

    public function internalUsers(): int
    {
        return (int) $this->get($this->type === 'pilot' ? 'users' : 'staff', 0);
    }

    public function reviewers(): int
    {
        return (int) $this->get('reviewers', 0);
    }

    public function rounds(): int
    {
        return (int) $this->get('rounds', 1);
    }

    /** @return string[] crm | accounting | payments | identity | sso | bi | api | branding | mpesa | other */
    public function integrations(): array
    {
        if ($this->type === 'proposal') return (array) $this->get('integrations', []);
        $map = ['identity_checks' => 'identity', 'payment_rails' => 'mpesa', 'sso' => 'sso', 'reporting_exports' => 'bi'];
        $out = array_values(array_intersect_key($map, array_flip((array) $this->get('technology', []))));
        if (trim((string) $this->get('integrations', '')) !== '') $out[] = 'other';

        return $out;
    }

    public function migration(): ?string
    {
        if ($this->type === 'pilot') return $this->has('technology', 'data_migration') ? 'active' : null;

        return in_array($this->get('migration'), ['active', 'history'], true) ? $this->get('migration') : ($this->has('support', 'migration') ? 'active' : null);
    }

    public function needsReporting(): bool
    {
        return $this->has('workflows', 'reporting') || $this->has('support', 'reporting') || in_array('bi', $this->integrations(), true);
    }

    public function needsFieldVerification(): bool
    {
        return $this->type === 'pilot' ? $this->has('workflows', 'verification') : (in_array($this->get('verificationMode'), ['field', 'both'], true) || $this->has('workflows', 'audits'));
    }

    public function needsTraining(): bool
    {
        return $this->has('support', 'training', 'admin_training', 'staff_training');
    }

    public function needsAccountManager(): bool
    {
        return $this->has('support', 'dedicated_account_management', 'account_manager');
    }

    /** The customer's preferred control as a contract control (null = none stated). */
    public function control(): ?string
    {
        return match ($this->get('aiControl')) {
            'approval' => 'admin_approval', 'pause' => 'hard_stop', 'payg' => 'capped_payg', 'recharge' => 'admin_approval', default => null,
        };
    }

    private function perMonth(mixed $total, int $months): ?int
    {
        return $total === null || $total === '' ? null : Dec::ceilInt(Dec::div((int) $total, max(1, $months)));
    }

    /** The public 7-step form used before (areas of keys) read as pilot answers. */
    private static function fromEarlierForm(Lead $lead, array $q): array
    {
        $a = ['org' => $lead->org_name, 'country' => $lead->country, 'sector' => $lead->sector, 'contact' => $lead->contact_name, 'email' => $lead->contact_email,
            'phone' => $lead->contact_phone, 'role' => $lead->contact_role, 'notes' => $lead->notes];
        $p = (array) ($q['program'] ?? []);
        $a += ['programType' => $p['type'] ?? null, 'objectives' => $p['objectives'] ?? null, 'start' => $p['expected_start_date'] ?? null,
            'durationMonths' => $p['duration_months'] ?? null, 'activePrograms' => $p['active_programs'] ?? null];
        foreach (['applications', 'beneficiaries', 'reviewers', 'users', 'documents', 'milestones'] as $k) $a[$k] = $q['volume'][$k] ?? null;
        $on = fn (string $area, array $map) => array_values(array_filter(array_map(fn ($code, $key) => ! empty($q[$area][$key]) ? $code : null, array_keys($map), $map)));
        $a['workflows'] = $on('workflow', ['eligibility' => 'eligibility_screening', 'scoring' => 'scoring', 'disbursement' => 'disbursement', 'supplier' => 'supplier_payment',
            'verification' => 'verification', 'reporting' => 'reporting']);
        $a['rounds'] = $q['workflow']['review_rounds'] ?? null;
        $a['technology'] = $on('technology', ['data_migration' => 'data_migration', 'identity_checks' => 'identity_checks', 'payment_rails' => 'payment_rails', 'sso' => 'sso', 'reporting_exports' => 'reporting_exports']);
        $a['integrations'] = $q['technology']['integrations'] ?? null;
        $a['aiFeatures'] = $on('ai', ['ai_reviews' => 'ai_reviews', 'document_analysis' => 'document_analysis', 'ocr' => 'ocr', 'summaries' => 'summaries']);
        $a['aiVolume'] = $q['ai']['expected_volume'] ?? null;
        $a['support'] = $on('support', ['training' => 'training', 'implementation_support' => 'implementation_support', 'dedicated_account_management' => 'dedicated_account_management']);
        $a['responseExpectation'] = $q['support']['response_expectation'] ?? null;

        return RequestForm::clean('pilot', array_filter($a, fn ($v) => $v !== null && $v !== '' && $v !== []));
    }
}
