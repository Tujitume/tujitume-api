<?php

use App\Modules\Commercial\Pricing\PricingCalculator;
use App\Modules\Commercial\Pricing\ViolationChecker;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

/** Appendix A worked example. These numbers are for understanding only, not approved prices. */
function cmGoldenInput(array $override = []): array
{
    return array_replace_recursive([
        'currency' => 'USD',
        'cost_components' => ['direct_provider' => '60.00', 'ocr_document_tools' => '15.00', 'retries_storage_monitoring' => '10.00', 'billing_support' => '15.00'],
        'implementation_fee_minor' => 250000,
        'subscription' => ['proposed_minor' => 150000, 'included_credits' => '200'],
        'bundles' => [['name' => '200 credits', 'credits' => '200', 'factor' => '2.00']],
        'control_mode' => 'admin_approval',
    ], $override);
}

beforeEach(function () {
    $this->activePolicy();
    $this->out = app(PricingCalculator::class)->run(cmGoldenInput());
});

it('reproduces the fully loaded cost 60 + 15 + 10 + 15 = 100.00', function () {
    expect($this->out['unit_economics']['loaded_cost'])->toBe('100.00')
        ->and($this->out['unit_economics']['components_micros'])->toBe([
            'direct_provider' => 60000000, 'ocr_document_tools' => 15000000, 'retries_storage_monitoring' => 10000000, 'billing_support' => 15000000,
        ]);
});

it('prices prepaid at ×2.00 = 200.00, profit 100.00, margin 50.0%', function () {
    $u = $this->out['unit_economics'];
    expect($u['prepaid_price'])->toBe('200.00')->and($u['prepaid_profit'])->toBe('100.00')
        ->and($u['prepaid_margin_pct'])->toBe('50.0')->and($u['prepaid_markup_pct'])->toBe('100.0');
});

it('prices PAYG at ×2.25 = 225.00, profit 125.00, margin 55.6%', function () {
    $u = $this->out['unit_economics'];
    expect($u['payg_price'])->toBe('225.00')->and($u['payg_profit'])->toBe('125.00')
        ->and($u['payg_margin_pct'])->toBe('55.6')->and($u['payg_markup_pct'])->toBe('125.0');
});

it('turns loaded cost 100 into 200 credits; a 200-credit bundle costs 200; the same usage as PAYG bills 225 (1.125/credit)', function () {
    expect($this->out['unit_economics']['credits_consumed'])->toBe('200.0000')
        ->and($this->out['bundles'][0]['price_minor'])->toBe(20000)
        ->and($this->out['credits']['payg_price_per_credit'])->toBe('1.1250')
        ->and($this->out['unit_economics']['payg_amount'])->toBe('225.00');
});

it('prices a volume bundle at ×1.75 at 0.875 per credit and requires a commitment and approval', function () {
    $out = app(PricingCalculator::class)->run(cmGoldenInput(['bundles' => [['name' => 'Volume', 'credits' => '1000', 'factor' => '1.75']]]));
    $codes = collect($out['violations'])->pluck('severity', 'code');
    expect($out['bundles'][0]['price_per_credit'])->toBe('0.8750')
        ->and($out['bundles'][0]['price_minor'])->toBe(87500)
        ->and($codes['volume_pricing'])->toBe('needs_approval')
        ->and($codes['volume_pricing_without_commitment'])->toBe('block');

    $committed = app(PricingCalculator::class)->run(cmGoldenInput(['bundles' => [['name' => 'Volume', 'credits' => '1000', 'factor' => '1.75']], 'commitment' => ['credits_per_year' => '12000']]));
    expect(collect($committed['violations'])->pluck('code'))->not->toContain('volume_pricing_without_commitment');
});

it('builds first invoices 2,500 + 1,500 = 4,000; with one bundle 4,200; with the same usage as PAYG 4,225', function () {
    expect($this->out['invoices']['first_minor'])->toBe(400000)
        ->and($this->out['invoices']['first_with_one_bundle_minor'])->toBe(420000)
        ->and($this->out['invoices']['first_with_equivalent_payg_minor'])->toBe(422500);
});

it('has no blocking violations for the golden example once policy values are approved', function () {
    expect(ViolationChecker::blocking($this->out['violations']))->toBe([]);
});
