<?php

use App\Http\Controllers\Account\WalletController;
use App\Models\Auth\User;
use App\Models\Finance\LiprPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Stripe\StripeClient;

uses(Tests\TestCase::class, RefreshDatabase::class);

/*
 * Avenza takes its hotels' invoice payments into one Tujitume account (app/Modules/AvenzaPayments). LIPR is faked: no prompt is sent.
 */
class FakeLiprWallet extends WalletController
{
    public static array $sent = [];

    public function PostApiHelper($fields, $url, $token)
    {
        self::$sent[] = $fields;

        return json_encode(['data' => [['success' => true, 'reference' => 'AVZ-'.count(self::$sent)]]]);
    }
}

beforeEach(function () {
    config(['services.lipr.base_path' => 'http://lipr.invalid']); // never the real one
    Http::preventStrayRequests();
    Http::fake(['lipr.invalid/*' => Http::response(['data' => ['accessToken' => 'fake']])]);
    FakeLiprWallet::$sent = [];
    $this->app->bind(WalletController::class, fn ($app) => new FakeLiprWallet($app->make(StripeClient::class)));

    $this->owner = User::factory()->create(['id' => 7, 'user_type_id' => 1, 'lipr_wallet' => 'tujitume-021']);
    $this->other = User::factory()->create(['user_type_id' => 1, 'lipr_wallet' => 'tujitume-999']);

    $this->ask = fn (string $path, array $body) => $this->postJson('/api/v1/avenza/'.$path, $body);
    $this->pay = fn (array $change = []) => ($this->ask)('deposit', [...['amount' => 23, 'acc_number' => '254712345678', 'purpose' => 'Avenza invoice INV-000002'], ...$change]);
    $this->status = fn (string $ref) => ($this->ask)('deposit-status', ['referenceId' => $ref]);
    $this->balance = fn (User $user) => (float) ($user->fresh()->load('balance')->balance?->balance ?? 0);
});

it('sends the prompt to the hotel and the money to the one account, whatever the request says', function () {
    ($this->pay)(['wallet' => 'tujitume-999', 'user_id' => $this->other->id])->assertOk()->assertJsonPath('data.data.0.reference', 'AVZ-1');

    expect(FakeLiprWallet::$sent)->toHaveCount(1)
        ->and(FakeLiprWallet::$sent[0]['wallet'])->toBe('tujitume-021')
        ->and(FakeLiprWallet::$sent[0]['customerAccountNumber'])->toBe('254712345678')
        ->and((int) LiprPayment::where('reference_id', 'AVZ-1')->value('user_id'))->toBe($this->owner->id);
});

it('credits the account once when M-Pesa confirms, however often Avenza asks', function () {
    ($this->pay)()->assertOk();
    ($this->status)('AVZ-1')->assertOk()->assertJsonPath('status', 'pending');
    expect(($this->balance)($this->owner))->toBe(0.0);

    LiprPayment::where('reference_id', 'AVZ-1')->update(['status' => 'Successful']); // what the LIPR callback does
    foreach (range(1, 3) as $_) ($this->status)('AVZ-1')->assertOk()->assertJsonPath('status', 'completed');

    expect(($this->balance)($this->owner))->toBe(23.0)
        ->and(DB::table('transactions')->where('user_id', $this->owner->id)->count())->toBe(1);
});

it('says so when the hotel did not pay, and credits nothing', function () {
    ($this->pay)()->assertOk();
    LiprPayment::where('reference_id', 'AVZ-1')->update(['status' => 'Failed']);

    ($this->status)('AVZ-1')->assertOk()->assertJsonPath('status', 'failed');
    expect(($this->balance)($this->owner))->toBe(0.0);
});

it('never touches a payment of another Tujitume user', function () {
    LiprPayment::create(['reference_id' => 'THEIRS', 'transaction_id' => 'T-1', 'user_id' => $this->other->id, 'status' => 'successful', 'purpose' => 'deposit', 'amount' => 600, 'amount_usd' => 4.6]);

    ($this->status)('THEIRS')->assertForbidden();
    expect(LiprPayment::where('reference_id', 'THEIRS')->value('status'))->toBe('successful');
});

it('does not flood one phone with prompts, and other phones still get theirs', function () {
    foreach (range(1, 5) as $_) ($this->pay)()->assertOk();
    ($this->pay)()->assertStatus(429);
    ($this->pay)(['acc_number' => '254700000001'])->assertOk();
    expect(FakeLiprWallet::$sent)->toHaveCount(6);
});

it('sends nothing when the account and the wallet do not belong together', function () {
    $this->owner->update(['lipr_wallet' => 'tujitume-000']);
    ($this->pay)()->assertForbidden();
    expect(FakeLiprWallet::$sent)->toBe([]);
});

it('refuses a bad amount or phone number', function (array $change) {
    ($this->pay)($change)->assertUnprocessable();
    expect(FakeLiprWallet::$sent)->toBe([]);
})->with([[['amount' => 5]], [['amount' => 250001]], [['amount' => 10.5]], [['acc_number' => '0712345678']], [['acc_number' => '14155550100']]]);

it('leaves nobody signed in for anything else', function () {
    $this->postJson('/api/v1/lipr/deposit-status', ['referenceId' => 'X'])->assertUnauthorized();
});
