<?php

use App\Models\Admin;
use App\Models\TestMode\TestModeApplication;
use App\Service\TestMode\TestMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

uses(Tests\Feature\Programs\ProgramTestCase::class);

function testModeAdmin($test)
{
    return $test->actingAs(Admin::create(['name' => 'QA lead', 'email' => uniqid('qa').'@tujitume.test', 'password' => Hash::make('secret')]), 'admin');
}

it('tells the app whether Test Mode is on, without showing the mailbox', function () {
    config(['test_mode.allowed' => true, 'test_mode.max_applications' => 20, 'test_mode.max_simulation_applications' => 300]);

    $this->getJson('/api/v1/test-mode')->assertOk()
        ->assertExactJson(['enabled' => false, 'max_applications' => null, 'max_simulation_applications' => null, 'has_default_mailbox' => false]);

    TestMode::switchTo(true, 'test');
    TestMode::saveEmail('qa@flow.test');
    $response = $this->getJson('/api/v1/test-mode')->assertOk()
        ->assertExactJson(['enabled' => true, 'max_applications' => 20, 'max_simulation_applications' => 300, 'has_default_mailbox' => true]);
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->getContent())->not->toContain('qa@flow.test');
});

it('stays off on a server that does not allow it, even when switched on', function () {
    config(['test_mode.allowed' => false]);
    TestMode::switchTo(true, 'test');

    expect(TestMode::enabled())->toBeFalse();
    $this->getJson('/api/v1/test-mode')->assertOk()->assertJsonPath('enabled', false);
});

it('lets an admin switch Test Mode on and off and save the mailbox', function () {
    config(['test_mode.allowed' => true]);

    testModeAdmin($this)->post(route('admin.test_mode.switch'), ['enabled' => '1'])->assertSessionHas('success');
    expect(TestMode::enabled())->toBeTrue()->and(TestMode::settings()['changed_by'])->toBe('QA lead');

    testModeAdmin($this)->post(route('admin.test_mode.settings'), ['email' => ' QA@Flow.test '])->assertSessionHas('success');
    expect(TestMode::settings()['email'])->toBe('qa@flow.test');
    testModeAdmin($this)->post(route('admin.test_mode.settings'), ['email' => 'not an email'])->assertSessionHasErrors('email');

    testModeAdmin($this)->post(route('admin.test_mode.switch'), ['enabled' => '0'])->assertSessionHas('success');
    expect(TestMode::enabled())->toBeFalse();
});

it('refuses to switch on where the server does not allow it, and keeps it off', function () {
    config(['test_mode.allowed' => false]);

    testModeAdmin($this)->post(route('admin.test_mode.switch'), ['enabled' => '1'])->assertSessionHasErrors('enabled');
    expect(TestMode::settings()['switched_on'])->toBeFalse();
});

it('keeps the Test Mode page and its switch for admins only', function () {
    $this->get(route('admin.test_mode.index'))->assertRedirect();
    $this->post(route('admin.test_mode.switch'), ['enabled' => '1'])->assertRedirect();
    expect(TestMode::settings()['switched_on'])->toBeFalse();
});

it('shows the real AI cost of generated applications by size, and exports it', function () {
    config(['test_mode.allowed' => true]);
    TestModeApplication::create(['application_id' => $this->application->id, 'user_id' => $this->applicantUser->id, 'program_id' => $this->program->id,
        'round_id' => $this->round->id, 'profile' => 'large', 'files_count' => 7, 'pages_count' => 64, 'text_chars' => 18000, 'batch' => 'b1', 'created_by' => $this->orgUser->id]);
    foreach ([[12000, 900, 0.0421], [8000, 700, 0.0279]] as $i => [$in, $out, $cost]) {
        DB::table('ai_usage_logs')->insert(['application_id' => $this->application->id, 'program_id' => $this->program->id, 'round_id' => $this->round->id,
            'provider' => 'anthropic', 'model' => 'claude', 'request_id' => "req-{$i}", 'operation' => 'review', 'input_tokens' => $in, 'output_tokens' => $out,
            'total_tokens' => $in + $out, 'total_cost' => $cost, 'status' => 'success', 'created_at' => now(), 'updated_at' => now()]);
    }

    testModeAdmin($this)->get(route('admin.test_mode.index', ['period' => 'all']))->assertOk()
        ->assertSee('Test Mode')->assertSee('test-mode-cost-by-size', false)->assertSee('large')->assertSee('$0.0700');

    $csv = testModeAdmin($this)->get(route('admin.test_mode.index', ['period' => 'all', 'export' => 'csv']))->assertOk();
    expect($csv->headers->get('Content-Type'))->toContain('text/csv')
        ->and($csv->getContent())->toContain((string) $this->application->id)->toContain('large');
});
