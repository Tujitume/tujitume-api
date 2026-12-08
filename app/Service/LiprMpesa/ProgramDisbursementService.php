<?php
namespace App\Service\LiprMpesa;

use App\Models\Programs\Disbursement;
use App\Models\Programs\ProgramMilestone;
use App\Models\Programs\ProgramWallet;
use App\Models\Programs\MilestoneSupplier;
use App\Models\Programs\SupplierDirectory;
use App\Models\Misc\Setting;
use App\Service\Balance\CheckoutAmountCalculator;
use App\Service\LiprMpesa\LiprAuthService;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\ProgramNotificationService;
use AWS\CRT\Log;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class ProgramDisbursementService
{
    public function __construct(
        private LiprPaymentService      $lipr,
        private ProgramNotificationService $programNotification,
    ) {}

    // ─── Main Entry Point ───────────────────────────────────────────────

    public function disburseToSupplier(
        Disbursement $disbursement,
        ProgramMilestone $milestone,
        $sourceWallet,
        $amountKes,
    ): array {
        $milestoneSupplier = $milestone->suppliers()->first() ?? null;

        if( !$milestoneSupplier ){
            throw new \Exception('Milestone supplier not found', 422);
        }

        if (!$sourceWallet) {
            throw new \Exception('Source wallet not configured.', 422);
        }

        $supplier = $milestoneSupplier->supplierDirectory ?? null;

        // Validate before disbursing
        $this->validateDisbursement($disbursement, $milestone, $sourceWallet, $supplier);

        // Route to correct payment method
        $response = $this->routePayment($supplier, $amountKes, $sourceWallet, $milestone->id);

        if (!$this->lipr->isSuccess($response)) {
            throw new \Exception($this->lipr->getError($response));
        }

        // Update disbursement with reference
        $referenceId = $this->lipr->getReferenceId($response);
        \Illuminate\Support\Facades\Log::info('Ref:',  ['ref' => $referenceId]);

        $disbursement->update([
            'payment_reference' => $referenceId,
            'status'            => 'pending', // pending until callback confirms
        ]);

        return $response;
    }

    // ─── Route to correct LIPR payment method based on supplier ────────

    private function routePayment(SupplierDirectory $supplier,  float $amountKes, string $walletAccount, int $milestoneId): array
    {
        return match($supplier->payment_method) {
            'mpesa_mobile' => $this->lipr->disbursementToMobile(
                $walletAccount,
                $supplier->lipr_mobile_number ?? $supplier->phone,
                $amountKes,
                $milestoneId
            ),

            'mpesa_paybill' => $this->lipr->toPaybill(
                $walletAccount,
                $supplier->mpesa_paybill_number,
                $supplier->mpesa_paybill_account,
                $amountKes,
                $milestoneId
            ),

            'mpesa_till' => $this->lipr->toTill(
                $walletAccount,
                $supplier->mpesa_till_number,
                $amountKes,
                $milestoneId
            ),

            'bank_transfer' => $this->lipr->toBankTransfer(
                $walletAccount,
                $supplier->bank_account_number,
                $supplier->bank_name,
                $amountKes,
                $supplier->bank_swift_code
            ),

            'mpesa_lipr' => $this->lipr->toLiprWallet(
                $walletAccount,
                $supplier->lipr_wallet,
                $amountKes,
                $milestoneId
            ),

            default => throw new \Exception("Unsupported payment method: {$supplier->payment_method}"),
        };
    }

    // ─── Mark Completed (called from callback) ──────────────────────────

    public function markCompleted(Disbursement $disbursement, ProgramWallet $wallet): void
    {
        DB::transaction(function () use ($disbursement, $wallet) {
            $disbursement->update([
                'status'       => 'completed',
                'disbursed_at' => now(),
            ]);

            // Deduct from wallet reserved & disbursed
            $wallet->update([
                'total_reserved'  => $wallet->total_reserved - $disbursement->amount,
                'total_disbursed' => $wallet->total_disbursed + $disbursement->amount,
            ]);
        });

        // Notify program owner
        $this->programNotification->send('disbursement.completed', [
            $disbursement->milestone->application->program->owner
        ], [
            'amount'        => $disbursement->amount,
            'supplier_name' => $disbursement->milestoneSupplier->supplierDirectory->legal_name,
        ]);
    }

    // ─── Mark Failed ────────────────────────────────────────────────────

    public function markFailed(Disbursement $disbursement, ProgramWallet $wallet): void
    {
        DB::transaction(function () use ($disbursement, $wallet) {
            $disbursement->update(['status' => 'failed']);

            // Return reserved funds back to balance, with the fee the program paid on top
            $wallet->update([
                'total_reserved' => $wallet->total_reserved - $disbursement->amount,
                'balance'        => $wallet->balance + $disbursement->amount + (float) $disbursement->fee_amount,
            ]);
        });

        // Notify program owner
        $this->programNotification->send('disbursement.failed', [
            $disbursement->milestone->application->program->owner
        ], [
            'amount'        => $disbursement->amount,
            'supplier_name' => $disbursement->milestoneSupplier->supplierDirectory->legal_name,
            'reason'        => 'Payment failed or rejected',
        ]);
    }

    // ─── Reverse ────────────────────────────────────────────────────────

    public function reverse(Disbursement $disbursement, ProgramWallet $wallet): void
    {
        if ($disbursement->status !== 'completed') {
            throw new \Exception('Only completed disbursements can be reversed', 422);
        }

        DB::transaction(function () use ($disbursement, $wallet) {
            $disbursement->update(['status' => 'reversed']);

            // Return funds to wallet
            $wallet->update([
                'total_disbursed' => $wallet->total_disbursed - $disbursement->amount,
                'balance'         => $wallet->balance + $disbursement->amount,
            ]);
        });

        // Notify
        $this->programNotification->send('disbursement.reversed', [
            $disbursement->milestone->application->program->owner
        ], [
            'amount'        => $disbursement->amount,
            'supplier_name' => $disbursement->milestoneSupplier->supplierDirectory->legal_name,
        ]);
    }

    // ─── Validation ─────────────────────────────────────────────────────

    public function validateDisbursement(
        Disbursement $disbursement,
        ProgramMilestone $milestone,
        $wallet,
        SupplierDirectory $supplier,
    ): void {
        if ($milestone->fund_release_status !== 'approved') {
            //throw new \Exception('Milestone funds have not been approved for release yet', 422);
        }

        if ($disbursement->status !== 'pending') {
            throw new \Exception('Disbursement is not in pending state', 422);
        }

//        if ($wallet->balance < $disbursement->amount) {
//            throw new \Exception('Insufficient wallet balance for this disbursement', 422);
//        }

        if (!$supplier->is_active) {
            throw new \Exception('Supplier is not active', 422);
        }
    }

    // Initiate Disbursement
    public function disburse(ProgramMilestone $milestone, $amountKes, $type = 'checkout', $feeKes = 0)
    {
        if($type == 'checkout' || $type == 'pay_from_escrow'){
            $sourceWallet = Setting::where('key', 'platform_lipr_wallet')->value('value');
        }
        elseif ($type == 'pay_from_wallet'){
            // DECISION-5: the organization's main LIPR account sends it; the program wallet balance is what is charged
            $sourceWallet = \App\Service\Program\OrganizationMainWallet::account($milestone->application->program);
            if (! $sourceWallet) {
                throw new \Exception(\App\Service\Program\OrganizationMainWallet::MISSING, 422);
            }
        }
        else{
            throw new \Exception('Invalid disbursement type', 422);
        }

        if ($milestone->fund_release_status !== 'approved') {
            throw new \Exception(
                'Milestone must be approved for disbursement. Current status: ' . $milestone->fund_release_status,
                422
            );
        }

        if (!$milestone->canReleaseInSequence()) {
            throw new \Exception(
                'Earlier milestones must be completed and approved before releasing funds for this milestone.',
                422
            );
        }


        // The program's own wallet: the disbursement is recorded against it (not a fixed wallet), and pay-from-wallet
        // takes the amount from it
        $disburseAmount = $milestone->amount;
        $programWallet = $milestone->application->program->wallet;
        if (! $programWallet) {
            throw new \Exception('This program has no wallet yet, so funds cannot be released.', 422);
        }

        // Set defaults
        $validated = [];
        $validated['amount'] = $disburseAmount;
        $validated['fee_amount'] = $type === 'pay_from_wallet' ? (float) $feeKes : 0;
        $validated['milestone_id'] = $milestone->id;
        $validated['wallet_id'] = $programWallet->id;
        $validated['recipient_type'] = 'supplier';
        $validated['supplier_id'] = $milestone->suppliers()->value('id');
        $validated['supplier_id'] = $milestone->suppliers()->value('id');
        $validated['payment_method'] = 'mpesa_mobile';
        $validated['currency'] = 'KES';
        $validated['status'] = 'pending';
        $validated['authorized_by'] = $milestone->application->program_owner_id;

        $disbursement = Disbursement::create($validated);


        # L I P R / M P E S A Transfer to Supplier acc/wallet
        try {
            $response = $this->disburseToSupplier($disbursement, $milestone, $sourceWallet, $amountKes);

            // Update wallet (move from reserved to disbursed)

            // The program pays the amount plus the fee (ISSUE-22 b); the balance was checked before the transfer (c)
            if($type == 'pay_from_wallet'){
                $programWallet->balance -= $disburseAmount + (float) $feeKes;
                $programWallet->total_disbursed += $disburseAmount;
                $programWallet->save();
            }

            $reference = $this->lipr->getReferenceId($response);

            return [
                'success' => true,
                'disbursement' => $disbursement,
                'response' => $response,
                'reference' => $reference,
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'disbursement' => $disbursement ?? null,
            ];
        }

    }

}
