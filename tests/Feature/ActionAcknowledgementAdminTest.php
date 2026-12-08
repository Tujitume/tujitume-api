<?php

use App\Models\Admin;
use App\Models\Auth\User;
use App\Service\Account\ActionAcknowledgement;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(Tests\TestCase::class, RefreshDatabase::class);

it('lets an admin find a specific account acceptance without exposing it to guests', function () {
    $user = User::factory()->create(['email' => 'jane@example.test']);
    ActionAcknowledgement::record($user->id, 'account_creation', ActionAcknowledgement::ACCOUNT_STATEMENT, [
        'terms' => ['url' => 'https://tujitume.com/terms', 'version' => ActionAcknowledgement::TUJITUME_POLICY_VERSION],
    ], 'user', $user->id);

    $this->get('/admin/action-acknowledgements?email=jane@example.test')->assertRedirect();

    $admin = Admin::create(['name' => 'Ops', 'email' => 'ops@example.test', 'password' => bcrypt('secret')]);
    $this->actingAs($admin, 'admin')->get('/admin/action-acknowledgements?email=jane@example.test')
        ->assertOk()->assertSee('jane@example.test')->assertSee(ActionAcknowledgement::ACCOUNT_STATEMENT)
        ->assertSee(ActionAcknowledgement::TUJITUME_POLICY_VERSION);
    $this->get('/admin/action-acknowledgements?email=unknown@example.test')->assertOk()->assertSee('No records found.');
});
