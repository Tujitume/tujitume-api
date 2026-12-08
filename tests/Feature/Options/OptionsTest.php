<?php

namespace Tests\Feature\Options;

use App\Models\Auth\User;
use App\Models\Capital\CapitalProfile;
use App\Models\Organizations\Organization;
use App\Modules\Commercial\Intake\RequestForm;
use App\Support\Options;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Every dropdown list comes from one place (config/options.php, owner 2026-12-07: "everything in app uniform ...
 * backend for everything"); older spellings are accepted and stored as the current value.
 */
class OptionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_app_gets_every_list_with_labels_in_both_languages_and_can_reuse_it(): void
    {
        $response = $this->getJson('/api/v1/options')->assertOk();
        foreach (['organization_types', 'capital_org_types', 'legal_structures', 'genders', 'business_stages', 'investment_ranges', 'turnover_ranges', 'impact_areas', 'sectors'] as $key) {
            $this->assertNotEmpty($response->json("data.$key"), $key);
        }
        $this->assertSame(['en' => 'Female', 'sw' => 'Mwanamke'], $response->json('data.genders.0.label'));

        $this->getJson('/api/v1/options', ['If-None-Match' => $response->headers->get('ETag')])->assertStatus(304);
    }

    public function test_organization_type_is_one_merged_list_used_by_sign_up_settings_and_the_request_form(): void
    {
        $values = Options::values('organization_types');
        foreach (['foundation', 'ngo', 'enterprise_support', 'accelerator', 'government', 'corporate', 'financial', 'cooperative', 'investor', 'other'] as $v) {
            $this->assertContains($v, $values);
        }
        $this->assertNotContains('company', $values);
        $this->assertSame($values, array_keys(RequestForm::orgTypes()));

        // Old clients still send "company"; it is accepted and stored as corporate
        $this->assertTrue(Validator::make(['t' => 'company'], ['t' => Options::rule('organization_types')])->passes());
        $this->assertFalse(Validator::make(['t' => 'bakery'], ['t' => Options::rule('organization_types')])->passes());
        $owner = User::create(['first_name' => 'A', 'last_name' => 'B', 'email' => 'a@b.test', 'password' => 'Secret123', 'user_type_id' => 4]);
        $org = Organization::create(['owner_user_id' => $owner->id, 'name' => 'Acme', 'organization_type' => 'company',
            'focus_sectors' => [], 'operating_countries' => [], 'target_regions' => [], 'financial_year_start_month' => 1]);
        $this->assertSame('corporate', $org->fresh()->organization_type);
    }

    public function test_older_spellings_are_saved_as_the_current_value(): void
    {
        $user = User::create(['first_name' => 'A', 'last_name' => 'B', 'email' => 'c@b.test', 'password' => 'Secret123', 'user_type_id' => 5, 'gender' => 'F']);
        $this->assertSame('Female', $user->fresh()->gender);

        $profile = CapitalProfile::create([
            'user_id' => $user->id, 'org_name' => 'Fund', 'org_type' => 'Corporate Innovation Fund',
            'inv_range' => ['KES 0 - 10,000', '10k_100k'], 'startup_stage' => ['pre-seed', 'series-a+', 'scale'],
            'sectors' => ['Technology'], 'social_impact_areas' => ['Food Security', 'food_security'],
            'regions' => [], 'eng_prefer' => [],
        ])->fresh();

        $this->assertSame('Corporate Venture Capital', $profile->org_type);
        $this->assertSame(['0_10k', '10k_100k'], $profile->inv_range);
        $this->assertSame(['pre_seed', 'series_a', 'expansion'], $profile->startup_stage);
        $this->assertSame(['Technology/Communications'], $profile->sectors);
        $this->assertSame(['food_security'], $profile->social_impact_areas);
    }

    public function test_the_cleanup_command_reports_first_and_changes_only_with_apply(): void
    {
        $id = DB::table('users')->insertGetId(['first_name' => 'X', 'email' => 'x@b.test', 'password' => 'x', 'user_type_id' => 4, 'gender' => 'male', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('options:normalize')->assertSuccessful();
        $this->assertSame('male', DB::table('users')->where('id', $id)->value('gender'));

        $this->artisan('options:normalize', ['--apply' => true])->assertSuccessful();
        $this->assertSame('Male', DB::table('users')->where('id', $id)->value('gender'));
    }

    public function test_round_setup_deal_room_and_places_lists_come_with_descriptions_and_facts(): void
    {
        $data = $this->getJson('/api/v1/options')->assertOk()->json('data');
        foreach (['countries', 'african_regions', 'continents', 'program_types', 'disbursement_types', 'review_methods', 'round_assignment_types',
            'rubric_modes', 'question_types', 'file_categories', 'document_types', 'purpose_types', 'planning_modes', 'payment_routes',
            'payout_methods', 'mne_types', 'checkpoint_respondents', 'engagement_types', 'event_types', 'timezones'] as $key) {
            $this->assertNotEmpty($data[$key] ?? null, $key);
        }

        $kenya = collect($data['countries'])->firstWhere('value', 'Kenya');
        $this->assertSame(['iso' => 'ke', 'dial' => '254', 'continent' => 'africa', 'region' => 'East Africa'], $kenya['meta']);
        $this->assertContains('Cabo Verde', collect($data['countries'])->firstWhere('value', 'Cape Verde')['aliases']);
        $this->assertNotEmpty(collect($data['round_assignment_methods'])->firstWhere('value', 'round_robin')['description']['sw']);
        $this->assertTrue(collect($data['review_methods'])->firstWhere('value', 'ai_assisted')['meta']['recommended']);
        $this->assertArrayNotHasKey('meta', collect($data['genders'])->first());
        $this->assertContains('Africa/Nairobi', array_column($data['timezones'], 'value'));
    }

    public function test_codes_are_checked_exactly_against_the_shared_lists(): void
    {
        $rule = ['a' => ['nullable', Options::in('round_assignment_types')]];
        // Both kinds of Business Coach: accepted when a round is created as well as updated
        $this->assertTrue(Validator::make(['a' => 'both'], $rule)->passes());
        $this->assertFalse(Validator::make(['a' => 'Both'], $rule)->passes());
        $this->assertFalse(Validator::make(['m' => 'carrier_pigeon'], ['m' => Options::in('payout_methods')])->passes());
        $this->assertTrue(Validator::make(['t' => 'meeting'], ['t' => Options::in('mne_types')])->passes());
    }
}
