<?php

use App\Models\Auth\User;
use App\Models\EmailVerificationCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create(['user_type_id' => 1, 'email' => 'owner@example.com', 'password' => bcrypt('old-password')]);
});

function emailCode(string $email, string $code = '1234'): void
{
    EmailVerificationCode::create(['email' => $email, 'code' => Hash::make($code), 'expires_at' => now()->addMinutes(10)]);
}

it('refuses to set a password from the email address alone', function () {
    $this->postJson('/api/v1/resetPassword', ['email' => 'owner@example.com', 'password' => 'new-password-1'])
        ->assertStatus(422);
    $this->postJson('/api/v1/resetPassword', ['email' => 'owner@example.com', 'password' => 'new-password-1', 'reset_token' => str_repeat('a', 64)])
        ->assertForbidden();

    expect(Hash::check('old-password', $this->user->fresh()->password))->toBeTrue();
});

it('sets the password with the token from the emailed code, once', function () {
    emailCode('owner@example.com');
    $token = $this->postJson('/api/v1/verifyEmailOtp', ['email' => 'owner@example.com', 'code' => '1234'])
        ->assertOk()->json('reset_token');

    $this->postJson('/api/v1/resetPassword', ['email' => 'Owner@Example.com', 'password' => 'new-password-1', 'reset_token' => $token])
        ->assertOk();
    expect(Hash::check('new-password-1', $this->user->fresh()->password))->toBeTrue();

    // Used up
    $this->postJson('/api/v1/resetPassword', ['email' => 'owner@example.com', 'password' => 'again-password', 'reset_token' => $token])
        ->assertForbidden();
});

it('a token for one address cannot reset another account', function () {
    $victim = User::factory()->create(['user_type_id' => 1, 'email' => 'victim@example.com', 'password' => bcrypt('victim-password')]);
    emailCode('attacker@example.com');
    $token = $this->postJson('/api/v1/verifyEmailOtp', ['email' => 'attacker@example.com', 'code' => '1234'])->json('reset_token');

    $this->postJson('/api/v1/resetPassword', ['email' => 'victim@example.com', 'password' => 'new-password-1', 'reset_token' => $token])
        ->assertForbidden();
    expect(Hash::check('victim-password', $victim->fresh()->password))->toBeTrue();
});

it('a wrong code gives no token', function () {
    emailCode('owner@example.com');
    $this->postJson('/api/v1/verifyEmailOtp', ['email' => 'owner@example.com', 'code' => '9999'])
        ->assertStatus(422)->assertJsonMissingPath('reset_token');
});

it('a reset activates an invited team member, never a deactivated or declined one (S-16)', function () {
    $owner = User::factory()->create(['user_type_id' => 4]);
    $organization = \App\Models\Organizations\Organization::factory()->create(['owner_user_id' => $owner->id]);
    $role = \App\Models\Auth\Role::find(10002) ?? \App\Models\Auth\Role::forceCreate(['id' => 10002, 'name' => 'editor', 'access_types' => '[]']);
    $member = function (string $email, string $status) use ($organization, $role) {
        $person = User::factory()->create(['user_type_id' => 4, 'organization_id' => $organization->id, 'email' => $email]);
        \App\Models\Auth\OrganizationUserRole::create(['organization_id' => $organization->id, 'user_id' => $person->id, 'role_id' => $role->id, 'status' => $status, 'invited_at' => now()]);

        return $person;
    };
    $reset = function (string $email) {
        emailCode($email);
        $token = $this->postJson('/api/v1/verifyEmailOtp', ['email' => $email, 'code' => '1234'])->json('reset_token');
        $this->postJson('/api/v1/resetPassword', ['email' => $email, 'password' => 'new-password-1', 'reset_token' => $token])->assertOk();
    };

    $invited = $member('invited@example.com', 'pending');
    $removed = $member('removed@example.com', 'revoked');
    $declined = $member('declined@example.com', 'declined');
    $reset('invited@example.com');
    $reset('removed@example.com');
    $reset('declined@example.com');

    $status = fn (User $u) => \App\Models\Auth\OrganizationUserRole::where('user_id', $u->id)->value('status');
    expect($status($invited))->toBe('active')
        ->and($status($removed))->toBe('revoked')
        ->and($status($declined))->toBe('declined');
    expect(Hash::check('new-password-1', $removed->fresh()->password))->toBeTrue(); // the password itself still changes
});
