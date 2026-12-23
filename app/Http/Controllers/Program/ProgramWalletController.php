<?php

namespace App\Http\Controllers\Program;

use App\Http\Controllers\Controller;
use App\Models\Finance\LiprPayment;
use App\Models\Programs\ProgramWallet;
use App\Service\Balance\BalanceService;
use App\Service\Balance\CurrencyConverter;
use App\Service\LiprMpesa\LiprAuthService;
use App\Service\Misc\ErrorLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ProgramWalletController extends Controller
{
    protected $liprAuth;
    protected $balance;

    public function __construct(){
        parent::__construct();
        $this->liprAuth = new LiprAuthService();
        $this->balance = new BalanceService();
    }
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
    }


    /**
     * Display the specified resource.
     */
    public function show(int $id)
    {
        try{
            //$user_id = Auth::id();
            (new \App\Service\Program\ProgramAccess())->authorizeProgramOwner(auth()->user(), \App\Models\Programs\Program::findOrFail($id));
            $wallet = ProgramWallet::with(['program'])->where('program_id', $id)->first();
            return response()->json(['wallet' => $wallet]);
        }
        catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            throw $e;
        }
        catch (\Exception $e) {
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token']),]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    // Store wallet
    public function store(Request $request)
    {
        //
    }


    // D E P O S I T / Transfer from main wallet
    /**
     * Move money from the organization wallet into this program wallet (DECISION-6): bookkeeping only (no money moves at
     * LIPR); it leaves the organization's free balance, so it cannot be withdrawn while it is set aside. Super Admins only.
     */
    public function transferFromMainWallet(Request $request, ProgramWallet $wallet)
    {
        if(!$wallet){
            return response()->json(['message' => 'Program wallet not found.'], 404);
        }

        $organization = \App\Service\Program\OrganizationMainWallet::organizationOf($wallet->program);
        if (! $organization || ! \App\Service\Program\OrganizationMainWallet::canManage(Auth::user(), $organization, 'wallet.transfer')) {
            return response()->json(['message' => 'Only a Super Admin can move organization money to a program.'], 403);
        }

        try {
            $request->validate([
                'amount' => 'required|numeric|min:10', //KES
                'purpose' => 'nullable|string|max:255',
            ]);
            $amount = round($request->amount, 2);

            \App\Service\Program\OrganizationMainWallet::moveToProgram($organization, $wallet, $amount);
            $this->transaction->create(Auth::id(), 'transfer_to_program_wallet', 'lipr', $amount, null);

            return response()->json(['message' => 'Transfer successful.', 'new_balance' => (float) $wallet->fresh()->balance], 200);

        } catch (ValidationException $ve) {
            return response()->json(['message' => $ve->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() >= 400 && $e->getCode() < 500 ? $e->getCode() : 422);
        } catch (\Exception $e) {
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token']),]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    /**
     * Deposit funds to wallet (with proof)
     * POST /api/v1/program-wallets/{wallet}/deposit
     */
    // D E P O S I T  M E T H O D S
    public function deposit (Request $request, ProgramWallet $wallet)
    {
        if(!$wallet){
            return response()->json(['message' => 'Wallet not found.'], 404);
        }

        $user = Auth::user(); //User::find(1);
        if (! \App\Service\Program\ProgramAccess::actsAsCreator($user, $wallet->program)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        try {
            $request->validate([
                'amount' => 'required|numeric|min:10', //KES
                'acc_number' => 'required', // Lipr acc
                'purpose' => 'required',
            ]);

            $token = $this->liprAuth->authorize();
            $amount =  round($request->amount, 2);

            $acc_number = preg_replace('/\D/', '', $request->acc_number);

            $base_path = config('services.lipr.base_path');

            $url = $base_path . "/partners/v1/payments/mobile-money/stk";

            $fields = [
                "requestId" => 'stk-' . now()->format('YmdHis') . '-' . uniqid(),
                "resultUrl" => \App\Service\LiprMpesa\LiprCallback::url('/lipr-callback'),
                "timeoutUrl" => \App\Service\LiprMpesa\LiprCallback::url('/lipr-callback/timeout'),
                //"metadata" => ["user_id" => $user->id, "purpose" => $request->purpose, //"customerId" => "CUST-441"],

                "wallet" => $wallet->lipr_wallet,
                "narration" => $request->purpose,
                "recipients" => [
                    [
                        "amount" => $amount,
                        "account" => $acc_number
                    ]
                ]
            ];

            $getApiResponse = $this->PostApiHelper($fields, $url, $token);
            $response = json_decode($getApiResponse, true);

            if( $response && $response['success'] == false ){
                return response()->json(['message' => $response['errors'] ], $response['status_code']);
            }
            // F-214: tie the payment to this wallet so its status check can credit it (and only it)
            $this->recordDepositIntent($response, $wallet, (float) $amount, (int) $user->id);
            return response()->json(['data' => $response ?? 'Api Error.'], 200);

        }
        catch (ValidationException $ve) {
            return response()->json(['message' => $ve->getMessage()], 422);
        }
        catch (\Exception $e) {
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token']),]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }


    /**
     * POST programs/wallets/{wallet}/deposit-status {reference_id}: once M-Pesa confirms a deposit started for this
     * wallet, the money is added (once). Answers {success, status: pending|completed|failed}.
     *
     * F-214: it used to credit only a status LIPR never sends ('processed'; the callback stores 'Successful'), then
     * failed on a misspelt column, compared 'failed' case-sensitively and lost `status` in the response wrapper, so a
     * paid deposit was never credited. Any reference could also be credited to any wallet.
     */
    public function deposit_status(Request $request, ProgramWallet $wallet)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['message' => 'Unauthorized!'], 401);
        }
        // The same person who may start the deposit (deposit())
        if ((int) $wallet->program?->user_id !== (int) $user->id) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        try {
            $data = $request->validate(['reference_id' => 'required|string|max:255']);

            $result = DB::transaction(function () use ($data, $user, $wallet) {
                $payment = LiprPayment::where('reference_id', $data['reference_id'])->lockForUpdate()->first();
                if (! $payment) {
                    return ['status' => 'pending'];
                }
                if ($payment->purpose !== self::depositPurpose($wallet)) {
                    return ['status' => 'not_found'];
                }

                $status = strtolower((string) $payment->status);
                if (in_array($status, ['failed', 'cancelled', 'canceled', 'rejected', 'declined'], true)) {
                    return ['status' => 'failed'];
                }
                if ($status === 'completed') {
                    return ['status' => 'completed'];
                }
                if (! in_array($status, ['successful', 'success', 'processed'], true)) {
                    return ['status' => 'pending'];
                }

                $locked = ProgramWallet::whereKey($wallet->id)->lockForUpdate()->first();
                $amountKes = (float) $payment->amount;
                $locked->total_deposited += $amountKes;
                $locked->balance += $amountKes;
                // A new wallet becomes usable; a frozen (under audit) or closed one keeps its status
                if ($locked->status === 'inactive') {
                    $locked->status = 'active';
                }
                $locked->save();

                $payment->update(['status' => 'completed']);
                $this->transaction->create($user->id, 'deposit', 'lipr', $amountKes, $data['reference_id']);

                return ['status' => 'completed', 'credited' => true, 'amount_usd' => $payment->amount_usd];
            });

            if ($result['status'] === 'not_found') {
                return response()->json(['success' => false, 'message' => 'This payment is not a deposit to this program wallet.'], 422);
            }

            $wallet->refresh();
            if (! empty($result['credited'])) {
                $this->programNotification->send('wallet.deposited', [$wallet->program->user], [
                    'amount' => $result['amount_usd'], 'program_title' => $wallet->program->program_title,
                    'new_balance' => $wallet->balance, 'program_id' => $wallet->program_id,
                ]);
            }

            // `success` keeps `status` through the program routes' response wrapper (the page polls for it)
            return response()->json([
                'success' => true,
                'status' => $result['status'],
                'message' => match ($result['status']) {
                    'completed' => 'The deposit is in the program wallet.',
                    'failed' => 'Customer rejected payment or did not pay',
                    default => 'Waiting for M-Pesa to confirm the payment.',
                },
                'data' => ['balance' => (float) $wallet->balance, 'status' => $wallet->status],
                'updated_at' => now(),
            ], 200);
        }
        catch (ValidationException $ve) {
            return response()->json(['message' => $ve->getMessage()], 422);
        }
        catch (\Exception $e) {
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token']),]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    /** The LIPR payment purpose that ties a deposit to one program wallet. */
    private static function depositPurpose(ProgramWallet $wallet): string
    {
        return 'program_wallet_deposit:'.$wallet->id;
    }

    /**
     * Records the deposit as pending for this wallet when LIPR accepts it, so only this wallet's status check can
     * credit it. The callback later fills in LIPR's result and keeps the purpose (MpesaCallbackController).
     */
    private function recordDepositIntent($response, ProgramWallet $wallet, float $amountKes, int $userId): void
    {
        $reference = is_array($response) ? ($response['data'][0]['reference'] ?? $response['data']['reference'] ?? null) : null;
        if (! is_scalar($reference) || (string) $reference === '') {
            return;
        }

        try {
            $payment = LiprPayment::firstOrNew(['reference_id' => (string) $reference]);
            // A row another flow wrote for this reference stays that flow's
            if ($payment->exists && ! in_array((string) $payment->purpose, ['', 'transfer'], true)) {
                return;
            }
            $payment->user_id = $payment->user_id ?: $userId;
            $payment->purpose = self::depositPurpose($wallet);
            if (! $payment->exists) {
                $kesToUsd = (float) app(CurrencyConverter::class)->KesToUsd();
                $payment->status = 'pending';
                // LIPR's transaction id arrives with the callback (the column is unique)
                $payment->transaction_id = 'PENDING-'.$reference;
                $payment->amount = $amountKes;
                $payment->amount_usd = round($amountKes * $kesToUsd, 2);
            }
            $payment->save();
        } catch (\Throwable $e) {
            Log::warning('Could not record the program wallet deposit: '.$e->getMessage());
        }
    }

    /**
     * Reserve funds for approved milestone
     * POST /api/v1/program-wallets/{wallet}/reserve
     */
    public function reserve(Request $request, ProgramWallet $wallet)
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'milestone_id' => 'required|exists:program_milestones,id',
        ]);

        if ($validated['amount'] > $wallet->balance) {
            return response()->json([
                'error' => 'Insufficient balance. Available: ' . $wallet->balance
            ], 422);
        }

        $wallet->total_reserved += $validated['amount'];
        $wallet->balance -= $validated['amount'];
        $wallet->save();

        return response()->json([
            'message' => 'Funds reserved for milestone',
            'data' => $wallet,
        ]);
    }

    /**
     * Release reserved funds (if milestone rejected)
     * POST /api/v1/program-wallets/{wallet}/release-reserve
     */
    public function releaseReserve(Request $request, ProgramWallet $wallet)
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
        ]);

        if ($validated['amount'] > $wallet->total_reserved) {
            return response()->json([
                'error' => 'Cannot release more than reserved amount: ' . $wallet->total_reserved
            ], 422);
        }

        $wallet->total_reserved -= $validated['amount'];
        $wallet->balance += $validated['amount'];
        $wallet->save();

        return response()->json([
            'message' => 'Reserved funds released back to balance',
            'data' => $wallet,
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    // HELPER METHODS
    public function PostApiHelper($fields, $url, $token)
    {
        // Demo test money never reaches LIPR: the demo ledger answers (or refuses a payment that would mix with real money)
        if (($demo = \App\Service\Demo\DemoMoney::intercept('POST', $url, (array) $fields)) !== null) {
            return json_encode($demo);
        }

        $fields_string = json_encode($fields);
        //open connection
        $ch = curl_init();
        curl_setopt($ch,CURLOPT_URL, $url);
        curl_setopt($ch,CURLOPT_POST, true);
        curl_setopt($ch,CURLOPT_POSTFIELDS, $fields_string);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            "Authorization: Bearer ".$token,
            "Cache-Control: no-cache",
            'Content-Type: application/json'
        ));
        //So that curl_exec returns the contents of the cURL; rather than echoing it
        curl_setopt($ch,CURLOPT_RETURNTRANSFER, true);
        $ApiResponse = curl_exec($ch);
        return $ApiResponse;
    }
}
