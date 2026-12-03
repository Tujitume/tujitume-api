<?php

namespace App\Modules\Commercial\Intake;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\DemoRequest;
use App\Models\Organizations\Organization;
use App\Models\Programs\Program;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Money\Dec;
use Illuminate\Support\Facades\DB;

/**
 * Starting answers for the private form, from what Tujitume already knows: the account and organization, the basic website
 * form, the customer's answers in the other form, and (for organizations already working here) their own activity.
 * Everything stays editable; a value that is not known is simply left blank.
 */
final class RequestPrefill
{
    /** organization type of the account => organization type of the form ("other" is the default, so it says nothing) */
    private const ORG_TYPE = ['foundation' => 'foundation', 'ngo' => 'ngo', 'government' => 'government', 'company' => 'corporate', 'cooperative' => 'financial'];

    /** organization type of the form => organization type of the account */
    public const TO_ORGANIZATION = ['foundation' => 'foundation', 'ngo' => 'ngo', 'government' => 'government', 'corporate' => 'company', 'financial' => 'cooperative'];

    /** program type picked on the website => [pilot "Program type", proposal "Types of programs"] */
    private const INDUSTRY = [
        'grants' => ['foundation', 'grants'], 'sacco-housing' => ['other', 'loans'], 'sme-finance' => ['sme', 'loans'], 'impact-investment' => ['impact', 'investment'],
        'accelerator-incubator-programs' => ['accelerator', 'accelerator'], 'government-public-programs' => ['government', 'community'],
        'development-programs' => ['foundation', 'community'], 'community-development' => ['foundation', 'community'], 'corporate-csr-esg-programs' => ['corporate', 'community'],
        'cooperative-programs' => ['other', 'loans'], 'diaspora-construction' => ['other', 'other'], 'housing-real-estate' => ['other', 'other'],
        'construction-project-delivery' => ['other', 'other'], 'other' => ['other', 'other'],
    ];

    private const COUNTRIES = ['KE' => 'Kenya', 'UG' => 'Uganda', 'TZ' => 'Tanzania', 'RW' => 'Rwanda', 'ET' => 'Ethiopia', 'NG' => 'Nigeria', 'GH' => 'Ghana', 'ZA' => 'South Africa',
        'ZM' => 'Zambia', 'MW' => 'Malawi', 'SO' => 'Somalia', 'SS' => 'South Sudan', 'BI' => 'Burundi', 'CD' => 'DR Congo', 'MZ' => 'Mozambique', 'ZW' => 'Zimbabwe'];

    /** pilot workflow => proposal workflow */
    private const WORKFLOWS = ['eligibility' => 'eligibility', 'scoring' => 'scoring', 'disbursement' => 'disbursement', 'supplier' => 'supplier', 'verification' => 'prerelease', 'reporting' => 'reporting'];

    /**
     * @param ?Lead $lead  the request being filled in
     * @param ?Lead $other the customer's newest other request (either form)
     * @param ?Lead $website the customer's newest request that began on the website (either form)
     */
    public function for(string $type, User $user, ?Organization $org, ?Lead $lead, ?Lead $other = null, ?Lead $website = null): array
    {
        $a = [];
        $fill = function (array $values) use (&$a) {
            foreach ($values as $id => $v) if (! isset($a[$id]) && $v !== null && $v !== '' && $v !== []) $a[$id] = $v;
        };
        $fill($this->identity($user, $org, $lead, $other, $website));
        $fill($this->website($type, $lead));
        if ($other) $fill($this->earlier($type, RequestBrief::of($other)));
        if ($website) $fill($this->website($type, $website));
        if ($org && ! $org->is_trial) $fill($this->activity($type, $org, $user));
        // A date that has passed is not a plan any more
        if (isset($a['start']) && $a['start'] < now()->toDateString()) unset($a['start']);

        return RequestForm::clean($type, $a);
    }

    private function identity(User $user, ?Organization $org, ?Lead $lead, ?Lead $other, ?Lead $website): array
    {
        $countries = array_values(array_filter((array) ($org?->operating_countries ?? []), 'is_string'));
        $country = $countries[0] ?? $this->country($org?->country) ?? $this->country($user->country) ?? $lead?->country ?? $other?->country ?? $this->timezoneCountry($lead) ?? $this->timezoneCountry($website);
        $regions = array_slice($countries, 1);
        if (! $regions) $regions = array_values(array_filter((array) ($org?->target_regions ?? []), 'is_string'));
        $sectors = array_values(array_filter((array) ($org?->focus_sectors ?? []), 'is_string'));

        return [
            'org' => $org?->display_name ?: ($org?->name ?: $lead?->org_name),
            'orgType' => self::ORG_TYPE[$org?->organization_type ?? ''] ?? null,
            'country' => $country,
            'regions' => implode(', ', $regions),
            'sector' => $lead?->sector ?: ($org?->sector ?: ($sectors ? implode(', ', $sectors) : $other?->sector)),
            'contact' => trim($user->first_name.' '.$user->last_name) ?: $lead?->contact_name,
            'email' => $user->email,
            'phone' => $user->phone ?: ($lead?->contact_phone ?: $other?->contact_phone),
            'role' => $lead?->contact_role ?: $other?->contact_role,
        ];
    }

    /** The basic form on the home page. */
    private function website(string $type, ?Lead $lead): array
    {
        $r = $lead?->demo_request_id ? DemoRequest::with('programIndustry')->find($lead->demo_request_id) : null;
        $industry = self::INDUSTRY[$r?->programIndustry?->url ?? ''] ?? null;
        $needs = trim((string) ($r?->notes ?? $lead?->notes));

        return $type === 'pilot'
            ? ['programType' => $industry[0] ?? null, 'objectives' => $needs]
            : ['programTypes' => $industry ? [$industry[1]] : [], 'problem' => $needs];
    }

    /** Answers the customer already gave in this or the other form. */
    private function earlier(string $type, RequestBrief $b): array
    {
        if ($b->isEmpty() && ! $b->get('orgType')) return [];
        if ($b->type === $type) return $b->answers;
        $g = fn (string $id) => $b->get($id);
        $same = array_intersect_key($b->answers, array_flip(['org', 'orgType', 'country', 'sector', 'contact', 'email', 'role', 'reviewers', 'rounds', 'documents', 'start']));
        $map = fn (array $codes, array $table) => array_values(array_unique(array_filter(array_map(fn ($c) => $table[$c] ?? null, $codes))));

        if ($type === 'proposal') {
            $technology = (array) $g('technology');

            return $same + [
                'problem' => $g('objectives'), 'initialPrograms' => $g('activePrograms'), 'initialApps' => $g('applications'), 'initialMonths' => $g('durationMonths'),
                'staff' => $g('users'), 'milestones' => $g('milestones'), 'activeBeneficiaries' => $g('beneficiaries'),
                'workflows' => $map((array) $g('workflows'), self::WORKFLOWS),
                'integrations' => $map($technology, ['identity_checks' => 'identity', 'sso' => 'sso', 'reporting_exports' => 'bi', 'payment_rails' => 'payments']),
                'integrationDetails' => $g('integrations'), 'migration' => in_array('data_migration', $technology, true) ? 'active' : null,
                'reviewMode' => $b->wantsAi() ? 'assisted' : null,
                'aiTasks' => $map((array) $g('aiFeatures'), ['document_analysis' => 'documents', 'ocr' => 'ocr', 'summaries' => 'summaries']),
                'support' => $map((array) $g('support'), ['training' => 'staff_training', 'implementation_support' => 'configuration', 'dedicated_account_management' => 'account_manager']),
                'supportContext' => $g('responseExpectation'), 'constraints' => $g('notes'),
            ];
        }

        $features = $map((array) $g('aiTasks'), ['documents' => 'document_analysis', 'ocr' => 'ocr', 'summaries' => 'summaries']);

        return $same + [
            'objectives' => $g('success') ?? $g('problem'), 'activePrograms' => $g('initialPrograms'), 'applications' => $g('initialApps'), 'durationMonths' => $g('initialMonths'),
            'users' => $g('staff'), 'milestones' => $g('milestones'), 'workflows' => $map((array) $g('workflows'), array_flip(self::WORKFLOWS)),
            'technology' => array_values(array_filter(array_merge($map((array) $g('integrations'), ['identity' => 'identity_checks', 'sso' => 'sso', 'bi' => 'reporting_exports', 'payments' => 'payment_rails']),
                [$b->migration() ? 'data_migration' : null]))),
            'integrations' => $g('integrationDetails'), 'aiFeatures' => $b->wantsAi() ? array_merge(['ai_reviews'], $features) : $features,
            'support' => $map((array) $g('support'), ['admin_training' => 'training', 'staff_training' => 'training', 'configuration' => 'implementation_support', 'account_manager' => 'dedicated_account_management']),
            'responseExpectation' => $g('supportContext'), 'notes' => $g('constraints'),
        ];
    }

    /** What the organization already does on Tujitume (last 12 months). Nothing for a new organization. */
    private function activity(string $type, Organization $org, User $user): array
    {
        $programs = Program::ofOrganization($user)->where('status', '!=', 'draft')->get(['id', 'total_rounds', 'status', 'created_at']);
        if ($programs->isEmpty()) return [];
        $ids = $programs->pluck('id');
        $since = now()->subMonthsNoOverflow(12);
        $team = OrganizationUserRole::where('organization_id', $org->id)->where('status', 'active')->distinct()->count('user_id');
        $reviewers = DB::table('round_reviewers')->join('program_rounds', 'program_rounds.id', '=', 'round_reviewers.round_id')->whereIn('program_rounds.program_id', $ids)
            ->where('round_reviewers.reviewer_type', 'external')->distinct()->count('round_reviewers.user_id');
        $rounds = max(1, (int) round((float) $programs->avg('total_rounds')));
        $open = $programs->whereNotIn('status', ['closed', 'completed', 'archived', 'cancelled'])->count();
        $common = ['reviewers' => $reviewers ?: null, 'rounds' => $rounds];
        if ($type === 'pilot') return $common + ['users' => $team ?: null, 'activePrograms' => $open ?: null];

        $month = DB::getDriverName() === 'sqlite' ? "strftime('%Y-%m', created_at)" : "DATE_FORMAT(created_at, '%Y-%m')";
        $byMonth = DB::table('program_applications')->whereIn('program_id', $ids)->where('status', '!=', 'draft')->where('created_at', '>=', $since)
            ->selectRaw("{$month} as m, count(*) as n")->groupBy('m')->pluck('n', 'm');
        $applications = (int) $byMonth->sum();
        $awards = DB::table('program_applications')->whereIn('program_id', $ids)->whereIn('status', ['approved', 'awarded'])->where('created_at', '>=', $since)->count();

        return $common + array_filter([
            'staff' => $team, 'period' => $applications ? '12m' : null, 'basis' => $applications ? 'actual' : null, 'periodNote' => $applications ? 'From your activity on Tujitume in the last 12 months' : null,
            'programs' => $programs->count(), 'concurrent' => $open, 'applications' => $applications, 'awards' => $awards, 'peakMonth' => $applications ? (int) $byMonth->max() : null,
        ]);
    }

    /** The country of the time zone their browser sent with the basic form ("Africa/Nairobi" => Kenya). */
    private function timezoneCountry(?Lead $lead): ?string
    {
        $zone = $lead?->demo_request_id ? DemoRequest::whereKey($lead->demo_request_id)->value('timezone') : null;
        if (! $zone) return null;
        try {
            $code = (new \DateTimeZone($zone))->getLocation()['country_code'] ?? '';
        } catch (\Throwable $e) {
            return null;
        }

        return preg_match('/^[A-Z]{2}$/', $code) ? $this->country($code) : null;
    }

    private function country(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') return null;
        if (! preg_match('/^[A-Za-z]{2}$/', $value)) return $value;
        $code = strtoupper($value);
        $name = self::COUNTRIES[$code] ?? (class_exists(\Locale::class) ? \Locale::getDisplayRegion('-'.$code, 'en') : null);

        return $name && $name !== $code ? $name : null;
    }
}
