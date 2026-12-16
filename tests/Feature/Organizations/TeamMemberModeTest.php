<?php

use App\Models\Auth\User;
use App\Models\Auth\UserSetting;

uses(Tests\Feature\Programs\ProgramTestCase::class);

/** Light / dark mode is each person's own; an organization's colours are shared with its team. */
describe('Team member light / dark mode', function () {
    beforeEach(function () {
        UserSetting::updateOrCreate(['user_id' => $this->orgUser->id], ['theme' => 'blue', 'mode' => 'dark', 'accent_color' => '#2563eb']);
        $this->member = User::factory()->create(['user_type_id' => 4, 'organization_id' => $this->organization->id]);
    });

    it('does not hand the owner\'s dark mode to a team member', function () {
        $this->actingAs($this->member, 'sanctum');

        $this->getJson('/api/v1/user/settings')->assertOk()
            ->assertJsonPath('data.theme', 'blue')
            ->assertJsonPath('data.mode', 'system');
    });

    it('lets a team member save their own mode without touching the organization\'s', function () {
        $this->actingAs($this->member, 'sanctum');

        $this->patchJson('/api/v1/user/settings', ['mode' => 'light', 'theme' => 'rose'])->assertOk()
            ->assertJsonPath('data.mode', 'light')
            ->assertJsonPath('data.theme', 'blue');

        expect(UserSetting::where('user_id', $this->orgUser->id)->first()->only(['theme', 'mode']))
            ->toBe(['theme' => 'blue', 'mode' => 'dark'])
            ->and(UserSetting::where('user_id', $this->member->id)->value('mode'))->toBe('light');

        // The owner switching mode later does not move the member's
        $this->actingAs($this->orgUser, 'sanctum');
        $this->patchJson('/api/v1/user/settings', ['mode' => 'light'])->assertOk();
        $this->patchJson('/api/v1/user/settings', ['mode' => 'dark'])->assertOk();

        $this->actingAs($this->member, 'sanctum');
        $this->getJson('/api/v1/user/settings')->assertJsonPath('data.mode', 'light');
    });

    it('still keeps the organization\'s colours to the owner', function () {
        $this->actingAs($this->member, 'sanctum');

        $this->patchJson('/api/v1/user/settings', ['theme' => 'rose'])->assertForbidden();
        $this->patchJson('/api/v1/user/settings', ['mode' => 'neon'])->assertStatus(422);
    });
});
