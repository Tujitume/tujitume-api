<?php

namespace App\Modules\Commercial\Intake;

use Carbon\Carbon;

/**
 * The private "Start a Pilot" and "Request a Proposal" forms: sections, fields, options and conditions. This is the only
 * definition: the API sends it to the page (which translates labels by section / field / option code), validates answers
 * with it, and the staff console shows the English labels from it. Answers are stored as codes.
 *
 * Field: id, type (text|email|tel|textarea|number|date|select|checks|break), label, required, full (two columns wide),
 * options [code => label], min, max, step, hint, autocomplete, when [field, in: [...]] (shown only then).
 */
final class RequestForm
{
    public const SOURCES = ['pilot' => 'start_pilot', 'proposal' => 'request_proposal'];

    public const ORG_TYPES = [
        'foundation' => 'Foundation / grantmaker', 'ngo' => 'NGO / nonprofit', 'enterprise_support' => 'Enterprise support organisation',
        'accelerator' => 'Accelerator / incubator', 'government' => 'Government / public agency', 'corporate' => 'Corporate / CSR team',
        'financial' => 'Financial institution / SACCO', 'investor' => 'Investment manager', 'other' => 'Other',
    ];

    /** Workflows that move money or check delivery: they open the "Funding, milestones & verification" questions. */
    public const EXECUTION = ['milestones', 'disbursement', 'supplier', 'prerelease', 'midchecks', 'audits'];

    /** Review approaches that use AI. */
    public const AI_MODES = ['assisted', 'first_pass', 'explore', 'advise'];

    private const TEXT_MAX = 300;

    private const EMAIL_MAX = 190;

    private const AREA_MAX = 3000;

    private const NUMBER_MAX = 100000000;

    public static function typeOf(?string $source): ?string
    {
        return array_flip(self::SOURCES)[$source] ?? null;
    }

    /** @return array<int,array{key:string,label:string,fields:array<int,array>}> */
    public static function sections(string $type): array
    {
        return $type === 'proposal' ? self::proposal() : self::pilot();
    }

    /** @return array<string,array> every question by id (breaks left out) */
    public static function fields(string $type): array
    {
        $out = [];
        foreach (self::sections($type) as $section) {
            foreach ($section['fields'] as $f) {
                if ($f['type'] !== 'break') $out[$f['id']] = $f;
            }
        }

        return $out;
    }

    /** What the page needs (labels included as a fallback for a missing translation). */
    public static function schema(string $type): array
    {
        return array_map(fn ($s) => ['key' => $s['key'], 'label' => $s['label'], 'fields' => array_map(function ($f) {
            $f['options'] = isset($f['options']) ? array_map(fn ($code, $label) => ['value' => (string) $code, 'label' => $label], array_keys($f['options']), $f['options']) : null;
            if (in_array($f['type'], ['text', 'email', 'tel'], true)) $f['max_length'] = $f['type'] === 'email' ? self::EMAIL_MAX : self::TEXT_MAX;
            if ($f['type'] === 'textarea') $f['max_length'] = self::AREA_MAX;
            if ($f['type'] === 'number') $f += ['min' => 0, 'max' => self::NUMBER_MAX, 'step' => 1];

            return array_filter($f, fn ($v) => $v !== null && $v !== false);
        }, $s['fields'])], self::sections($type));
    }

    public static function visible(array $field, array $answers): bool
    {
        if (empty($field['when'])) return true;
        $value = $answers[$field['when']['field']] ?? null;

        return (bool) array_intersect(array_map('strval', (array) $value), $field['when']['in']);
    }

    /** Draft answers: known fields only, unusable values dropped, nothing required. */
    public static function clean(string $type, array $raw): array
    {
        $out = [];
        foreach (self::fields($type) as $id => $f) {
            if (! array_key_exists($id, $raw)) continue;
            [$value, $error] = self::read($f, $raw[$id]);
            if ($error === null && $value !== null && $value !== []) $out[$id] = $value;
        }

        return $out;
    }

    /** @return array{0:array,1:array<string,string[]>} [answers, errors by field] for a submission */
    public static function validate(string $type, array $raw): array
    {
        $errors = [];
        $values = [];
        $fields = self::fields($type);
        foreach ($fields as $id => $f) {
            [$value, $error] = self::read($f, $raw[$id] ?? null);
            if ($error !== null) $errors[$id] = [$error];
            if ($value !== null && $value !== []) $values[$id] = $value;
        }
        $answers = [];
        foreach ($fields as $id => $f) {
            if (! self::visible($f, $values)) {
                unset($errors[$id]);

                continue;
            }
            if (! empty($f['required']) && ! isset($values[$id]) && ! isset($errors[$id])) $errors[$id] = ['This is required.'];
            if (isset($values[$id])) $answers[$id] = $values[$id];
        }

        return [$answers, $errors];
    }

    /** @return array{0:mixed,1:?string} [value, error] */
    private static function read(array $f, mixed $raw): array
    {
        if ($f['type'] === 'checks') {
            if ($raw === null || $raw === '') return [[], null];
            if (! is_array($raw)) return [[], 'Choose from the list.'];
            $codes = array_values(array_unique(array_filter($raw, 'is_string')));

            return array_diff($codes, array_map('strval', array_keys($f['options']))) ? [[], 'Choose from the list.'] : [$codes, null];
        }
        if (! is_scalar($raw) || is_bool($raw)) return [null, $raw === null ? null : 'This value is not valid.'];
        $v = trim(strip_tags((string) $raw));
        if ($v === '') return [null, null];

        switch ($f['type']) {
            case 'select':
                return array_key_exists($v, $f['options']) ? [$v, null] : [null, 'Choose from the list.'];
            case 'email':
                return filter_var($v, FILTER_VALIDATE_EMAIL) && strlen($v) <= self::EMAIL_MAX ? [strtolower($v), null] : [null, 'Enter a valid email address.'];
            case 'date':
                if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return [null, 'Enter a valid date.'];

                return [Carbon::create((int) $m[1], (int) $m[2], (int) $m[3])->toDateString(), null];
            case 'number':
                $half = ($f['step'] ?? 1) === 0.5;
                if (! preg_match($half ? '/^\d{1,9}(\.[05]0*)?$/' : '/^\d{1,9}(\.0+)?$/', $v)) return [null, $half ? 'Enter a number (halves are allowed).' : 'Enter a whole number.'];
                $min = $f['min'] ?? 0;
                $max = $f['max'] ?? self::NUMBER_MAX;
                if ((float) $v < $min || (float) $v > $max) return [null, "Enter a number between {$min} and {$max}."];

                return [$half && (float) $v !== floor((float) $v) ? rtrim($v, '0') : (int) $v, null];
            default:
                $max = $f['type'] === 'textarea' ? self::AREA_MAX : self::TEXT_MAX;

                return mb_strlen($v) <= $max ? [$v, null] : [null, "Keep this under {$max} characters."];
        }
    }

    // ── builders ─────────────────────────────────────────────────────────────

    private static function f(string $id, string $label, string $type = 'text', array $extra = []): array
    {
        return ['id' => $id, 'type' => $type, 'label' => $label] + $extra;
    }

    private static function n(string $id, string $label, string $hint = '', array $extra = []): array
    {
        return self::f($id, $label, 'number', ($hint !== '' ? ['hint' => $hint] : []) + $extra);
    }

    private static function s(string $id, string $label, array $options, array $extra = []): array
    {
        return self::f($id, $label, 'select', ['options' => $options] + $extra);
    }

    private static function c(string $id, string $label, array $options, array $extra = []): array
    {
        return self::f($id, $label, 'checks', ['options' => $options, 'full' => true] + $extra);
    }

    private static function b(string $id, string $label, string $hint = '', array $extra = []): array
    {
        return self::f($id, $label, 'break', ($hint !== '' ? ['hint' => $hint] : []) + $extra);
    }

    private static function when(string $field, array $in): array
    {
        return ['when' => ['field' => $field, 'in' => $in]];
    }

    // ── Request a proposal ───────────────────────────────────────────────────

    private static function proposal(): array
    {
        $execution = self::when('workflows', self::EXECUTION);
        $ai = self::when('reviewMode', self::AI_MODES);
        $req = ['required' => true];
        $full = ['full' => true];

        return [
            ['key' => 'organisation', 'label' => 'Organisation', 'fields' => [
                self::f('org', 'Organisation name', 'text', $req),
                self::s('orgType', 'Organisation type', self::ORG_TYPES, $req),
                self::f('country', 'Primary country of operation', 'text', $req),
                self::f('regions', 'Other countries or regions'),
                self::f('sector', 'Sectors or communities served', 'text', $full),
                self::f('contact', 'Your full name', 'text', $req + ['autocomplete' => 'name']),
                self::f('email', 'Work email', 'email', $req + ['autocomplete' => 'email']),
                self::f('role', 'Role / job title', 'text', $req),
                self::s('decisionRole', 'Role in this decision', ['final' => 'Final decision-maker', 'budget' => 'Budget owner', 'lead' => 'Program / operations lead',
                    'technical' => 'Technical evaluator', 'researching' => 'Researching for the team', 'other' => 'Other']),
                self::f('problem', 'What would you most like to improve?', 'textarea', $req + $full),
            ]],
            ['key' => 'capacity', 'label' => 'Usual capacity', 'fields' => [
                self::s('period', 'Reporting period for portfolio totals', ['12m' => '12 months', '3m' => '3 months / one quarter', '1m' => '1 month', 'custom' => 'Custom period'], $req),
                self::n('months', 'Number of months in custom period', '', $req + ['min' => 1, 'max' => 120] + self::when('period', ['custom'])),
                self::s('basis', 'What are these figures based on?', ['actual' => 'Actual activity in the last reporting period',
                    'typical' => 'Typical activity in a comparable period', 'forecast' => 'Forecast — new or expanding operation'], $req),
                self::f('periodNote', 'Period or context', 'text', $full),
                self::n('programs', 'Distinct programs managed in this period', 'Include programs carried over from earlier periods, even if no new intake opens.'),
                self::n('cycles', 'Total application intake cycles in this period', 'Across all programs. Three programs with two calls each = six cycles.'),
                self::n('concurrent', 'Most programs active at the same time', 'Include intake, review, funding and monitoring phases.'),
                self::n('duration', 'Typical program duration, in months', 'A program can continue beyond the selected reporting period.', ['step' => 0.5]),
                self::n('applications', 'Total applications in this period', 'Across all programs and intake cycles, not per program.'),
                self::n('awards', 'New awardees / beneficiaries in this period', 'Count new awards or enrolments across the portfolio.'),
                self::b('peakBreak', 'Peak demand & ongoing workload', 'These measures are separate from the reporting-period totals.'),
                self::n('peakMonth', 'Applications in your busiest single month', 'Use a likely busy month for forecasts.'),
                self::n('peakReview', 'Most applications under review at once', 'Across overlapping programs or review rounds.'),
                self::n('activeBeneficiaries', 'Most beneficiaries monitored at once', 'Include recipients from earlier award cycles.'),
                self::n('growth', 'Expected application growth over the next 12 months (%)', 'Optional estimate; enter 0 if no growth is expected.', ['max' => 10000]),
                self::f('seasonality', 'Seasonal peaks or unusual volumes', 'textarea', $full),
            ]],
            ['key' => 'workflows', 'label' => 'Workflows', 'fields' => [
                self::c('programTypes', 'Types of programs you manage', ['grants' => 'Grants', 'accelerator' => 'Accelerator / incubator programs', 'loans' => 'Loans / revolving funds',
                    'investment' => 'Investment programs', 'scholarships' => 'Scholarships / fellowships', 'community' => 'Community / development projects', 'other' => 'Other']),
                self::c('workflows', 'Workflows needed', ['intake' => 'Application intake', 'eligibility' => 'Eligibility screening', 'scoring' => 'Scoring & reviewer assignment',
                    'rounds' => 'Multiple review rounds', 'awards' => 'Award selection & approvals', 'milestones' => 'Milestone setup & tracking', 'disbursement' => 'Disbursement approvals',
                    'supplier' => 'Direct supplier payments', 'prerelease' => 'Pre-release verification', 'midchecks' => 'Mid-milestone progress checks',
                    'audits' => 'Project manager audits', 'reporting' => 'Impact & funder reporting']),
                self::b('peopleBreak', 'People & review structure', 'Enter organisation-wide access needs, including external reviewers.'),
                self::n('staff', 'Internal users needing access', 'Program managers, administrators, finance and reporting staff.'),
                self::n('reviewers', 'External reviewers needing access', 'Across the portfolio; exclude internal users counted above.'),
                self::n('rounds', 'Typical review rounds per application', '', ['min' => 1, 'max' => 20]),
                self::n('reviewsPerApp', 'Reviewers assigned per application', '', ['min' => 1, 'max' => 1000]),
                self::s('variability', 'How similar are your program workflows?', ['same' => 'Mostly the same workflow across programs', 'shared' => 'A shared core with some program-specific steps',
                    'different' => 'Substantially different workflows for each program', 'undefined' => 'Not yet defined']),
                self::f('approvals', 'Approval structure or special rules', 'textarea', $full),
                self::b('executionBreak', 'Funding, milestones & verification', 'Shown when funding or execution workflows are selected.', $execution),
                self::n('milestones', 'Typical milestones per awardee', 'Count checkpoints for one awardee, not the whole portfolio.', $execution),
                self::n('payments', 'Disbursement transactions per reporting period', 'Include repeat and supplier payments; use your capacity reporting period.', $execution),
                self::n('verificationActions', 'Verification / audit actions per reporting period', 'Count checks, not documents; include repeat checks.', $execution),
                self::s('verificationMode', 'How is verification usually performed?', ['desk' => 'Document / desk review', 'field' => 'On-site field verification',
                    'both' => 'Both desk and field verification', 'undefined' => 'Not yet defined'], $execution),
                self::s('fieldOwner', 'Who carries out field verification?', ['own' => 'Our team', 'partner' => 'Our appointed partner', 'help' => 'We want help arranging this',
                    'na' => 'Not applicable / to confirm'], $execution),
                self::f('supplierNeeds', 'Supplier payment requirements', 'textarea', $full + self::when('workflows', ['supplier'])),
                self::f('reporting', 'Reporting and impact requirements', 'textarea', $full),
            ]],
            ['key' => 'ai', 'label' => 'AI & systems', 'fields' => [
                self::s('reviewMode', 'Preferred application review approach', ['human' => 'Human review only', 'assisted' => 'AI-assisted review with human decisions',
                    'first_pass' => 'AI-led first pass with human approval', 'explore' => 'Explore AI-led review', 'advise' => 'Please advise']),
                self::c('aiTasks', 'AI assistance you would like to explore', ['eligibility' => 'Eligibility / answer analysis', 'summaries' => 'Application summaries',
                    'scoring' => 'Scoring recommendations', 'documents' => 'Document analysis', 'ocr' => 'OCR for scanned documents', 'reports' => 'Reporting summaries'], $ai),
                self::n('aiApplications', 'Applications needing AI per reporting period', 'Use the period selected under Usual capacity; an estimate is fine.', $ai),
                self::n('documents', 'Typical documents per application', 'Include documents even if they will only be reviewed by people.'),
                self::n('pages', 'Typical pages per document', 'Helps estimate document handling and AI effort.'),
                self::s('scans', 'How often are documents scanned or photographed?', ['rarely' => 'Rarely / mostly digital text', 'some' => 'Some documents', 'most' => 'Most documents', 'unknown' => 'Unknown']),
                self::f('languages', 'Application and document languages', 'text', $full),
                self::s('aiControl', 'Preferred control when AI credits run out', ['approval' => 'Administrator approval before additional usage', 'pause' => 'Pause AI until credits are topped up',
                    'recharge' => 'Auto-recharge within an agreed limit', 'payg' => 'Continue with an agreed monthly PAYG cap', 'advise' => 'Please advise'],
                    ['hint' => 'A preference for scoping only. This does not authorise purchases; limits and rates would be agreed in the proposal.'] + $ai),
                self::b('toolsBreak', 'Existing tools & connections'),
                self::f('systems', 'Tools you use today', 'text', $full),
                self::c('integrations', 'Connections or technical needs', ['crm' => 'CRM / applicant database', 'accounting' => 'Accounting / ERP', 'payments' => 'Payment provider / bank',
                    'identity' => 'Identity verification service', 'sso' => 'Single sign-on (SSO)', 'bi' => 'BI / reporting exports', 'api' => 'API / webhooks', 'branding' => 'Custom branding or domain']),
                self::f('integrationDetails', 'System names and integration expectations', 'textarea', $full),
                self::s('migration', 'Data migration needed?', ['none' => 'No migration expected', 'active' => 'Yes — active programs only', 'history' => 'Yes — active and historical records', 'unsure' => 'Not sure yet']),
                self::n('records', 'Approximate records to migrate', 'Count application / beneficiary records, not individual fields.', self::when('migration', ['active', 'history'])),
                self::f('dataNeeds', 'Data, access or security requirements', 'textarea', $full),
            ]],
            ['key' => 'rollout', 'label' => 'Rollout & support', 'fields' => [
                self::s('readiness', 'What are you looking for?', ['broad' => 'A proposal for a broader rollout', 'pilot' => 'A focused pilot before expanding', 'scope' => 'Help defining the right scope'], $req),
                self::s('initialScope', 'Initial coverage', ['one' => 'One program', 'selected' => 'Selected programs / workflows', 'full' => 'The full organisation', 'discovery' => 'To agree in discovery'], $req),
                self::n('initialPrograms', 'Programs in the initial rollout', 'This may be smaller than your overall portfolio.'),
                self::n('initialApps', 'Applications expected in the initial rollout', 'Total over the initial rollout period below.'),
                self::n('initialMonths', 'Initial rollout / pilot period, in months', 'e.g. 3 for a three-month pilot.', ['min' => 1, 'max' => 120]),
                self::f('start', 'Target go-live date', 'date'),
                self::f('initialWorkflows', 'Priority workflows for the first phase', 'textarea', $full),
                self::f('success', 'What would make this successful?', 'textarea', $req + $full),
                self::c('support', 'Implementation & ongoing support', ['configuration' => 'Program / workflow configuration', 'migration' => 'Data preparation / migration',
                    'admin_training' => 'Administrator training', 'staff_training' => 'Reviewer / staff training', 'reporting' => 'Reporting setup',
                    'account_manager' => 'Dedicated account manager', 'launch' => 'Launch-period support']),
                self::s('response', 'Support availability needed', ['business' => 'Standard business-hours support', 'extended' => 'Extended hours around deadlines',
                    'weekend' => 'Weekend / evening coverage', 'discovery' => 'To agree in discovery']),
                self::f('supportContext', 'Time zones, training size or response expectations', 'textarea', $full),
                self::s('procurement', 'Procurement / approval stage', ['exploring' => 'Exploring options', 'business_case' => 'Building an internal business case',
                    'budget_approved' => 'Budget approved; evaluating suppliers', 'formal' => 'Formal RFP / procurement process', 'ready' => 'Ready to agree pilot scope']),
                self::f('budget', 'Indicative software budget & currency', 'text', $full + ['hint' => 'Specify platform / implementation budget, not the value of grants or capital being disbursed.']),
                self::f('constraints', 'Procurement deadlines or other constraints', 'textarea', $full),
            ]],
        ];
    }

    // ── Start a pilot (the questions of the earlier 7-step form, plus organisation type) ──────

    private static function pilot(): array
    {
        $req = ['required' => true];
        $full = ['full' => true];
        $count = ['max' => 10000000];

        return [
            ['key' => 'organization', 'label' => 'Organization', 'fields' => [
                self::f('org', 'Organization name', 'text', $req),
                self::s('orgType', 'Organization type', self::ORG_TYPES, $req),
                self::f('country', 'Country', 'text', $req),
                self::f('sector', 'Sector'),
                self::f('contact', 'Your name', 'text', $req + ['autocomplete' => 'name']),
                self::f('email', 'Work email', 'email', $req + ['autocomplete' => 'email']),
                self::f('phone', 'Phone', 'tel', ['autocomplete' => 'tel']),
                self::f('role', 'Your role in the decision'),
            ]],
            ['key' => 'program', 'label' => 'Program', 'fields' => [
                self::s('programType', 'Program type', ['accelerator' => 'Accelerator or incubator', 'impact' => 'Impact investment program', 'government' => 'Government fund',
                    'sme' => 'SME finance or loan program', 'corporate' => 'Corporate, ESG or supplier program', 'foundation' => 'Foundation or donor program', 'other' => 'Other']),
                self::n('activePrograms', 'Programs running at the same time', '', ['max' => 1000]),
                self::f('objectives', 'Program objectives', 'textarea', $full),
                self::f('start', 'Expected start date', 'date'),
                self::n('durationMonths', 'Duration (months)', '', ['min' => 1, 'max' => 120]),
            ]],
            ['key' => 'volume', 'label' => 'Volume', 'fields' => [
                self::n('applications', 'Applications expected', '', $count),
                self::n('beneficiaries', 'Beneficiaries', '', $count),
                self::n('reviewers', 'Reviewers', '', $count),
                self::n('users', 'Team members using the platform', '', $count),
                self::n('documents', 'Documents per application', '', $count),
                self::n('milestones', 'Milestones per beneficiary', '', $count),
            ]],
            ['key' => 'workflow', 'label' => 'Workflow', 'fields' => [
                self::c('workflows', 'Which steps do you need?', ['eligibility' => 'Eligibility screening', 'scoring' => 'Scoring and review', 'disbursement' => 'Disbursement of funds',
                    'supplier' => 'Payments to suppliers', 'verification' => 'Verification of evidence', 'reporting' => 'Reporting']),
                self::n('rounds', 'Review rounds', '', ['max' => 20]),
            ]],
            ['key' => 'technology', 'label' => 'Technology', 'fields' => [
                self::c('technology', 'Which of these do you need?', ['data_migration' => 'Moving existing data in', 'identity_checks' => 'Identity checks', 'payment_rails' => 'Payment rails',
                    'sso' => 'Single sign-on', 'reporting_exports' => 'Reporting exports']),
                self::f('integrations', 'Systems to connect', 'textarea', $full),
            ]],
            ['key' => 'ai', 'label' => 'AI', 'fields' => [
                self::c('aiFeatures', 'Which AI features interest you?', ['ai_reviews' => 'AI-assisted application reviews', 'document_analysis' => 'Document analysis',
                    'ocr' => 'Reading scanned documents (OCR)', 'summaries' => 'Summaries']),
                self::f('aiVolume', 'Expected AI volume', 'text', $full),
            ]],
            ['key' => 'support', 'label' => 'Support', 'fields' => [
                self::c('support', 'Which support do you need?', ['training' => 'Training', 'implementation_support' => 'Implementation support',
                    'dedicated_account_management' => 'Dedicated account management']),
                self::f('responseExpectation', 'Response time you expect', 'text', $full),
                self::f('notes', 'Anything else we should know', 'textarea', $full),
            ]],
        ];
    }
}
