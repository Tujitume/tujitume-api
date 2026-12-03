<?php

namespace App\Modules\Commercial\Intake;

use App\Modules\Commercial\Costing\CostCatalog;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\Scope;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Micros;
use App\Modules\Commercial\Money\Money;
use App\Modules\Commercial\Policy\Guardrails;
use App\Modules\Commercial\Policy\PricingPolicy;
use App\Modules\Commercial\Pricing\PricingCalculator;
use App\Modules\Commercial\Pricing\ProposalBuilder;
use Carbon\Carbon;

/**
 * The calculator filled in for a request: hours, capacity, credits, dates and control come from the customer's answers,
 * the scope and config('commercial.estimates'); prices are the calculator's own recommendations from the approved policy,
 * staff rates and reference costs (no price is invented here). Staff change any value and calculate again.
 */
final class CalculatorDefaults
{
    public const REVIEW = 'application_review';

    /** Values that follow the recommendations until staff set them */
    public const AUTO = ['implementation_fee', 'subscription', 'included_credits', 'bundle', 'cap'];

    public function __construct(
        private PricingCalculator $calculator = new PricingCalculator(),
        private AutoScope $scopes = new AutoScope(),
    ) {
    }

    /** @return array{input:array, output:array, assumptions:string[], missing:array<int,array{code:string,message:string}>} */
    public function for(Lead $lead): array
    {
        $b = RequestBrief::of($lead);
        // No scope yet (the form was not sent): the one that would be written from what is known
        $scope = $lead->latestScope() ?? new Scope($this->scopes->build($lead));
        $policy = PricingPolicy::forCalculator();
        $assumptions = [];

        [$start, $end] = $this->dates($b, $assumptions);
        $volumes = $this->reviewVolumes($b, $scope);
        $input = [
            'lead_id' => $lead->id, 'currency' => 'USD', 'billing_period' => 'monthly', 'pilot_start' => $start->toDateString(), 'pilot_end' => $end->toDateString(),
            'implementation' => ['hours' => [['role' => self::role('implementation'), 'hours' => $this->implementationHours($b, $assumptions)]]],
            'implementation_fee_minor' => null,
            'subscription' => [
                'proposed_minor' => null, 'pilot_minor' => null, 'discount_expiry_date' => null, 'pilot_start' => $start->toDateString(), 'included_credits' => '0',
                'support_hours_per_month' => [['role' => self::role('support'), 'hours' => $this->supportHours($b, $assumptions)]],
                'drivers' => $this->drivers($b),
            ],
            'bundles' => [], 'control_mode' => $scope->ai_control_preference ?: ($b->control() ?? $policy->defaultControl()), 'monthly_cap_minor' => null,
            'credit_terms' => ['usage_period' => 'monthly', 'rollover' => false, 'validity_days' => max(31, (int) ($policy->defaultCreditValidityDays() ?? config('commercial.estimates.credit_validity_days', 30)))],
            'ai' => ['scenarios' => $volumes], 'custom_development' => [], 'integrations' => [],
            'review_after_days' => (int) config('commercial.contracts.review_after_days.default', 60),
            'valid_until' => ProposalBuilder::validUntil(), 'concessions' => [], 'commitment' => null,
            'content' => ['capacity' => $this->capacity($b), 'support_level' => $this->supportLevel($b)],
        ];
        foreach ($scope->custom_development_items ?? [] as $i) {
            $hours = (string) ($i['hours'] ?? '0');
            $input['custom_development'][] = ['description' => (string) ($i['description'] ?? ''), 'price_minor' => $this->hoursPrice($hours, $policy)];
            $assumptions[] = 'Custom development "'.($i['description'] ?? '').'": '.(Dec::cmp(Dec::input($hours), 0) > 0 ? "{$hours} hours, priced as its own line." : 'enter its price.');
        }
        foreach ($this->scopes->pricedIntegrations($b) as $code => $description) {
            $hours = (string) config("commercial.estimates.integration_hours.{$code}", 0);
            $input['integrations'][] = ['description' => $description, 'price_minor' => $this->hoursPrice($hours, $policy)];
            $assumptions[] = "Integration \"{$description}\": {$hours} hours, priced as its own line.";
        }

        $input['auto'] = self::AUTO;
        [$input, $out] = $this->recalculate($input, self::AUTO, $assumptions);
        if ($out['implementation']['recommended_minor'] !== null) $assumptions[] = 'Implementation fee: the recommended price for the estimated hours ('.Money::minor($out['implementation']['recommended_minor'])->format().').';
        if ($out['subscription']['recommended_floor_minor'] !== null) $assumptions[] = 'Subscription: the lowest price that keeps the policy margin ('.Money::minor($out['subscription']['recommended_floor_minor'])->format().' per month).';

        return ['input' => $input, 'output' => $out, 'assumptions' => $assumptions, 'missing' => $this->missing($out, $b)];
    }

    /**
     * Calculates again: the values in $auto follow the recommendations, everything else stays as staff set it.
     *
     * @return array{0:array,1:array} [input, output]
     */
    public function recalculate(array $input, array $auto, array &$assumptions = []): array
    {
        $policy = PricingPolicy::forCalculator($input['policy_id'] ?? null);
        if ($auto) {
            // First pass: what the policy recommends; second pass: those values as the prices
            $this->fillCredits($input, $this->calculator->run($input), $policy, $auto, $assumptions);
            $out = $this->calculator->run($input);
            if (in_array('implementation_fee', $auto, true)) $input['implementation_fee_minor'] = $out['implementation']['recommended_minor'];
            if (in_array('subscription', $auto, true)) $input['subscription']['proposed_minor'] = $out['subscription']['recommended_floor_minor'];
        }

        return [$input, $this->calculator->run($input)];
    }

    /** A saved calculation opened again: what staff set is kept, dates that have passed are planned again. */
    public function reopen(array $defaults, array $saved): array
    {
        // The scope's custom work is read again when it is saved
        unset($saved['scope_custom_items']);
        $input = array_merge($defaults, ['auto' => []], $saved);
        $today = Carbon::today()->toDateString();
        if (($input['valid_until'] ?? '') < $today) $input['valid_until'] = $defaults['valid_until'];
        if (($input['pilot_start'] ?? null) && $input['pilot_start'] < $today && ($input['content']['renewal_of_contract'] ?? null) === null) {
            foreach (['pilot_start', 'pilot_end'] as $k) $input[$k] = $defaults[$k];
            $input['subscription']['pilot_start'] = $defaults['pilot_start'];
        }
        if (($input['subscription']['discount_expiry_date'] ?? null) && $input['subscription']['discount_expiry_date'] < $today) $input['subscription']['discount_expiry_date'] = null;

        return $input;
    }

    /** What has to be set once in Pricing settings before any price can be recommended. */
    private function missing(array $out, RequestBrief $b): array
    {
        $m = [];
        if ($out['policy']['missing']) $m[] = ['code' => 'policy_values_missing', 'message' => ucfirst(PricingPolicy::forCalculator($out['policy']['id'])->missingText())];
        elseif ($out['policy']['status'] !== 'active') $m[] = ['code' => 'policy_not_active', 'message' => 'Press "Save and use"'];
        $hours = ['implementation' => 'setup work', 'support' => 'support'];
        $roles = array_filter($hours, fn ($label, $kind) => in_array(self::role($kind), array_merge($out['implementation']['unknown_roles'], $out['subscription']['support_unknown_roles']), true), ARRAY_FILTER_USE_BOTH);
        if ($roles) $m[] = ['code' => 'staff_rate_missing', 'message' => 'What one hour of '.implode(' and one hour of ', $roles).' costs'];
        $line = collect($out['credits']['rate_lines'])->firstWhere('action_type', self::REVIEW);
        if ($b->wantsAi() && ($line['credits_per_unit'] ?? null) === null) $m[] = ['code' => 'reference_cost_missing', 'message' => 'What one application review costs'];

        return $m;
    }

    private function dates(RequestBrief $b, array &$assumptions): array
    {
        $earliest = Carbon::today()->addDays((int) config('commercial.estimates.start_in_days', 14));
        $wanted = $b->get('start') ? Carbon::parse($b->get('start')) : null;
        $start = $wanted && $wanted->gte(Carbon::today()) ? $wanted : $earliest;
        $months = $b->termMonths();
        $assumptions[] = ($wanted && $wanted->gte(Carbon::today()) ? 'Start: the date the customer asked for' : 'Start: '.config('commercial.estimates.start_in_days', 14).' days from today').", {$months} months.";

        return [$start->copy(), $start->copy()->addMonthsNoOverflow($months)->subDay()];
    }

    private function implementationHours(RequestBrief $b, array &$assumptions): string
    {
        $e = config('commercial.estimates.implementation_hours', []);
        $h = fn (string $k) => (int) ($e[$k] ?? 0);
        $programs = min($b->programs(), max(1, $h('max_programs') ?: 10));
        $parts = ['base setup' => $h('base'), "{$programs} program(s)" => $programs * $h('per_program'),
            count((array) $b->get('workflows', [])).' workflow(s)' => count((array) $b->get('workflows', [])) * $h('per_workflow'),
            'extra review rounds' => max(0, $b->rounds() - 1) * $h('per_extra_round'), 'training' => $b->needsTraining() ? $h('training') : 0,
            'reporting' => $b->needsReporting() ? $h('reporting') : 0, 'field verification' => $b->needsFieldVerification() ? $h('field_verification') : 0,
            'data migration' => match ($b->migration()) { 'history' => $h('migration_history'), 'active' => $h('migration_active'), default => 0 }];
        $total = array_sum($parts);
        if ($b->get('variability') === 'different') {
            $total = Dec::ceilInt(Dec::mul($total, Dec::input($e['varied_workflows_factor'] ?? '1.5')));
            $parts['different workflows per program'] = 'x'.($e['varied_workflows_factor'] ?? '1.5');
        }
        $assumptions[] = "Implementation {$total} hours: ".implode(', ', array_map(fn ($k, $v) => "{$k} {$v}", array_keys(array_filter($parts)), array_filter($parts))).'.';

        return (string) $total;
    }

    private function supportHours(RequestBrief $b, array &$assumptions): string
    {
        $e = config('commercial.estimates.support_hours', []);
        $h = fn (string $k) => (int) ($e[$k] ?? 0);
        $parts = ['base' => $h('base'), 'account manager' => $b->needsAccountManager() ? $h('account_manager') : 0, 'launch support' => $b->has('support', 'launch') ? $h('launch') : 0,
            'extended hours' => $b->get('response') === 'extended' ? $h('extended') : 0, 'weekend cover' => $b->get('response') === 'weekend' ? $h('weekend') : 0];
        $total = array_sum($parts);
        $assumptions[] = "Support {$total} hours per month: ".implode(', ', array_map(fn ($k, $v) => "{$k} {$v}", array_keys(array_filter($parts)), array_filter($parts))).'.';

        return (string) $total;
    }

    /** Capacity this customer adds, for its share of the platform cost. */
    private function drivers(RequestBrief $b): array
    {
        $apps = (int) $b->applicationsPerMonth() * $b->termMonths();

        return ['applications' => $apps, 'documents' => $apps * ($b->documentsPerApplication() ?? (int) config('commercial.estimates.documents_per_application', 3)),
            'users' => $b->internalUsers() + $b->reviewers(), 'programs' => $b->programs()];
    }

    /** Scope volumes (edited by staff or not) per scenario, else the customer's own numbers. */
    private function reviewVolumes(RequestBrief $b, Scope $scope): array
    {
        $source = ! empty($scope->volumes) ? $scope->volumes : $this->scopes->volumes($b);
        $out = [];
        foreach (['normal', 'high', 'exceptional'] as $s) if (! empty($source[$s]['ai_actions'])) $out[$s] = $source[$s]['ai_actions'];

        return $out;
    }

    /** Included credits (a normal month), one bundle (a busy month) and the pay-as-you-go cap (an exceptional month). */
    private function fillCredits(array &$input, array $out, PricingPolicy $policy, array $auto, array &$assumptions): void
    {
        $is = fn (string $key) => in_array($key, $auto, true);
        $payg = ($input['control_mode'] ?? null) === 'capped_payg';
        if ($is('cap') && ! $payg) $input['monthly_cap_minor'] = null;
        $normal = $out['scenarios']['normal']['credits_needed'] ?? null;
        if ($normal === null || Dec::cmp($normal, 0) <= 0) {
            if ($is('included_credits')) $input['subscription']['included_credits'] = '0';
            if ($is('bundle')) $input['bundles'] = [];
            $assumptions[] = ! empty($input['ai']['scenarios']) ? 'Included AI credits: 0 until the reference cost of an AI review is set.' : 'No AI review requested: no AI credits included.';

            return;
        }
        $e = config('commercial.estimates');
        if ($is('included_credits')) $input['subscription']['included_credits'] = self::up($normal, (int) ($e['included_credits_step'] ?? 10));
        $included = Dec::input($input['subscription']['included_credits'] ?? '0');
        $high = $out['scenarios']['high']['credits_needed'] ?? $normal;
        $over = Dec::cmp($high, $included) > 0 ? Dec::sub($high, $included) : $included;
        if ($is('bundle')) {
            $bundle = self::up($over, (int) ($e['bundle_credits_step'] ?? 50));
            $input['bundles'] = [['name' => Dec::group($bundle).' credits', 'credits' => $bundle, 'factor' => Dec::fixed($policy->prepaidFactor(), 2), 'validity_days' => $policy->defaultCreditValidityDays() ?? (int) ($e['credit_validity_days'] ?? 30)]];
            $reviews = $input['ai']['scenarios']['normal'][self::REVIEW] ?? null;
            $assumptions[] = 'Included AI credits: '.Dec::trim($included).' per month'.($reviews ? ", enough for about {$reviews} AI reviews in a normal month" : '').". Extra credits: a {$bundle}-credit bundle (a busy month).";
        }
        if ($is('cap') && $payg) {
            $exceptional = $out['scenarios']['exceptional']['credits_needed'] ?? $high;
            $extra = Dec::cmp($exceptional, $included) > 0 ? Dec::sub($exceptional, $included) : $over;
            $cap = Money::ofDecimal(Dec::mul($extra, $out['credits']['payg_price_per_credit']))->ceilTo(max(1, (int) ($e['cap_step_minor'] ?? 1000)));
            $input['monthly_cap_minor'] = max($cap->minor, (int) ($e['cap_step_minor'] ?? 1000));
            $assumptions[] = 'Monthly pay-as-you-go cap: the extra credits of an exceptional month ('.Money::minor($input['monthly_cap_minor'])->format().').';
        }
    }

    /** Hours at the implementation rate, with contingency and the implementation margin of the policy (0 while those are not set). */
    private function hoursPrice(string $hours, PricingPolicy $policy): int
    {
        $rate = app(CostCatalog::class)->staffRate(self::role('implementation'));
        if (! $rate || $policy->implTargetMarginPct() === null || $policy->contingencyPct() === null || Dec::cmp(Dec::input($hours), 0) <= 0) return 0;
        $cost = Dec::mul(Micros::of((int) $rate->hourly_cost_micros)->multiply($hours)->value, Dec::add(1, Dec::div($policy->contingencyPct(), 100)));

        return Micros::of(Dec::toInt(Guardrails::priceForMargin($cost, $policy->implTargetMarginPct())))->toMoney()->ceilTo($policy->roundingIncrementMinor())->minor;
    }

    /** The staff role behind a kind of hours: the configured name, else one with a similar name that has a rate. */
    public static function role(string $kind): string
    {
        $wanted = (string) config("commercial.estimates.roles.{$kind}", $kind);
        $roles = app(CostCatalog::class)->staffRoles();
        if ($roles->contains($wanted)) return $wanted;

        return (string) ($roles->first(fn ($r) => str_contains(strtolower($r), substr(strtolower($wanted), 0, 7))) ?? $wanted);
    }

    private function capacity(RequestBrief $b): string
    {
        $apps = $b->applicationsPerMonth();
        $parts = [$b->programs() === 1 ? '1 program' : $b->programs().' programs'];
        if ($apps !== null) $parts[] = 'about '.Dec::group((string) $apps).' applications per month';
        if ($b->internalUsers()) $parts[] = $b->internalUsers().' team members';
        if ($b->reviewers()) $parts[] = $b->reviewers().' reviewers';

        return implode(', ', $parts);
    }

    private function supportLevel(RequestBrief $b): string
    {
        $level = match ($b->get('response')) {
            'extended' => 'Standard support, with extended hours around deadlines', 'weekend' => 'Standard support, with weekend and evening coverage', default => 'Standard support during business hours',
        };

        return $b->needsAccountManager() ? $level.', with a dedicated account manager' : $level;
    }

    /** Up to a whole number of steps. */
    private static function up(string $value, int $step): string
    {
        $step = max(1, $step);

        return (string) (Dec::ceilInt(Dec::div($value, $step)) * $step);
    }
}
