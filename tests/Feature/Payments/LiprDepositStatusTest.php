<?php

use App\Models\Auth\User;
use App\Models\Auth\UserBalance;
use App\Models\Finance\LiprPayment;
use App\Models\Finance\Transactions;
use App\Service\LiprMpesa\LiprCallback;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(Tests\TestCase::class, RefreshDatabase::class);

/*
 * Account › Add Funds with M-Pesa. lipr_deposit records the payment as pending when LIPR sends the prompt; the page then
 * checks the status every 5 seconds. Until LIPR's result arrives the answer is "pending" (it used to be a 500 "Payment
 * not ready for crediting" on every check). LIPR's callback credits a paid deposit at once, exactly once, so it reaches
 * the wallet even when the page stopped checking first. LIPR sends its statuses in capitals (SUCCESSFUL, FAILED).
 */
beforeEach(function () {
    $this->user = User::factory()->create(['user_type_id' => 5]);
    // what lipr_deposit writes once LIPR accepts the prompt
    LiprPayment::create(['reference_id' => 'LKDEP1', 'user_id' => $this->user->id, 'purpose' => 'deposit', 'status' => 'pending',
        'transaction_id' => 'pending-LKDEP1', 'amount' => 100, 'amount_usd' => 0]);
    $this->check = fn () => $this->actingAs($this->user, 'sanctum')
        ->postJson('/api/v1/lipr/deposit-status', ['referenceId' => 'LKDEP1', 'reference_id' => 'LKDEP1', 'amount' => 100]);
    $this->callback = function (string $status, float $amount = 100) {
        $path = '/api/lipr-callback';

        return $this->postJson($path.'?sig='.LiprCallback::signature($path), ['requestId' => 'stk-1', 'transaction' => [
            'id' => 51152, 'reference' => 'LKDEP1', 'amount' => $amount, 'narration' => 'Wallet Credit', 'transactionStatus' => $status,
        ], 'metadata' => null]);
    };
    $this->balance = fn () => (float) (UserBalance::where('user_id', $this->user->id)->value('balance') ?? 0);
});

it('answers pending, not an error, while LIPR has not reported the result', function () {
    ($this->check)()->assertOk()->assertJsonPath('status', 'pending');
    ($this->check)()->assertOk()->assertJsonPath('status', 'pending');

    expect(($this->balance)())->toBe(0.0)->and(LiprPayment::where('reference_id', 'LKDEP1')->value('status'))->toBe('pending');
});

it('credits the wallet once when LIPR reports the deposit paid, even if the page stopped checking', function () {
    ($this->callback)('SUCCESSFUL')->assertOk();

    expect(($this->balance)())->toBe(100.0)
        ->and(LiprPayment::where('reference_id', 'LKDEP1')->value('status'))->toBe('completed')
        ->and(Transactions::where('reference_id', 'LKDEP1')->where('type', 'deposit')->count())->toBe(1);

    // a repeated callback and later checks do not credit it again
    ($this->callback)('SUCCESSFUL')->assertOk();
    ($this->check)()->assertOk()->assertJsonPath('status', 'completed');
    ($this->check)()->assertOk()->assertJsonPath('status', 'completed');

    expect(($this->balance)())->toBe(100.0)->and(Transactions::where('reference_id', 'LKDEP1')->count())->toBe(1);
});

it('tells the page the payment failed when LIPR reports FAILED, and credits nothing', function () {
    ($this->check)()->assertOk()->assertJsonPath('status', 'pending');
    ($this->callback)('FAILED')->assertOk();

    ($this->check)()->assertOk()->assertJsonPath('status', 'failed')->assertJsonPath('message', 'Customer rejected payment or did not pay');
    expect(($this->balance)())->toBe(0.0);
});

it('still credits from the status check when the paid result is there but was not credited yet', function () {
    LiprPayment::where('reference_id', 'LKDEP1')->update(['status' => 'SUCCESSFUL']);

    ($this->check)()->assertOk()->assertJsonPath('status', 'completed');
    ($this->check)()->assertOk()->assertJsonPath('status', 'completed');

    expect(($this->balance)())->toBe(100.0)->and(Transactions::where('reference_id', 'LKDEP1')->count())->toBe(1);
});

it('does not credit another person\'s deposit from the callback or the check', function () {
    $other = User::factory()->create(['user_type_id' => 1]);
    $this->actingAs($other, 'sanctum')->postJson('/api/v1/lipr/deposit-status', ['referenceId' => 'LKDEP1'])->assertForbidden();

    ($this->callback)('SUCCESSFUL')->assertOk();
    $this->actingAs($other, 'sanctum')->postJson('/api/v1/lipr/deposit-status', ['referenceId' => 'LKDEP1'])->assertForbidden();

    expect((float) (UserBalance::where('user_id', $other->id)->value('balance') ?? 0))->toBe(0.0)->and(($this->balance)())->toBe(100.0);
});
