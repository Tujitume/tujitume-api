<?php

use App\Models\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(Tests\TestCase::class, RefreshDatabase::class);

// Settings > Time format: 24h (the default) or 12h. Display only; the frontend formats the times.
beforeEach(function () {
    $this->user = User::factory()->create(['user_type_id' => 1]);
});

it('starts at 24h and saves 12h', function () {
    $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/user/settings')
        ->assertOk()->assertJsonPath('data.time_format', '24h');

    $this->actingAs($this->user, 'sanctum')->patchJson('/api/v1/user/settings', ['time_format' => '12h'])
        ->assertOk()->assertJsonPath('data.time_format', '12h');

    $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/user/settings')
        ->assertJsonPath('data.time_format', '12h');
});

it('refuses a time format it does not know', function () {
    $this->actingAs($this->user, 'sanctum')->patchJson('/api/v1/user/settings', ['time_format' => 'am'])
        ->assertStatus(422)->assertJsonValidationErrors('time_format');
});
