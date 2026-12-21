<?php

namespace App\Modules\AvenzaPayments;

use App\Http\Controllers\Account\WalletController;
use App\Models\Auth\User;
use App\Service\Notification\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The same wallet deposit a signed-in user makes (WalletController), always for the one account below, so the money, the balance,
 * the transaction and the notification are Tujitume's own. Nothing in a request can choose another account.
 */
class AvenzaPaymentsController
{
    // The one account that is paid. Both must match the same user, so a wrong id can never pay someone else.
    private const USER_ID = 7;
    private const WALLET = 'tujitume-021';

    // Prompts one phone can get in ten minutes. The address is open, so this keeps anyone from flooding a phone with prompts.
    private const PROMPTS_PER_PHONE = 5;

    /** {amount: whole KSh, acc_number: 2547XXXXXXXX, purpose} */
    public function deposit(Request $request, WalletController $wallet)
    {
        $request->validate([
            'amount' => ['required', 'integer', 'min:10', 'max:250000'],
            'acc_number' => ['required', 'string', 'regex:/^254[17]\d{8}$/'],
            'purpose' => ['required', 'string', 'max:120'],
        ]);
        $this->actAsTheAccount();

        $phone = 'avenza-phone:'.$request->acc_number;
        if (RateLimiter::tooManyAttempts($phone, self::PROMPTS_PER_PHONE)) {
            return response()->json(['message' => 'Too many prompts were sent to this phone. Wait a few minutes and try again.'], 429);
        }
        RateLimiter::hit($phone, 600);

        return $wallet->lipr_deposit($request);
    }

    /** {referenceId} → {status: pending | failed | completed} */
    public function status(Request $request, WalletController $wallet, NotificationService $notification)
    {
        $request->validate(['referenceId' => ['required', 'string', 'max:120']]);
        $this->actAsTheAccount();

        // In one transaction, so the payment row stays locked until it is credited: two checks at once cannot credit it twice
        return DB::transaction(fn () => $wallet->lipr_deposit_status($request, $notification));
    }

    /** For this request only; no sign-in token is made. */
    private function actAsTheAccount(): void
    {
        $user = User::whereKey(self::USER_ID)->where('lipr_wallet', self::WALLET)->first();
        // 403: Avenza reads it as "no prompt was sent"
        abort_unless((bool) $user, 403, 'The account to pay is not set up.');

        Auth::shouldUse('sanctum');
        Auth::guard('sanctum')->setUser($user);
    }
}
