<?php

use App\Http\Controllers\Auth\SocialController;
use App\Models\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(Tests\TestCase::class, RefreshDatabase::class);

it('does not create an account from a social callback without Terms acceptance', function () {
    $controller = new class extends SocialController {
        public function checkNewSocialAccount(string $email)
        {
            return $this->handleSocialLogin((object) ['email' => $email, 'name' => 'New Person']);
        }
    };

    $response = $controller->checkNewSocialAccount('new@example.test');
    expect($response->getStatusCode())->toBe(409)
        ->and(User::where('email', 'new@example.test')->exists())->toBeFalse();
});
