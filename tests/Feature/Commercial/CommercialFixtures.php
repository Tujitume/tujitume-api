<?php

namespace Tests\Feature\Commercial;

use App\Models\Admin;
use App\Modules\Commercial\Credits\AllotmentService;
use App\Modules\Commercial\Models\ActionType;
use App\Modules\Commercial\Models\BundleOption;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Policy;
use App\Modules\Commercial\Models\RateCard;
use App\Modules\Commercial\Models\StaffRate;
use App\Modules\Commercial\Money\Fx;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use App\Modules\Commercial\Pricing\PricingCalculator;
use App\Modules\Commercial\Support\StaffAccess;
use Illuminate\Support\Facades\Hash;

/** Shared commercial fixtures (used by CommercialTestCase and by AI pipeline tests on AiReviewTestCase). */
trait CommercialFixtures
{
    protected function enableCommercial(string $enforcement = 'off'): void
    {
        // Four-eyes rules unless a test turns one-admin mode on (the default in production)
        config(['commercial.enabled' => true, 'commercial.metering' => true, 'commercial.enforcement' => $enforcement, 'commercial.single_admin' => false]);
        CommercialNotifier::$sent = [];
        if (! \App\Modules\Commercial\Models\FxRate::exists()) app(Fx::class)->store('129', 'test');
    }

    /** An approved, active policy with test values (the real values are the requester's to set). */
    protected function activePolicy(array $values = []): Policy
    {
        Policy::query()->update(['status' => 'retired']);

        return Policy::create(array_merge([
            'version' => (int) Policy::max('version') + 1, 'status' => 'active',
            'prepaid_factor' => '2.0000', 'payg_factor' => '2.2500', 'volume_factor_min' => '1.7500', 'volume_factor_max' => '2.0000',
            'credit_value' => '1.0000', 'min_subscription_minor' => ['USD' => 100000], 'min_gross_margin_pct' => '50.00',
            'impl_target_margin_pct' => '40.00', 'contingency_pct' => '10.00', 'max_pilot_discount_months' => 6,
            'alert_thresholds' => [70, 85, 100], 'default_control' => 'admin_approval', 'reservation_ttl_minutes' => 30,
            'charge_policy' => ['retry' => false, 'failure' => false, 'internal_test' => false, 'system' => false],
            'price_rounding_increment_minor' => 100, 'default_credit_validity_days' => 30, 'activated_at' => now(),
        ], $values));
    }

    /** Reference loaded cost per review = 1.00 → 2 credits per review at ×2.00. */
    protected function activeRateCard(array $refs = ['application_review' => 1000000], ?Policy $policy = null): RateCard
    {
        foreach ($refs as $key => $micros) ActionType::where('key', $key)->update(['reference_loaded_cost_micros' => $micros]);
        $policy ??= Policy::where('status', 'active')->first() ?? $this->activePolicy();
        RateCard::query()->update(['status' => 'retired']);
        $card = RateCard::create(['version' => (int) RateCard::max('version') + 1, 'status' => 'active', 'policy_id' => $policy->id, 'activated_at' => now()]);
        foreach ($refs as $key => $micros) {
            $card->lines()->create(['action_type' => $key, 'reference_loaded_cost_micros' => $micros, 'factor_used' => $policy->prepaid_factor,
                'credits_per_unit' => PricingCalculator::creditsPerUnit($micros, (string) $policy->prepaid_factor, (string) $policy->credit_value)]);
        }

        return $card->load('lines');
    }

    protected function staffRates(): void
    {
        StaffRate::create(['role' => 'implementation', 'hourly_cost_micros' => 50000000, 'currency' => 'USD', 'effective_from' => '2026-01-01']);
        StaffRate::create(['role' => 'support', 'hourly_cost_micros' => 30000000, 'currency' => 'USD', 'effective_from' => '2026-01-01']);
    }

    protected function staff(array $permissions = ['manage'], ?string $email = null): Admin
    {
        $admin = Admin::create(['name' => 'Staff '.uniqid(), 'email' => $email ?? uniqid('staff').'@tujitume.test', 'password' => Hash::make('secret')]);
        foreach ($permissions as $p) StaffAccess::assign($admin->id, $p);

        return $admin;
    }

    protected function actingAsStaff(Admin $admin): static
    {
        return $this->actingAs($admin, 'admin');
    }

    /**
     * An active contract for $this->organization with included credits allotted for the current period.
     * Golden defaults: subscription 1,500/month, implementation 2,500, 200 included credits, admin approval.
     */
    protected function activeContract(array $overrides = [], bool $allot = true): Contract
    {
        $policy = Policy::where('status', 'active')->first() ?? $this->activePolicy();
        $card = RateCard::where('status', 'active')->first() ?? $this->activeRateCard();
        $contract = Contract::create(array_merge([
            'organization_id' => $this->organization->id, 'plan_code' => 'custom', 'status' => 'active', 'start_date' => now()->toDateString(),
            'end_date' => now()->addMonths(6)->toDateString(), 'billing_period' => 'monthly', 'subscription_minor' => 150000,
            'implementation_fee_minor' => 250000, 'currency' => 'USD', 'control_mode' => 'admin_approval',
            'credit_terms' => ['included_credits_per_period' => '200', 'usage_period' => 'monthly', 'rollover' => false, 'validity_days' => 31],
            'policy_id' => $policy->id, 'policy_version' => $policy->version, 'rate_card_id' => $card->id, 'rate_card_version' => $card->version,
            'billing_email' => 'billing@example.org', 'review_due_at' => now()->addDays(60)->toDateString(),
            'next_invoice_date' => now()->addMonth()->toDateString(), 'launched_at' => now(),
        ], $overrides));
        if ($allot) app(AllotmentService::class)->allotIncluded($contract);

        return $contract->fresh();
    }

    protected function bundleOption(Contract $contract, string $credits = '200', int $priceMinor = 20000, ?int $days = 90): BundleOption
    {
        return BundleOption::create(['contract_id' => $contract->id, 'name' => "{$credits} credits", 'credits' => $credits, 'price_minor' => $priceMinor,
            'currency' => 'USD', 'factor' => '2.0000', 'validity_days' => $days, 'active' => true]);
    }

    /** Keys and values that must never reach a customer. */
    protected function assertNoInternalData(mixed $json): void
    {
        $text = strtolower(is_string($json) ? $json : json_encode($json));
        foreach (['cost_micros', 'loaded_cost', 'direct_cost', '"factor"', 'factor_used', 'margin', 'markup', 'reference_loaded', 'calculator_snapshot',
            'cost_components', 'unit_cost', '"provider"', 'groq', 'openrouter', 'gpt-', 'policy_version', 'violations'] as $needle) {
            \PHPUnit\Framework\Assert::assertStringNotContainsString($needle, $text, "Customer output contains internal data: {$needle}");
        }
    }
}
