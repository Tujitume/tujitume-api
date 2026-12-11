<?php

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;

uses(Tests\TestCase::class, RefreshDatabase::class);

// One sign-in for tujitume.com and business.tujitume.com (owner, 2026-12-11)

beforeEach(function () {
    $this->user = User::factory()->create(['user_type_id' => 2]);
    $this->main = $this->user->createToken('main')->plainTextToken;      // signed in with the password on tujitume.com
    $this->phone = $this->user->createToken('main')->plainTextToken;     // the same account on another device
});

/** A fresh request with only this bearer token (no guard remembered from the last request) */
function asToken(?string $token)
{
    app('auth')->forgetGuards();
    test()->withHeaders(['Authorization' => $token ? "Bearer {$token}" : '']);

    return test();
}

function handOn(string $token): string
{
    return asToken($token)->postJson('/api/v1/auth/handoff')->assertOk()->json('code');
}

it('hands the sign-in to the other site once, as a session of its own', function () {
    $code = handOn($this->main);
    expect($code)->toHaveLength(64);

    $business = asToken(null)->postJson('/api/v1/auth/handoff/redeem', ['code' => $code])
        ->assertOk()->assertJsonPath('auth', true)->assertJsonPath('user.id', $this->user->id)->json('token');
    expect($business)->not->toBe($this->main);

    asToken($business)->getJson('/api/v1/users/me')->assertOk();

    // The code works once
    asToken(null)->postJson('/api/v1/auth/handoff/redeem', ['code' => $code])->assertForbidden();
    // Rubbish never works
    asToken(null)->postJson('/api/v1/auth/handoff/redeem', ['code' => str_repeat('a', 64)])->assertForbidden();
});

it('needs a signed-in session to issue a code', function () {
    asToken(null)->postJson('/api/v1/auth/handoff')->assertUnauthorized();
});

it('signs out of both sites from either one, and leaves the other devices alone', function () {
    $business = asToken(null)->postJson('/api/v1/auth/handoff/redeem', ['code' => handOn($this->main)])->json('token');
    // and on from the business site back to the main site (still the same family)
    $again = asToken(null)->postJson('/api/v1/auth/handoff/redeem', ['code' => handOn($business)])->json('token');

    asToken($business)->getJson('/api/v1/logout')->assertNoContent();

    foreach ([$this->main, $business, $again] as $ended) {
        asToken($ended)->getJson('/api/v1/users/me')->assertUnauthorized();
    }
    asToken($this->phone)->getJson('/api/v1/users/me')->assertOk();
    expect(PersonalAccessToken::where('tokenable_id', $this->user->id)->count())->toBe(1);
});

it('refuses a code issued just before signing out', function () {
    $code = handOn($this->main);
    asToken($this->main)->getJson('/api/v1/logout')->assertNoContent();

    asToken(null)->postJson('/api/v1/auth/handoff/redeem', ['code' => $code])->assertForbidden();
});

it('applies the same sign-in rules as the password: a deactivated team member gets no session', function () {
    $this->seed(\Database\Seeders\RoleSeeder::class);
    $organization = Organization::factory()->create();
    $member = User::factory()->create(['user_type_id' => 4, 'organization_id' => $organization->id]);
    OrganizationUserRole::create(['organization_id' => $organization->id, 'user_id' => $member->id, 'role_id' => 10002, 'status' => 'active']);
    $code = handOn($member->createToken('main')->plainTextToken);

    OrganizationUserRole::where('user_id', $member->id)->update(['status' => 'revoked']);

    asToken(null)->postJson('/api/v1/auth/handoff/redeem', ['code' => $code])
        ->assertOk()->assertJsonPath('auth', false)->assertJsonMissingPath('token');
});

it('never hands on an admin looking at a demo account', function () {
    $adminView = $this->user->createToken(\App\Service\DemoRequests\DemoAccountHandoff::TOKEN_PREFIX.'1')->plainTextToken;

    asToken($adminView)->postJson('/api/v1/auth/handoff')->assertForbidden();
});
