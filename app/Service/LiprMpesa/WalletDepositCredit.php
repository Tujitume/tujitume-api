<?php

namespace App\Service\LiprMpesa;

use App\Models\Auth\User;
use App\Models\Finance\LiprPayment;
use App\Service\Balance\BalanceService;
use App\Service\Misc\TransactionRecord;
use App\Service\Notification\NotificationService;
use Illuminate\Support\Facades\DB;

/**
 * Credits an M-Pesa wallet deposit (Account › Add Funds) once LIPR reports it paid. Called by the status check the page
 * runs, and by LIPR's result callback, so a payment confirmed after the page stopped checking still reaches the wallet.
 * The row is locked and marked completed in the same transaction, so a deposit is credited once, whichever comes first.
 */
class WalletDepositCredit
{
    /** LIPR results (any case) that mean the money did not come in */
    public const FAILED = ['failed', 'cancelled', 'canceled', 'timeout', 'expired', 'declined', 'rejected', 'reversed'];

    /** The amount credited now, or null when there was nothing to credit (not paid yet, or already credited). */
    public static function credit(string $reference, int $userId): ?float
    {
        $amount = DB::transaction(function () use ($reference, $userId) {
            $payment = LiprPayment::where('reference_id', $reference)->lockForUpdate()->first();
            if (! $payment || strtolower((string) $payment->status) !== 'successful') {
                return null;
            }

            (new BalanceService())->updateBalance($userId, (float) $payment->amount, 'lipr');
            $payment->update(['status' => 'completed']);
            (new TransactionRecord())->create($userId, 'deposit', 'lipr', $payment->amount, $reference);

            return (float) $payment->amount;
        });

        if ($amount !== null) {
            $user = User::find($userId);
            $link = $user && in_array((int) $user->user_type_id, [3, 4, 5], true) ? 'overview/account' : 'account';
            (new NotificationService())->create($userId, $userId, 'Hi, your wallet was credited by KES '.$amount.' from deposit.', $link, 'deposit');
        }

        return $amount;
    }
}
