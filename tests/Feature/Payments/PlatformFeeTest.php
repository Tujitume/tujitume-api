<?php

namespace Tests\Feature\Payments;

use App\Models\Misc\Setting;
use App\Service\Balance\CheckoutAmountCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The platform fee (settings.tujitume_fee, in percent) is read in one place. It used to be read as
 * `(float) ...->value ?? 3`, which casts before the default applies, so a missing setting charged a 0% platform fee;
 * the places reading it also disagreed on the default (5 / 3 / 3).
 */
class PlatformFeeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_saved_fee_is_used(): void
    {
        Setting::create(['key' => 'tujitume_fee', 'value' => '3']);
        $this->assertSame(3.0, Setting::platformFeePercent());

        Setting::where('key', 'tujitume_fee')->update(['value' => '0']);
        $this->assertSame(0.0, Setting::platformFeePercent(), 'a fee deliberately set to 0 stays 0');
    }

    public function test_a_missing_or_empty_fee_is_the_seeded_default_not_zero(): void
    {
        $this->assertSame(Setting::DEFAULT_PLATFORM_FEE_PERCENT, Setting::platformFeePercent());
        $this->assertSame(5.0, Setting::DEFAULT_PLATFORM_FEE_PERCENT);

        Setting::create(['key' => 'tujitume_fee', 'value' => '']);
        $this->assertSame(5.0, Setting::platformFeePercent());
    }

    public function test_checkout_charges_the_platform_fee_when_no_setting_is_saved(): void
    {
        // 5% platform fee, 1.5% M-Pesa: ($100 + $5) / 0.985 = 106.60; net of $100 paid = 100 - 5 - 1.5 = 93.50
        $calc = new CheckoutAmountCalculator();
        $this->assertSame(106.6, $calc->mpesa(100, 'mpesa'));
        $this->assertSame(93.5, $calc->mpesaGC(100, 'mpesa'));
    }
}
