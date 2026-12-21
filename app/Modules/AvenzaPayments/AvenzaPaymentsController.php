<?php

namespace App\Modules\AvenzaPayments;

use App\Http\Controllers\Account\WalletController;
use Illuminate\Http\Request;

/**
 * The same wallet deposit a signed-in user makes (WalletController), so the money, the balance, the transaction and the
 * notification are Tujitume's own. AvenzaKey has already set whose account it is; the request cannot choose another.
 */
class AvenzaPaymentsController
{
    /** {amount: whole KSh, acc_number: 2547XXXXXXXX, purpose} */
    public function deposit(Request $request, WalletController $wallet)
    {
        $request->validate([
            'amount' => ['required', 'integer', 'min:'.config('avenza_payments.min'), 'max:'.config('avenza_payments.max')],
            'acc_number' => ['required', 'string', 'regex:/^254[17]\d{8}$/'],
            'purpose' => ['required', 'string', 'max:120'],
        ]);

        return $wallet->lipr_deposit($request);
    }

    /** {referenceId} → {status: pending | failed | completed} */
    public function status(Request $request, WalletController $wallet)
    {
        $request->validate(['referenceId' => ['required', 'string', 'max:120']]);

        // Credited once only, whether this check or LIPR's callback comes first (WalletDepositCredit locks the row)
        return $wallet->lipr_deposit_status($request);
    }
}
