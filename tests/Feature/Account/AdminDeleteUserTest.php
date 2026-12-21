<?php

use App\Models\Admin;
use App\Models\Auth\User;
use App\Models\Auth\UserBalance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(Tests\TestCase::class, RefreshDatabase::class);

// Admin › Users › Delete. The button must send a POST (a plain link sent a GET and hit "GET method is not supported").

function deleteUserAdmin(): Admin
{
    return Admin::firstOrCreate(['email' => 'users-admin@tujitume.test'], ['name' => 'Ops', 'password' => Hash::make('secret')]);
}

it('shows a Delete button that posts to the delete route, not a link', function () {
    $user = User::factory()->create();

    $html = $this->actingAs(deleteUserAdmin(), 'admin')->get('/admin/users')->assertOk()->getContent();

    $action = route('del_users', $user->id);
    expect($html)->toMatch('#<form method="POST" action="'.preg_quote($action, '#').'"#')
        ->and($html)->not->toContain('href="'.$action.'"');
});

it('deletes a user from the admin Users page and comes back with a message', function () {
    $user = User::factory()->create(['user_type_id' => 1]);

    $this->actingAs(deleteUserAdmin(), 'admin')->post("/admin/users/{$user->id}/delete")
        ->assertRedirect(route('users'))->assertSessionHas('success', 'Account removed. All documents deleted.');

    expect(User::find($user->id))->toBeNull();
    $this->get('/admin/users')->assertOk()->assertSee('Account removed. All documents deleted.');
});

it('does not delete a user who still has money in their balance, and says why', function () {
    $user = User::factory()->create(['user_type_id' => 1]);
    UserBalance::create(['user_id' => $user->id, 'balance' => 500]);

    $this->actingAs(deleteUserAdmin(), 'admin')->post("/admin/users/{$user->id}/delete")
        ->assertRedirect(route('users'))->assertSessionHas('error', 'Account deletion not allowed. Account has available balance.');

    expect(User::find($user->id))->not->toBeNull();
});

it('says so when the user is already gone', function () {
    $this->actingAs(deleteUserAdmin(), 'admin')->post('/admin/users/999999/delete')
        ->assertRedirect(route('users'))->assertSessionHas('error', 'This user no longer exists.');
});

it('still answers JSON callers with JSON', function () {
    $user = User::factory()->create(['user_type_id' => 1]);

    $this->actingAs(deleteUserAdmin(), 'admin')->postJson("/admin/users/{$user->id}/delete")
        ->assertOk()->assertJsonPath('message', 'Account removed. All documents deleted.');
});

it('keeps guests out', function () {
    $user = User::factory()->create();

    $this->post("/admin/users/{$user->id}/delete")->assertRedirect();
    expect(User::find($user->id))->not->toBeNull();
});
