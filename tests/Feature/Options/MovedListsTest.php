<?php

namespace Tests\Feature\Options;

use App\Models\Programs\ProgramApplication;
use App\Service\Balance\CheckoutAmountCalculator;
use App\Support\Options;
use App\Models\Misc\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The last lists the web app kept in its own files (owner 2026-12-08: "move all four to backend ... frontend fallback
 * as safety net"): checkout payment methods with their fees, payment purposes, M&E evidence suggestions, and the
 * business stage an applicant gives (now the shared business_stages list).
 */
class MovedListsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_app_gets_the_moved_lists_with_both_languages_and_their_facts(): void
    {
        $data = $this->getJson('/api/v1/options')->assertOk()->json('data');

        $methods = collect($data['payment_methods'])->keyBy('value');
        $this->assertSame(['mpesa', 'local_card', 'intl_card'], $methods->keys()->all());
        $this->assertSame(['gateway_fee' => 0.015, 'enabled' => true], $methods['mpesa']['meta']);
        $this->assertFalse($methods['intl_card']['meta']['enabled']);

        $purposes = collect($data['payment_purposes'])->keyBy('value');
        $this->assertSame('Fund Program Escrow', $purposes['program_disbursement_escrow']['label']['en']);
        $this->assertNotEmpty($purposes['program_disbursement_escrow']['label']['sw']);
        $this->assertContains('grant_milestone', $purposes['program_milestone']['aliases']);

        $suggestion = collect($data['mne_evidence_suggestions'])->firstWhere('value', 'website_or_social_media_link');
        $this->assertSame(['type' => 'other', 'field_type' => 'url'], $suggestion['meta']);
    }

    public function test_every_list_has_unique_values_and_labels_in_both_languages(): void
    {
        foreach (Options::lists() as $key => $list) {
            $values = array_column($list, 'value');
            $this->assertSame(count($values), count(array_unique($values)), "$key has a repeated value");
            foreach ($list as $o) {
                $this->assertNotSame('', trim((string) $o['en']), "$key.{$o['value']} en");
                $this->assertNotSame('', trim((string) $o['sw']), "$key.{$o['value']} sw");
            }
        }
    }

    public function test_m_and_e_suggestions_point_at_known_evidence_and_field_types(): void
    {
        foreach (Options::list('mne_evidence_suggestions') as $o) {
            $this->assertContains($o['meta']['type'], Options::values('mne_evidence_types'), $o['value']);
            $this->assertContains($o['meta']['field_type'], Options::values('question_types'), $o['value']);
        }
    }

    public function test_older_payment_purpose_spellings_become_the_current_purpose(): void
    {
        $this->assertSame('program_milestone', Options::normalize('payment_purposes', 'grant-disbursement'));
        $this->assertSame('program_disbursement_escrow', Options::normalize('payment_purposes', 'program-escrow'));
        $this->assertSame('s_mile', Options::normalize('payment_purposes', 'service-milestone'));
        $this->assertSame('something_new', Options::normalize('payment_purposes', 'something_new'));
    }

    public function test_checkout_charges_the_gateway_fee_of_the_shared_list(): void
    {
        $this->assertSame(0.015, CheckoutAmountCalculator::gatewayPercent('mpesa'));
        $this->assertSame(0.038, CheckoutAmountCalculator::gatewayPercent('intl_card'));
        $this->assertSame(0.029, CheckoutAmountCalculator::gatewayPercent('unknown'), 'unknown channels are charged like a local card');

        // 3% platform fee: ($100 + $3) / (1 - 0.015) = 104.57; net of $100 paid = 100 - 3 - 1.5
        Setting::create(['key' => 'tujitume_fee', 'value' => '3']);
        $calc = new CheckoutAmountCalculator();
        $this->assertSame(104.57, $calc->mpesa(100, 'mpesa'));
        $this->assertSame(95.5, $calc->mpesaGC(100, 'mpesa'));

        config(['options.payment_methods.0.meta.gateway_fee' => 0.02]);
        $this->assertSame(0.02, CheckoutAmountCalculator::gatewayPercent('mpesa'), 'changing the list changes the charge');
    }

    public function test_an_applicants_business_stage_is_saved_in_the_shared_stage_form(): void
    {
        $scale = ProgramApplication::factory()->create(['stage' => 'scale', 'social_impact_areas' => ['Food Security']]);
        $this->assertSame('expansion', $scale->fresh()->stage);
        $this->assertSame(['food_security'], $scale->fresh()->social_impact_areas);

        $this->assertSame('series_a', ProgramApplication::factory()->create(['stage' => 'series_a_plus'])->fresh()->stage);
        $this->assertSame('mvp', ProgramApplication::factory()->create(['stage' => 'MVP'])->fresh()->stage);
        // A stage no list knows is kept as written (the field is free text for older clients)
        $this->assertSame('Bootstrapped', ProgramApplication::factory()->create(['stage' => 'Bootstrapped'])->fresh()->stage);
    }

    public function test_the_export_for_the_web_app_fallback_is_exactly_what_the_endpoint_serves(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'options');
        $this->artisan('options:export', ['path' => $path])->assertSuccessful();
        $exported = json_decode(file_get_contents($path), true);
        unlink($path);

        $this->assertSame($this->getJson('/api/v1/options')->json('data'), $exported);
        $this->assertArrayHasKey('payment_methods', $exported);
    }
}
