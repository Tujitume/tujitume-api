<?php
namespace App\Service\LiprMpesa;

use App\Service\LiprMpesa\LiprAuthService;
use Illuminate\Support\Facades\Http;

class LiprPaymentService
{
    private string $basePath;
    private string $callbackUrl;

    public function __construct(
        private LiprAuthService $liprAuth,
    ) {
        $this->basePath    = config('services.lipr.base_path');
        $this->callbackUrl = \App\Service\LiprMpesa\LiprCallback::url('/lipr-callback');
    }

    // ─── Payment Type Methods ───────────────────────────────────────────

    public function toMobile(string $walletAccount, string $customerAccNumber, float $amountKes, ?int $milestoneId = null): array
    {
        $fields = [
            "requestId" => 'stk-' . now()->format('YmdHis') . '-' . uniqid(),
            "resultUrl" => \App\Service\LiprMpesa\LiprCallback::url('/lipr-callback'),
            "timeoutUrl" => \App\Service\LiprMpesa\LiprCallback::url('/lipr-callback/timeout'),
            "metadata" => [ "listingId" => $milestoneId ],

            "wallet" => $walletAccount,
            "narration" => 'Mobile Money Transfer',
            "customerAccountNumber" => $this->sanitizePhone($customerAccNumber),
            "recipients" => [
                [
                    "amount" => $amountKes, "account" => $this->sanitizePhone($customerAccNumber) // can be multiple with [],[]
                ]
            ]
        ];

        return $this->disburse('to_mobile', $fields);
    }

    public function disbursementToMobile(string $walletAccount, string $customerAccNumber, float $amountKes, ?int $milestoneId = null): array
    {
        if( !$customerAccNumber ){
            throw new \Exception('Customer account number is required for mobile disbursement', 422);
        }

        $fields = [
            "requestId" => 'stk-' . now()->format('YmdHis') . '-' . uniqid(),
            "resultUrl" => \App\Service\LiprMpesa\LiprCallback::url('/lipr-callback/transfer-to-supplier'), //leg 2 callback for direct disburse
            "timeoutUrl" => \App\Service\LiprMpesa\LiprCallback::url('/lipr-callback/timeout'),
            "metadata" => ["listingId" => $milestoneId],

            "wallet" => $walletAccount,
            "narration" => 'Disbursement Mobile Money Transfer',
            "customerAccountNumber" => $this->sanitizePhone($customerAccNumber),
            "recipients" => [
                [
                    "amount" => $amountKes,
                    "account" => $this->sanitizePhone($customerAccNumber) // can be multiple with [],[]
                ]
            ]
        ];

        return $this->disburse('to_mobile', $fields);
    }

    public function toPaybill(string $walletAccount, string $paybillNumber, string $paybillAccount, float $amountKes, ?int $milestoneId = null): array
    {
        $fields = $this->resultFields($milestoneId) + [
            "wallet" => $walletAccount,
            "narration" => 'Mobile Money Transfer',
            // ISSUE-22 (owner): the supplier's own paybill: businessNumber is the paybill, account is their account reference
            "recipients" => [
                [
                    "amount" => $amountKes,
                    "account" => trim($paybillAccount),
                    "businessNumber" => trim($paybillNumber),
                ]
            ]
        ];
        return $this->disburse('to_paybill', $fields);
    }

    public function toTill(string $walletAccount, string $tillNumber, float $amountKes, ?int $milestoneId = null): array
    {
        $fields = $this->resultFields($milestoneId) + [
            "wallet" => $walletAccount,
            "narration" => 'Mobile Money Transfer',
            "recipients" => [
                [
                    "amount" => $amountKes, "account" => $tillNumber // till / Buy Goods number
                ]
            ]
        ];

        return $this->disburse('to_till', $fields);
    }

    public function toBankTransfer(string $walletAccount, string $bankAccount, string $bankName, float $amountKes, string $swiftCode = null): array
    {
        $fields = [
            "requestId" => 'stk-' . now()->format('YmdHis') . '-' . uniqid(),
            "resultUrl" => $this->callbackUrl,
            "timeoutUrl" => $this->callbackUrl . '/timeout',
            "wallet" => $walletAccount, //2547XXXXXXXX
            "narration" => 'Mobile Money Transfer',
            "recipients" => [
                [
                    "amount" => $amountKes,
                    "account" => "1234567890", // bank account number
                    "bankId" => 12, // Lipr bank ID
                    "bankBranch" => "001", // branch code (if required)
                    "accountName" => "Jane"
                ]
            ]
        ];

        return $this->disburse('to_till',$fields);
    }

    public function toLiprWallet(string $walletAccount, string $recipientWallet, float $amountKes, int $milestoneId): array
    {
        $fields = [
            "requestId" => 'stk-' . now()->format('YmdHis') . '-' . uniqid(),
            "resultUrl" => \App\Service\LiprMpesa\LiprCallback::url('/lipr-callback/transfer-to-supplier'), //leg 2 callback for direct disburse
            "timeoutUrl" => \App\Service\LiprMpesa\LiprCallback::url('/lipr-callback/timeout'),
            "metadata" => ["listingId" => $milestoneId],

            "recipients" => [
                [
                    "amount" => $amountKes,
                    "account" => $recipientWallet // can be multiple with [],[]
                ]
            ],
            "narration" => 'Disbursement wallet transfer',
            "wallet" => $walletAccount, // source wallet (tujitume wallet)        
        ];

        return $this->disburse('to_wallet', $fields);
    }

    /**
     * Where LIPR sends a payout's result. F-900: a milestone payout (paybill or till, as the mobile and wallet ones
     * already did) goes to the milestone callback with the milestone id, which releases the milestone; it used to go to
     * the generic callback, so a supplier paid by paybill or till left its milestone "processing" for ever. Other
     * payouts (withdrawals) keep the generic callback.
     */
    private function resultFields(?int $milestoneId): array
    {
        $fields = ["requestId" => 'stk-' . now()->format('YmdHis') . '-' . uniqid()];
        if ($milestoneId) {
            return $fields + [
                "resultUrl" => LiprCallback::url('/lipr-callback/transfer-to-supplier'),
                "timeoutUrl" => LiprCallback::url('/lipr-callback/timeout'),
                "metadata" => ["listingId" => $milestoneId],
            ];
        }

        return $fields + ["resultUrl" => $this->callbackUrl, "timeoutUrl" => $this->callbackUrl . '/timeout'];
    }

    // ─── Core Disburse ──────────────────────────────────────────────────

    public function disburse(string $payment_type, array $paymentFields): array
    {
        $token = null;

        if($payment_type === 'to_mobile') {
            $url   = $this->basePath . '/partners/v1/payments/mobile-money/send';
        }

        elseif($payment_type === 'to_paybill') {
            $url   = $this->basePath . '/partners/v1/payments/mobile-money/paybill';
        }

        elseif($payment_type === 'to_till') {
            $url   = $this->basePath . '/partners/v1/payments/mobile-money/till';
        }
        
        elseif ($payment_type === 'to_wallet') {
            $url   = $this->basePath . '/partners/v1/payments/lipr';
        }

        elseif($payment_type === 'to_bank') {
            $url   = $this->basePath . '/partners/v1/payments/bank-transfer/send';
        }

        else {
            throw new \Exception('Invalid payment type specified');
        }


        $fields =  $paymentFields;

        // Demo test money never reaches LIPR: the demo ledger answers (or refuses a payment that would mix with real money)
        if (($demo = \App\Service\Demo\DemoMoney::intercept('POST', $url, $fields)) !== null) {
            return $demo;
        }

        $token = $this->liprAuth->authorize();
        $response = $this->post($url, $fields, $token);
        $decoded  = json_decode($response, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Invalid response from LIPR API');
        }

        return $decoded;
    }


    // ─── Response Helpers ───────────────────────────────────────────────

    public function isSuccess(array $response): bool
    {
        return (
            ($response['success'] ?? false) === true
            ||
            ($response['data'][0]['success'] ?? false) === true
            ||
            ($response['data']['success'] ?? false) === true
        );
    }

    /**
     * The provider's refusal as one plain sentence (ISSUE-22 e): never the raw JSON. LIPR answers in several shapes
     * (data[0].reason, error, errors, message, or a JSON string inside them).
     */
    public function getError(array $response): string
    {
        $raw = $response['data'][0]['reason'] ?? $response['error'] ?? $response['errors'] ?? $response['message'] ?? null;
        if (is_string($raw) && str_starts_with(ltrim($raw), '{')) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) $raw = $decoded['message'] ?? $decoded['error'] ?? $decoded['reason'] ?? null;
        }
        if (is_array($raw)) {
            $raw = implode(' ', array_filter(array_map(fn ($v) => is_string($v) ? $v : (is_array($v) ? implode(' ', array_filter($v, 'is_string')) : null), $raw)));
        }
        $raw = is_string($raw) ? trim($raw) : '';

        return $raw !== ''
            ? 'The payment provider refused the transfer: ' . rtrim($raw, '.') . '.'
            : 'The payment provider refused the transfer. Please try again, or contact support if it keeps happening.';
    }

    public function getStatusCode(array $response): int
    {
        return $response['status_code'] ?? $response['status']?? 500;
    }

    public function getReferenceId(array $response): ?string
    {
        return $response['data'][0]['reference'] ?? $response['data']['reference'] ?? null;
    }

    // ─── Helpers ────────────────────────────────────────────────────────

    private function sanitizePhone(string $phone): string
    {
        return preg_replace('/\D/', '', $phone);
    }

    private function post(string $url, array $fields, string $token): string
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($fields));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "Authorization: Bearer {$token}",
            "Cache-Control: no-cache",
            "Content-Type: application/json",
        ]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        $result = curl_exec($ch);

        if (curl_errno($ch)) {
            throw new \Exception('LIPR API connection failed: ' . curl_error($ch));
        }

        curl_close($ch);

        return $result;
    }
}
