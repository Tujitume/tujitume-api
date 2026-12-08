# G — LIPR / M-Pesa payments: discovery notes for the program flow harness

Repo: `d:\Projects\Tujitume Split\tujitume-api` (Laravel 10, PHP 8). Read-only discovery, 2026-12-06, against the working
tree (it has uncommitted changes, so line numbers can drift a few lines). Paths are relative to the repo root.
The default LIPR API key, secret and subscription key hard-coded in `config/services.php` are REDACTED here on purpose.

Sections: 0 wiring · (a) outbound calls · (b) callbacks · (c) signature · (d) polling · (e) fees and currency · (f) risks.

---------------------------------------------------------------------------------------------------------------------

## 0. Wiring you need first

| Item | Value (verbatim) | Where |
|---|---|---|
| Base URL | `'base_path' => env('LIPR_BASE_PATH','https://api.sandbox.lipr.io')` | config/services.php:90-99 |
| Credentials | `api_key`, `api_secret`, `subscription_key` from env, with hard-coded defaults (REDACTED) | same |
| Callback secret | `'callback_secret' => env('LIPR_CALLBACK_SECRET')` — unset means the app key is used | same |
| Callback check switch | `'verify_callbacks' => env('LIPR_VERIFY_CALLBACKS', true)` | same |
| Host put in callback URLs | `'api_url' => env('API_URL','http://127.0.0.1:8000/api/')` | config/app.php:33 |
| Local `.env` | `API_URL=http://127.0.0.1:8000/api/`, `QUEUE_CONNECTION=database`, `COMMERCIAL_ENABLED=true`, no `LIPR_*` keys | .env |
| Middleware alias | `'lipr.callback' => VerifyLiprCallback::class` | app/Http/Kernel.php:83 |
| Platform wallet | setting `platform_lipr_wallet` = `'Txuehls73y43fb7373y4rhdrf'` (seeded) | PlatformSettingSeeder |
| Platform fee | setting `tujitume_fee` = `5.00` (seeded) | PlatformSettingSeeder |
| Commercial | `enabled` = `(bool) env('COMMERCIAL_ENABLED', false)`; `mpesa.callback_path` = `'/lipr-callback/commercial'`; `mpesa.stk_timeout_seconds` = 30; `fx.source_url` = `env('COMMERCIAL_FX_URL','https://api.frankfurter.dev/v2/rates?base=USD')`; `fx.max_age_hours` = 24 | config/commercial.php |

URL building:
- Almost every caller does `config('services.lipr.base_path') . '/partners/v1/...'`.
- `OrganizationWalletLipr::post` does `rtrim((string) config('services.lipr.base_path'), '/') . $path`.
- `LiprAuthService::transactions` does `$base_path . "partners/v1/app_transactions/{$transactionId}"` (no slash; never called).
- With the harness base `http://127.0.0.1:8787/` (trailing slash) the app requests `//partners/...`. The stub must collapse
  repeated slashes (the current `lipr-stub-server.php` does).

Auth before every call: each business call first calls `LiprAuthService::authorize()`; the token is never cached. So the
stub sees one `POST /partners/v1/auth/token` before every business request. Note that a successful
disbursement-direct CALLBACK itself makes an auth call plus the leg-2 transfer before it answers.

Request headers sent to LIPR:
- curl callers: `Authorization: Bearer <token>`, `Cache-Control: no-cache`, `Content-Type: application/json`
  (OrganizationWalletLipr sends only `Authorization` and `Content-Type`).
- Commercial (Http facade): `withToken($token)`, `acceptJson()`, `Cache-Control: no-cache`.
- Auth (Http facade): `acceptJson()`, `Subscription-Key: <services.lipr.subscription_key>`.

---------------------------------------------------------------------------------------------------------------------

## (a) Outbound call catalogue

### a.1 Overview table

"Success test" is the exact condition in code. "No timeout" means curl with no `CURLOPT_TIMEOUT` (the request waits forever).

| # | Caller (file:line) | App trigger | Transport | LIPR call | Success test | Reference → stored in | resultUrl given to LIPR |
|---|---|---|---|---|---|---|---|
| A0 | `LiprAuthService::authorize` app/Service/LiprMpesa/LiprAuthService.php:9 | before every call below | Http, `timeout(15)` | `POST {base}/partners/v1/auth/token` | `$response->successful()` and `isset($responseData['data']['accessToken'])` | token returned, not stored | — |
| A1 | `CheckoutMpesaController::initiate_payment` app/Http/Controllers/CheckoutMpesaController.php:78 (curl in `sendInitiatePaymentRequest` :454) | `POST /api/v1/lipr/initiate-payment` | curl, no timeout | `POST {base}/partners/v1/payments/mobile-money/stk` | `self::liprRefusal($result)` returns null (:439) | breadth-first search of the whole reply for `reference_id, referenceId, reference, transaction_id, transactionId` → `lipr_payments.reference_id` (pending row) | depends on `purpose` (a.2) |
| A2 | `OrganizationWalletLipr::createAccount` app/Service/Program/OrganizationWalletLipr.php:14 | `POST /api/v1/programs/organization-wallet/setup` | curl, 30 s | `POST {base}/partners/v1/wallets` | `($response['status'] ?? null) === 200` and `! empty($response['data']['account'])` | `data.account` → `organizations.lipr_wallet` | — |
| A3 | `OrganizationWalletLipr::stkDeposit` same file :29 | `POST /api/v1/programs/organization-wallet/deposit` | curl, 30 s | `POST {base}/partners/v1/payments/mobile-money/stk` | `$response['data'][0]['success'] ?? false` is truthy | `data[0].reference` → returned to the client only; NO DB row | `/lipr-callback` |
| A4 | `ProgramWalletController::deposit` app/Http/Controllers/Program/ProgramWalletController.php:105 (curl `PostApiHelper` :320) | `POST /api/v1/programs/wallets/{wallet}/deposit` | curl, no timeout | `POST {base}/partners/v1/payments/mobile-money/stk` | not `$response['success'] == false` | nothing stored; reply returned as `data` | `/lipr-callback` |
| A5 | `LiprW2W::send` app/Service/LiprMpesa/LiprW2W.php:24 | release-funds (direct_to_applicant), disbursement-direct leg 2, OrganizationWithdrawal, AuditFee, bulk milestone poll | curl, no timeout | `POST {base}/partners/v1/wallets/transfer` | `isset($result['status']) && $result['status'] === 200` (integer) | `$result['data']['referenceId'] ?? $result['referenceId'] ?? $fields['requestId']` → `disbursements.payment_reference` (program milestone); see callers | `options.result_url`, else `/lipr-callback/transfer-to-supplier` for a ProgramMilestone, else `/lipr-callback/transfer` |
| A6 | `LiprW2W::sendReviewerPayment` same file :131 | `ReviewerPaymentService::pay` | curl, no timeout | `POST {base}/partners/v1/wallets/transfer` | `isset($result['status']) && $result['status'] === 200` | none returned, none stored | `/lipr-callback/reviewer-payment` |
| A7 | `LiprPaymentService::disburse` app/Service/LiprMpesa/LiprPaymentService.php:152 via `ProgramDisbursementService::disburseToSupplier` app/Service/LiprMpesa/ProgramDisbursementService.php:29 | release-funds (direct_to_supplier), disbursement-direct leg 2 | curl `post` (:245), no timeout | `POST {base}/partners/v1/payments/mobile-money/send` \| `/mobile-money/paybill` \| `/mobile-money/till` \| `/partners/v1/payments/lipr` | `isSuccess` (:196) | `getReferenceId` (:233) → `disbursements.payment_reference` | `/lipr-callback/transfer-to-supplier` (mobile, lipr wallet); `/lipr-callback` (paybill, till, bank) |
| A8 | `CommercialMpesaService::initiate` app/Modules/Commercial/Billing/CommercialMpesaService.php:43 | `POST /api/v1/commercial/org/payments/mpesa/initiate` | Http, `timeout(30)` | `POST {base}/partners/v1/payments/mobile-money/stk` | 2xx, body is an array, `($body['success'] ?? true) !== false`, `($body['data'][0]['success'] ?? true) !== false` | depth-first `findReference` (same 5 keys) else requestId → `commercial_payments.reference`; `meta.request_id`, `meta.fx_rate` | `/lipr-callback/commercial` |
| A9 | `AccountController::lipr_subscription_initiate` app/Http/Controllers/Account/AccountController.php:211 | `POST /api/v1/lipr-subscription-initiate` | curl | STK | refused when `status !== 200` or `first.success === false` | not stored at initiation | `/lipr-callback` |
| A10 | `WalletController::lipr_deposit` app/Http/Controllers/Account/WalletController.php:319 | `POST /api/v1/lipr/deposit` | curl | STK (with `customerAccountNumber`) | needs `data[0].success`, else 500 `'Invalid response from lipr.'` | `data[0].reference` → pending `lipr_payments` row, `transaction_id` `'pending-'.ref`, purpose `deposit` | `/lipr-callback` |
| A11 | `WalletController::create_wallet` :66 (via `lipr_onboarding` :123) | `POST /api/v1/lipr-onboard` | curl | `POST {base}/partners/v1/wallets` | `status` 200 | `data.account` → `users.lipr_wallet` | — |
| A12 | `RetrieveBalanceService::lipr` app/Service/Balance/RetrieveBalanceService.php:37 | WalletController:293, AccountController:423 | curl | `GET {base}/partners/v1/wallets/{wallet}` | `status === 200` or `success` | `availableOf` reads `availableBalance`, `available_balance`, `balance`, `currentBalance` (or the same under `wallet`) | — |
| A13 | `LiprPaymentService::toMobile` :21 / `toPaybill` :68 / `toTill` :88 | WithdrawController (`/api/v1/lipr/initiate-withdraw`, `/paybill-initiate-withdraw`, `/till-initiate-withdraw`) — user withdrawals, not program flow, not traced further | curl | send / paybill / till | `isSuccess` | — | `/lipr-callback` |
| A14 | `LiprAuthService::transactions` :50 | NEVER CALLED | Http, `timeout(30)` | `GET {base}partners/v1/app_transactions/{id}` | — | — | — |
| A15 | `LiprPreviewService` | `GET /api/v1/lipr/preview` (frontend does not use it) | — | `/partners/v1` + `/payments/{bank,mobile-money/send,mobile-money/paybill,mobile-money/till,mobile-money/pochi,mobile-money/stk,lipr}/preview`, `/wallets/transfer/preview` | — | — | — |
| A16 | `MpesaTransfer` | NEVER INVOKED | — | `/partners/v1/payments/disburse` | — | — | — |

### a.2 Request bodies and app-side behaviour (verbatim)

#### A0 Auth — `LiprAuthService::authorize` (:9)
```php
$endpoint = $base_path . "/partners/v1/auth/token";
$payload = ['apiKey' => config('services.lipr.api_key'), 'apiSecret' => config('services.lipr.api_secret')];
$response = Http::timeout(15)->acceptJson()->withHeaders(['Subscription-Key' => config('services.lipr.subscription_key')])->post($endpoint, $payload);
```
- Failure messages: `'Failed to authorize with LIPR API.'` (non-2xx), `'Authorization token missing from LIPR response.'`.
- On failure it returns `response()->json(['status' => 400, 'message' => $e->getMessage()], 400)` — a JsonResponse OBJECT,
  not a string. curl callers then string-cast it into the `Authorization` header; `LiprPaymentService::post(string $url,
  array $fields, string $token)` gets a TypeError; Commercial checks `is_string($token)` and throws `mpesa_unavailable`.

#### A1 Checkout STK — `CheckoutMpesaController::initiate_payment` (:78)
Body (`buildInitiatePaymentPayload` :422):
```php
'requestId' => 'stk-' . now()->format('YmdHis') . '-' . uniqid(),
'resultUrl' => $callbackUrl,
'timeoutUrl' => \App\Service\LiprMpesa\LiprCallback::url('/lipr-callback/timeout'),
'metadata' => ['listingId' => $request->listing_id],
'wallet' => $platform_wallet, // escrow(test), tujitume(prod)
'narration' => $request->purpose,
'recipients' => [[
    'amount' => $amountKes,
    'account' => $request->acc_number,
]],
```
App request validation (`validateInitiatePaymentRequest` :247):
- normal: `'amount' => 'required|numeric'`, `'acc_number' => 'required'`, `'purpose' => 'required|string'`,
  `'amountKes' => 'numeric|required_if:purpose,bids'`, `'purpose_text' => 'required|string'`, `'listing_id' => 'required|numeric'`.
- `program_milestone_bulk`: same but `'amountKes' => 'numeric'` and `'listing_id' => 'required'` (array of application ids).

Program purposes (`resolveInitiatePaymentDetails` :272). Amount sent = `round($amount, 0)` for `program_milestone_bulk`,
`program_milestone`, `program_disbursement_escrow`, `capital_milestone`, `reviewer_payment`; otherwise `round($amountKes, 0)`
(`calculateInitiatePaymentAmount` :401). The client's `amount` is NOT used for these purposes.

| purpose | `listing_id` (→ `metadata.listingId`) | amount the app computes | resultUrl | refusals (verbatim message, HTTP code) |
|---|---|---|---|---|
| `program_milestone` | milestone id | `$milestone->amount` | `/lipr-callback/disbursement-direct` | `'Unauthorized'` 403 (not `application.program_owner_id`); `'Milestone is not ready for fund release.'` 422 (`fund_release_status !== 'approved'`); `'Earlier milestones must be completed and approved before paying this milestone.'` 422 (`! canReleaseInSequence()`) |
| `program_disbursement_escrow` | milestone id | `application.total_amount_requested ?? application.awarded_amount`; if any non-template milestone of the app is already `released`: sum of non-template milestones whose `fund_release_status != 'released'` | `/lipr-callback/disbursement-escrow` | `'Unauthorized'` 403 |
| `reviewer_payment` | reviewer order id | `$order->fee_amount` (also `order.fee_kes = $amountKes`) | `/lipr-callback/reviewer-payment` | `'Unauthorized'` 403 (not `program.user_id`); `'Already paid'` 422; `'Reviewer has not delivered work yet'` 422 (work_status not delivered/approved); `'Reviewer does not have a LIPR wallet configured'` 422 |
| `program_milestone_bulk` | array of application ids | per app, the amount of its first unreleased milestone, summed | `/lipr-callback` (default) | — |
| anything unknown | — | — | — | `'Invalid purpose'` 400 → returned as 500 (400 is not in the 403/404/422 list) |

Other app responses:
- no platform wallet setting → 404 `{"message":"Tujitume platform lipr account not found."}`
- amount ≤ 0 → 422 `{"message":"The amount to pay could not be worked out."}`
- LIPR refusal → 422 `{"message":"The M-Pesa payment could not start: <reason>.","liprResponse":<reply>}`
- success → 200 `{"liprResponse": <LIPR reply verbatim>}`
- `ValidationException` → 422 `{"message":"Validation failed.","errors":{...}}`
- other exception → 500 `{"message":"Something went wrong, please try again later."}`

Refusal test (`liprRefusal` :439), verbatim:
```php
if (! is_array($result)) { return 'M-Pesa could not be reached'; }
$first = $result['data'][0] ?? null;
if (($result['status'] ?? null) !== 200 || ($result['success'] ?? true) === false || (is_array($first) && ($first['success'] ?? true) === false)) {
    $reason = (is_array($first) ? ($first['reason'] ?? null) : null) ?? $result['message'] ?? $result['error'] ?? 'M-Pesa refused the request';
    return is_string($reason) ? rtrim($reason, '.') : 'M-Pesa refused the request';
}
return null;
```
Unit test tests/Unit/Payments/LiprRefusalTest.php: `null` → `'M-Pesa could not be reached'`;
`['status' => 400, 'message' => 'Invalid wallet']` → `'Invalid wallet'`;
`['status' => 200, 'data' => [['success' => false, 'reason' => 'Insufficient funds.']]]` → `'Insufficient funds'`;
`['status' => 200, 'data' => [['success' => true, 'reference' => 'R1']]]` → null.
NOTE: `status` must be the integer 200 at the top level, or the call counts as refused.

Pending row (`rememberPaymentIntent` :150): breadth-first over the reply (top level first) for keys
`'reference_id', 'referenceId', 'reference', 'transaction_id', 'transactionId'`; then
`LiprPayment::firstOrNew(['reference_id' => $reference])`; a NEW row gets `user_id = Auth::id()`, `purpose = <purpose>`,
`status = 'pending'`, `transaction_id = 'PENDING-'.$reference`, `amount = $amountKes`,
`amount_usd = $kesToUsd ? round($amountKes * $kesToUsd, 2) : null`. An EXISTING row keeps its user/purpose/status.
Any Throwable → `Log::warning('Could not record the payment intent: '...)` and no row.

#### A2 Organization wallet account — `OrganizationWalletLipr::createAccount` (:14)
```php
$this->post('/partners/v1/wallets', [
    'parentWalletAccount' => 'tujitume',
    'walletName' => $organization->display_name ?: $organization->name,
    'walletDescription' => 'Tujitume organization wallet',
]);
```
Setup endpoint `OrganizationWalletController::setup` (:66): already set → `'The organization wallet is already set up.'`;
KYC not verified → 422 `"Verify your organization's KYC first; the organization wallet needs it."`; refused → 422
`'The payment provider refused: <reason>.'`; success → `'Organization wallet set up.'` with `data` = `OrgWallet::summary`.

#### A3 Organization wallet STK deposit — `OrganizationWalletLipr::stkDeposit` (:29)
```php
$this->post('/partners/v1/payments/mobile-money/stk', [
    'requestId' => 'stk-' . now()->format('YmdHis') . '-' . uniqid(),
    'resultUrl' => \App\Service\LiprMpesa\LiprCallback::url('/lipr-callback'),
    'timeoutUrl' => \App\Service\LiprMpesa\LiprCallback::url('/lipr-callback/timeout'),
    'wallet' => $organization->lipr_wallet,
    'narration' => 'Organization wallet deposit',
    'customerAccountNumber' => $phone,
    'recipients' => [['amount' => $amount, 'account' => $phone]],
]);
```
- No `metadata`. `$amount = round((float) $data['amount'], 2)`, `$phone = preg_replace('/\D/', '', $data['phone'])`.
- Controller `OrganizationWalletController::deposit` (:85) validates `'amount' => 'required|numeric|min:10', 'phone' => 'required|string|max:20'`;
  caller must be able to manage the organization; empty `organizations.lipr_wallet` → 422 `OrgWallet::MISSING` =
  `"Your organization wallet is not set up yet, so program payments cannot be sent. A Super Admin can set it up under Organization wallet."`
- Refusal message (`plain()`): `'The payment provider refused: ' . <data[0].reason ?: message ?: error, trailing '.' trimmed, or 'no reason given'> . '.'` → 422.
- Success: `{"message":"Check the phone to approve the payment.","reference":"<REF>"}`; the `program.response` wrapper turns
  it into `{"success":true,"message":"Check the phone to approve the payment.","data":{"reference":"<REF>"}}`.
  Frontend reads `res.data?.data?.reference` and polls 12 × 5 s.
- tests/Feature/.../OrganizationWalletLiprTest stub reply (verbatim): `['status'=>200,'message'=>'Transactions initiated successfully','data'=>[['reference'=>null,'success'=>false,'reason'=>'Maximum amount allowed for this transaction is KES 250,000']]]`
  → `'The payment provider refused: Maximum amount allowed for this transaction is KES 250,000.'`

#### A4 Program wallet STK deposit — `ProgramWalletController::deposit` (:105) — DEAD FLOW
- Body: `requestId`, `resultUrl` `/lipr-callback`, `timeoutUrl`, (metadata commented out), `"wallet" => $wallet->lipr_wallet`,
  `"narration" => $request->purpose`, `"recipients" => [["amount" => $amount, "account" => $acc_number]]` with
  `$acc_number = preg_replace('/\D/', '', $request->acc_number)`.
- `program_wallets.lipr_wallet` is never set when a program wallet is created (ProgramController.php:315, :405), so `wallet` is null.
- Only `wallet->program->user_id` may call it (403 `'Unauthorized.'`).
- Reply check, verbatim: `if( $response && $response['success'] == false ){ return response()->json(['message' => $response['errors'] ], $response['status_code']); }`
  — a reply without a top-level `success` key raises an undefined-key error → 500. Success → 200 `{"data": <reply>}`.

#### A5 Wallet-to-wallet — `LiprW2W::send` (:24)
```php
"requestId" => 'stk-' . now()->format('YmdHis') . '-' . uniqid(),
"resultUrl" => self::resultUrl($milestone, $options),
"timeoutUrl" => \App\Service\LiprMpesa\LiprCallback::url('/lipr-callback/timeout'),
"metadata" => [ "listingId" => $options['listing_id'] ?? $milestone?->id ],
"fromWallet" => $payer_wallet,
"toWallet" => $receiver_wallet,
"amount" => $amount,
"narration" => $options['narration'] ?? 'Mobile Money Transfer',
```
- `resultUrl($milestone, $options)` (:17): `$options['result_url'] ?? LiprCallback::url($milestone instanceof ProgramMilestone ? '/lipr-callback/transfer-to-supplier' : '/lipr-callback/transfer')`.
- A string passed as `$milestone` becomes the narration and the milestone is dropped.
- Checked before any call: `$amount <= 0` → `errors: ['Amount must be greater than zero.']`; empty receiver →
  `['Receiver wallet not found.']`; empty payer → `['Payer wallet not found.']`.
- With a ProgramMilestone, a `Disbursement` is created BEFORE the call: `amount` = milestone.amount, `milestone_id`,
  `wallet_id` = program wallet id, `recipient_type` `'business_owner'`, `payment_method` `'mpesa_mobile'`, `currency` `'KES'`,
  `status` `'pending'`, `authorized_by` = program_owner_id.
- Results: curl error → `['success' => false, 'message' => $err]`; `!isset($result['status']) || $result['status'] !== 200` →
  `['success' => false, 'message' => $result['error'] ?? $result['message'] ?? json_encode($result), 'disbursement' => ...]`;
  success → `['success' => true, 'response' => $result, 'disbursement' => $disbursement, 'reference' => $result['data']['referenceId'] ?? $result['referenceId'] ?? $fields['requestId'], 'message' => ...]`.
- W2W ignores `success` and `data[0].success`; only an integer `status` of 200 counts.

Callers (from → to, amount, callback):
| Caller | from (payer) | to (receiver) | amount | resultUrl / listingId |
|---|---|---|---|---|
| `ProgramDisbursementController::releaseFunds` app/Http/Controllers/Program/ProgramDisbursementController.php:403, route direct_to_applicant, `pay_from_escrow` | platform wallet (`$this->tujitume_lipr`) | `application.sme.lipr_wallet` | `(int) round((float) $milestone->amount)` | transfer-to-supplier / milestone id |
| same, `pay_from_wallet` | `OrganizationMainWallet::account($program)` (= `organizations.lipr_wallet`) | `application.sme.lipr_wallet` | same | transfer-to-supplier / milestone id |
| disbursement-direct callback leg 2, direct_to_applicant (MpesaCallbackController.php:133) | platform wallet | `application.sme.lipr_wallet` | `round(mpesaGC(milestone.amount), 0)` | transfer-to-supplier / milestone id |
| `OrganizationWithdrawal::withdraw` app/Service/Program/OrganizationWithdrawal.php:87 (send :117) | `organizations.lipr_wallet` | account owner's `users.lipr_wallet` | requested | `/lipr-callback/transfer` / `'ow-'.$organization->id`; narration `'Organization wallet withdrawal'`; transactions method `'org-wallet-to-my-wallet'`, `reference_id` = reference |
| `AuditFee::send` app/Service/Audits/AuditFee.php:275 | per audit | project manager | fee | `/lipr-callback/audit-fee` / `mv-<id>`, `sa-<id>`, `ca-<id>`, `pma-<id>`; `releaseProgram` (:61) stores `audit_fee_reference` |
| `CheckoutMpesaController::processBulkMilestoneForApplication` :494 (from the bulk poll) | platform wallet | `sme.lipr_wallet` | `round($this->usdToKes * mpesaGC(round($milestone->amount, 2)), 2)` | `/lipr-callback/transfer` / null; narration `'Program Bulk Milestone Disbursement'` |

`releaseFunds` (:403) in short: validates `'type' => 'required|string|in:pay_from_escrow,pay_from_wallet'`; only
`program.user_id`; pay_from_escrow needs `application.escrow_funded` and a `LiprPayment` with `reference_id =
escrow_funded_reference` and `whereIn('status', ['completed', 'SUCCESSFUL'])` else 422 `'Funds not yet in escrow. Please complete payment first.'`;
milestone must be `approved` (422 `'Milestone is not ready for fund release. Current status: <status>'`) and in sequence;
route = `$supplier?->payment_route ?? 'direct_to_applicant'`; direct_to_applicant without `sme.lipr_wallet` → 422
`'The applicant has no M-Pesa (LIPR) wallet set up yet, so this milestone cannot be paid to them. Ask them to set one up, or add a supplier to the milestone.'`;
`$feeKes = (int) round($amountKes - mpesaGC($amountKes))`; pay_from_wallet needs the org account (`OrganizationMainWallet::MISSING`),
a program wallet (`'This program has no wallet yet, so funds cannot be released.'`) and `balance >= amountKes + feeKes`
(`'The program wallet balance (KES x) does not cover this release of KES y plus the KES z fee. Top up the program wallet and try again.'`).
Inside `DB::transaction`: outbound call; failure → 422 with the transfer's `error`/`message`/`errors` or `'The transfer could not be started. Please try again.'`
(transaction rolled back, including the pending Disbursement); success → program wallet −(amount+fee) (pay_from_wallet,
direct_to_applicant), milestone `fund_release_status 'processing'`, `status 'disbursing'`; disbursement `status 'processing'`,
`payment_reference`; transactions and recipient balances credited immediately. Response
`{"message":"Funds release initiated successfully.","reference":...}`.

#### A6 Reviewer payment W2W — `LiprW2W::sendReviewerPayment` (:131)
Same endpoint; `resultUrl` `LiprCallback::url('/lipr-callback/reviewer-payment')`, `metadata` `["listingId" => $order->id]`,
narration `'Mobile Money Transfer'`; `amount` = `round((float) $lockedOrder->fee_amount, 2)`; from =
`OrganizationMainWallet::account($program)`; to = `trim((string) $reviewer->lipr_wallet)`. Success: integer `status` 200.
Returns no reference; nothing stores one.

`ReviewerPaymentService::pay` app/Service/Program/ReviewerPaymentService.php:53 — refusals, verbatim (`{$name}` = reviewer
full name or `'The reviewer'`):
- `"{$name} has already been paid."` · `"{$name}'s payment is already being processed."` · `"{$name}'s work is not approved for payment."`
- `'This site visit order is not linked to the assigned Business Coach.'` · `"{$name} has no fee to pay."`
- `"{$name} has not completed the minimum number of applications required for payment. {$completedApplications} completed, {$requiredApplications} required."`
- `"{$name} has no LIPR wallet set up yet, so they cannot be paid. We have reminded them to set one up."` (sends `reviewer.payout_setup_needed`)
- `OrganizationMainWallet::MISSING` · `'This program has no wallet yet, so ' . $name . ' cannot be paid from it.'`
- `'The program wallet balance (KES x) is too low to pay ' . $name . ' KES y. Top it up and try again.'`

Then `payment_status = 'pending'`, call LIPR. Refused → `payment_status = 'failed'`, returns
`'Something went wrong while sending this payment. Please try again.'`; exception → `'The payment could not be started. Please try again.'`;
success → `['ok' => true, 'message' => 'Payment initiated.']`. The program wallet is NOT debited here, only by the callback.
Callers: `ProgramRoundController::finalize` (:909, automatic at :978 and :1189), `startPayments` (:1264,
`POST /api/v1/programs/rounds/{round}/reviewer-payments`), `SiteVisitController::approveOrder` (:275,
`POST /api/v1/programs/monitoring/reviewer-orders/{order}/site-visit/approve`), `retryPayment` (:309, `.../site-visit/retry-payment`).

#### A7 Supplier payouts — ProgramDisbursementService + LiprPaymentService
`ProgramDisbursementService::disburse` (app/Service/LiprMpesa/ProgramDisbursementService.php:216):
- source wallet: type `checkout` or `pay_from_escrow` → setting `platform_lipr_wallet`; `pay_from_wallet` → `OrganizationMainWallet::account(program)`.
- creates `Disbursement` (amount milestone.amount, supplier_id, `payment_method 'mpesa_mobile'`, `currency 'KES'`, `status 'pending'`, authorized_by).
- `disburseToSupplier` (:29) routes on `supplier_directories.payment_method`:
  `mpesa_mobile` → `disbursementToMobile(wallet, lipr_mobile_number ?? phone, ...)`; `mpesa_paybill` → `toPaybill(wallet, mpesa_paybill_number, mpesa_paybill_account, ...)`;
  `mpesa_till` → `toTill(wallet, mpesa_till_number, ...)`; `bank_transfer` → `toBankTransfer(...)`; `mpesa_lipr` → `toLiprWallet(wallet, lipr_wallet, ...)`.
- not `isSuccess` → `throw new \Exception($this->lipr->getError($response))`; success → disbursement `payment_reference = getReferenceId`, `status 'pending'`.
- pay_from_wallet: program wallet `balance -= amount + fee`, `total_disbursed += amount`.
- returns `['success' => true, 'disbursement', 'response', 'reference']` or `['success' => false, 'message', 'disbursement']`.

LiprPaymentService bodies (constructor: `$this->callbackUrl = LiprCallback::url('/lipr-callback')`):
- `disbursementToMobile` (:42) → `to_mobile` → `/partners/v1/payments/mobile-money/send`:
  `requestId 'stk-…'`, `resultUrl` `/lipr-callback/transfer-to-supplier`, `timeoutUrl` `/lipr-callback/timeout`, `metadata ["listingId" => $milestoneId]`,
  `wallet`, `narration 'Disbursement Mobile Money Transfer'`, `customerAccountNumber` digits-only phone, `recipients [["amount" => $amountKes, "account" => digits-only phone]]`.
  Empty phone → `'Customer account number is required for mobile disbursement'` (422).
- `toPaybill` (:68) → `/partners/v1/payments/mobile-money/paybill`: `resultUrl $this->callbackUrl`, `timeoutUrl $this->callbackUrl . '/timeout'`,
  NO metadata, `narration 'Mobile Money Transfer'`, `recipients [["amount", "account" => trim($paybillAccount), "businessNumber" => trim($paybillNumber)]]`.
- `toTill` (:88) → `/partners/v1/payments/mobile-money/till`: same as paybill, `recipients [["amount", "account" => $tillNumber]]`.
- `toBankTransfer` (:107) → posted as `'to_till'`: `recipients [["amount", "account" => "1234567890", "bankId" => 12, "bankBranch" => "001", "accountName" => "Jane"]]` (hard-coded dummy).
- `toLiprWallet` (:129) → `to_wallet` → `/partners/v1/payments/lipr`: `resultUrl` transfer-to-supplier, `metadata ["listingId" => $milestoneId]`,
  `recipients [["amount", "account" => $recipientWallet]]`, `narration 'Disbursement wallet transfer'`, `wallet`.
- `toMobile` (:21) (user withdrawals): `resultUrl` `/lipr-callback`, `metadata ["listingId" => $milestoneId]` (null), narration `'Mobile Money Transfer'`.
- `disburse` (:152) throws `'Invalid response from LIPR API'` when the reply is not JSON.

Helpers, verbatim:
```php
isSuccess:  ($response['success'] ?? false) === true || ($response['data'][0]['success'] ?? false) === true || ($response['data']['success'] ?? false) === true
getReferenceId: $response['data'][0]['reference'] ?? $response['data']['reference'] ?? null
getError: $response['data'][0]['reason'] ?? $response['error'] ?? $response['errors'] ?? $response['message'] ?? null
          → 'The payment provider refused the transfer: <x>.'  or
            'The payment provider refused the transfer. Please try again, or contact support if it keeps happening.'
getStatusCode: $response['status_code'] ?? $response['status'] ?? 500
```

#### A8 Commercial invoice STK — `CommercialMpesaService::initiate` (:43)
```php
$requestId = 'tjc-'.now()->format('YmdHis').'-'.$invoice->id.'-'.bin2hex(random_bytes(3));
$payload = [
    'requestId' => $requestId,
    'resultUrl' => LiprCallback::url((string) config('commercial.mpesa.callback_path')),
    'timeoutUrl' => LiprCallback::url('/lipr-callback/timeout'),
    'metadata' => ['listingId' => 'commercial-invoice-'.$invoice->id],
    'wallet' => $wallet,
    'narration' => 'Tujitume invoice '.$invoice->number,
    'recipients' => [['amount' => $kes, 'account' => $phone]],
];
$url = config('services.lipr.base_path').'/partners/v1/payments/mobile-money/stk';
```
- Success test, verbatim: `if (! $response->successful() || ! is_array($body) || ($body['success'] ?? true) === false || (($body['data'][0]['success'] ?? true) === false))`
- Refusal reason: `$body['data'][0]['message'] ?? $body['message'] ?? 'The M-Pesa request was refused.'` (NOTE: `message`, not `reason`)
  → `DomainException('mpesa_unavailable:'.$reason)` → controller `$this->domain($e, 409)`. Transport error or non-string token → `mpesa_unavailable`.
- App: `POST /api/v1/commercial/org/payments/mpesa/initiate` validates `'invoice_id' => 'required|integer'`,
  `'phone' => ['required', 'string', 'regex:/^(\+?254|0)?7\d{8}$|^(\+?254|0)?1\d{8}$/']`; 409
  `'A payment for this invoice is already waiting for approval on a phone. Try again in two minutes.'` if a pending mpesa
  payment is < 2 minutes old; success 201 `'Check your phone to approve the M-Pesa payment.'` with
  `data {payment_id, reference, status, amount, amount_kes (string)}`.
- Stored `Payment`: `invoice_id, organization_id, amount_minor, currency, amount_kes, method 'mpesa', reference, phone, status 'pending', initiated_by_user_id, meta {request_id, fx_rate}`.
- tests/Feature/Commercial/CommercialMpesaTest.php fakes: auth `['data' => ['accessToken' => 'tok']]`; STK
  `['success' => true, 'data' => [['success' => true, 'reference' => 'REF-123']]]`; USD 200.01 × 129 → `amount_kes` `'25802'`,
  `recipients[0] === ['amount' => 25802, 'account' => '254712345678']`.

### a.3 What each LIPR endpoint must return so every caller accepts it (stub contract)

| Stub endpoint | Reply that every caller accepts | Why |
|---|---|---|
| `POST /partners/v1/auth/token` | HTTP 200 `{"status":200,"data":{"accessToken":"flow-stub-token"}}` | A0 needs 2xx + `data.accessToken` (current stub OK) |
| `POST /partners/v1/payments/mobile-money/stk` | HTTP 200 `{"status":200,"success":true,"message":"Transactions initiated successfully","data":[{"success":true,"reference":"<REF>","reason":null}]}` | A3/A10 need `data[0].success`; A1/A9 need integer top-level `status` 200; A4 needs a top-level `success`; A8 needs 2xx |
| STK refusal | HTTP 200 (LIPR's real habit, per the comment in `OrganizationWalletLipr::plain`) `{"status":200,"message":"Transactions initiated successfully","data":[{"reference":null,"success":false,"reason":"<why>","message":"<why>"}]}` | A1/A3 read `reason`; A8 reads `data[0].message` |
| `POST /partners/v1/wallets/transfer` | HTTP 200 `{"status":200,"message":"Transfer initiated","data":{"referenceId":"<REF>"}}` | A5/A6 need integer `status` 200; reference from `data.referenceId` |
| W2W refusal | `{"status":400,"message":"<why>"}` | becomes the 422 message in release-funds |
| `POST /partners/v1/payments/mobile-money/send` \| `/paybill` \| `/till`, `POST /partners/v1/payments/lipr` | HTTP 200 `{"status":200,"success":true,"data":[{"success":true,"reference":"<REF>"}]}` | A7 `isSuccess` + `getReferenceId` |
| payout refusal | `{"status":200,"data":[{"success":false,"reason":"<why>"}]}` | → `'The payment provider refused the transfer: <why>.'` |
| `POST /partners/v1/wallets` | HTTP 200 `{"status":200,"data":{"account":"<WALLET-ID>"}}` | A2/A11 need `data.account` |
| `GET /partners/v1/wallets/{id}` | HTTP 200 `{"status":200,"success":true,"data":{"availableBalance":<n>}}` | A12 |

Rules for references: give each reply ONE reference and put it in one place (`data[0].reference` for STK/payouts,
`data.referenceId` for W2W). A1 takes the FIRST key found in the order `reference_id, referenceId, reference,
transaction_id, transactionId` (top level first), A8 depth-first, A7 `data[0].reference ?? data.reference`, A5
`data.referenceId ?? referenceId ?? requestId`. If the stub puts different values under different keys, the app stores
one reference and the simulator may send another. References must be unique across the whole DB lifetime
(`lipr_payments.reference_id` is UNIQUE and lookups use `firstOrNew`).

Current harness stub (untracked `tests/Flow/.../lipr-stub-server.php`) returns `data` as an OBJECT
(`data:{success:true,status:'Pending',reference,referenceId,transactionId,requestId,checkoutRequestId}`) and never an
`account`. Effects: A3 org deposit → 422 `'The payment provider refused: Request accepted (flow LIPR stub).'`;
A10 → 500 `'Invalid response from lipr.'`; A2 org setup → 422 refused; A11 onboarding fails; A1, A5, A7, A8 still work.
Its references `FLOWLIPR%06d` come from the log line count and restart after `LiprStub::clear()` → collisions with old rows.

### a.4 Phone handling — and which field carries the program owner's STK phone

| Flow | App request field | Server-side normalisation | Sent to LIPR as |
|---|---|---|---|
| Checkout `POST /api/v1/lipr/initiate-payment` (purposes `program_milestone`, `program_disbursement_escrow`, `reviewer_payment`) | `acc_number` | NONE — sent raw (frontend `LiprForm.jsx` sends `normalizeSafaricomPhone` → `2547…`) | `recipients[0].account` |
| Organization wallet deposit `POST /api/v1/programs/organization-wallet/deposit` | `phone` (string, max 20) | `preg_replace('/\D/', '', …)` digits only (no 0→254) | `customerAccountNumber` and `recipients[0].account` |
| Program wallet deposit (dead) | `acc_number` | digits only | `recipients[0].account` |
| User wallet deposit `POST /api/v1/lipr/deposit` | `acc_number` | digits only | `customerAccountNumber`, `recipients[0].account` |
| Commercial `POST /api/v1/commercial/org/payments/mpesa/initiate` | `phone` (regex above) | `msisdn()`: digits only; leading `0` → `254`; 9 digits → `254` prefix | `recipients[0].account` |
| Subscription `POST /api/v1/lipr-subscription-initiate` | `acc_number` | none | `recipients[0].account` |
| Supplier payout, `mpesa_mobile` | `supplier_directories.lipr_mobile_number ?? phone` | digits only | `customerAccountNumber`, `recipients[0].account` |
| Supplier paybill / till | `mpesa_paybill_number` + `mpesa_paybill_account` / `mpesa_till_number` | `trim` (till: none) | `businessNumber` + `account` / `account` |
| All W2W (applicant payout, reviewer, withdrawal, audit fee) and `toLiprWallet` | no phone at all | — | `fromWallet` / `toWallet` (W2W), `recipients[0].account` = wallet id (lipr) |

Answer: the program owner's STK phone is `acc_number` on `/api/v1/lipr/initiate-payment` and `phone` on
`/api/v1/programs/organization-wallet/deposit` (the org wallet then funds program wallets, reviewer fees and
`pay_from_wallet` releases). Stub "magic phone" scenarios cannot select an outcome for W2W or lipr-wallet payouts — they
carry no phone; select those by `toWallet`, amount, or a queued scenario.

---------------------------------------------------------------------------------------------------------------------

## (b) Callback catalogue

### b.1 Common rules
- Routes: routes/api.php:22-50, `Route::middleware('lipr.callback')->group(...)`, all `POST`, under `/api`.
  Commercial: routes/api/pricing.php:33-35, `Route::middleware(['api', 'commercial.enabled', 'lipr.callback'])->prefix('api')`,
  path `ltrim(config('commercial.mpesa.callback_path', '/lipr-callback/commercial'), '/')`.
- All callbacks are in the `api` middleware group → `throttle` 120 per minute per user or IP (shared with everything the
  harness sends from 127.0.0.1 without auth).
- Parser, verbatim (app/Http/Controllers/Mpesa/MpesaCallbackController.php:641):
```php
$payload = $request->all();
if (empty($payload)) {
    $payload = json_decode($request->getContent(), true) ?? [];
}
$transaction = $payload['transaction'] ?? [];
return [
    'referenceId' => $transaction['reference'] ?? null,
    'transactionId' => $transaction['id'] ?? null,
    'status' => $transaction['transactionStatus'] ?? null,
    'amount' => $transaction['amount'] ?? 0,
    'requestId' => $payload['requestId'] ?? null,
    'listingId' => $this->extractListingId($payload['metadata'] ?? null),
];
```
  `?sig=` is part of `$request->all()`, so the raw-body fallback never runs: POST with `Content-Type: application/json`.
- `extractListingId` (:562): array metadata → `listingId ?? listing_id`; accepts an int > 0 or a digit-only string > 0;
  string metadata matched with `/listingId=(\d+)/i`; otherwise null. Prefixed ids (`mv-12`, `ow-3`) come out null — the
  audit-fee and transfer handlers read `metadata.listingId` directly instead.
- `recordLiprPayment` (:665), verbatim core:
```php
$payment = LiprPayment::firstOrNew(['reference_id' => $referenceId]);
if ($payment->exists && strtolower((string) $payment->status) === 'completed') { return $payment; }
if (! $payment->exists) { $payment->user_id ??= $payerId ?? 0; $payment->purpose ??= $purpose; }   // default purpose 'transfer'
$payment->fill(['transaction_id' => $transactionId, 'status' => $status, 'amount' => $amount, 'amount_usd' => $amountUsd])->save();
```
- `lipr_payments` (2025_05_13_104426 + 2026_11_27_001301): `reference_id` string UNIQUE, `transaction_id` string UNIQUE
  NOT NULL, `user_id` int, `status` string(100), `purpose` string(100), `amount` decimal(15,2), `amount_usd` decimal(15,2) NOT NULL.
  → every callback needs `transaction.id`, unique per payment (re-sending the same id for the same reference is fine).
- `amount_usd` = `$convert->KesToUsd() * $amount` with `CurrencyConverter` injected by the container (method injection).
- Status words: success = `Successful` (compared lowercased); failure = `Failed`. Stored VERBATIM by `/lipr-callback`,
  `disbursement-direct`, `disbursement-escrow`; stored lowercased by `transfer-to-supplier`, `reviewer-payment`, `transfer`.
- Responses: 200 `{"message":"Callback received"}`; 200 `{"message":"Callback already received"}`; 200
  `{"message":"Already processed"}`; 200 `{"message":"Received."}` (commercial); 403 `{"message":"Invalid callback signature."}`;
  500 `{"message":"Something went wrong, please try again later."}` (any `\Exception`; a TypeError/Error escapes the
  `catch (\Exception)` and Laravel answers 500 itself).

### b.2 Handler table

| Path (POST, signed) | Handler (MpesaCallbackController.php unless noted) | Finds the record by | Success / failure | State changes | Follow-up outbound | Repeat behaviour |
|---|---|---|---|---|---|---|
| `/api/lipr-callback` | `callback` :95 | `lipr_payments.reference_id` = `transaction.reference` (`firstOrNew`; new row `user_id 0`, purpose `'transfer'`) | none — records only | `transaction_id`, `status` (verbatim), `amount`, `amount_usd` | none | skipped only if the row is already `completed`; otherwise overwritten every time (a later `Failed` overwrites `Successful`) |
| `/api/lipr-callback/disbursement-direct` | `callbackProgramDisburseDirect` :133 | guard + record by reference; milestone `ProgramMilestone::findOrFail(listingId)` | success: `strtolower($status) === 'successful'` AND milestone `fund_release_status === 'approved'`; anything else: recorded, 200 `Callback received`, nothing more | application `escrow_funded true`, `escrow_funded_at`, `escrow_amount = total_amount_requested`; program `decrement('available_amount', milestone.amount)`; then in a DB transaction: leg 2, payment `status 'completed'`, milestone `fund_release_status 'processing'`, `status 'disbursing'`; disbursement `status 'processing'`, `payment_reference`; 2 transactions `'program_milestone'` (`'lipr'`, amountKes, reference); balance credit to supplier user (direct_to_supplier) or applicant (direct_to_applicant); notification `'disbursement.created'` | YES, inside the callback: amount `round(mpesaGC(milestone.amount), 0)`; direct_to_supplier → `disbursementService->disburse($milestone, $amountKes, 'checkout')` (A7); direct_to_applicant → `liprW2W->send(..., sme.lipr_wallet, platform wallet, $milestone)` (A5). Leads to `/lipr-callback/transfer-to-supplier` (or `/lipr-callback` for paybill/till/bank) | any row with that reference whose `LOWER(status) <> 'pending'` → 200 `{"message":"Callback already received"}` |
| `/api/lipr-callback/disbursement-escrow` | `callbackProgramDisburseToEscrow` :268 | same as above | same | application `escrow_funded true`, `escrow_funded_reference = reference`, `escrow_funded_at`, `escrow_amount = total_amount_requested`; notification `'disbursement.escrow_funded'` (program owner). Payment row stays `Successful` (never `completed`) | none (owner then calls release-funds `pay_from_escrow`) | same guard |
| `/api/lipr-callback/transfer-to-supplier` | `callbackForProgramDisburseToSupplier` :334 | record by reference (status lowercased, payer = `application.program_owner_id`, purpose `'program_milestone'`); milestone `findOrFail(listingId)`; disbursement = `$milestone->disbursements()->latest()->first()` | success: `'successful'`; failure: anything else | success: milestone `fund_release_status 'released'`, `status 'completed'`, `fund_released true`; `unlockNextWhenFinished`; `ApplicationCompletion::refresh`; disbursement `status 'completed'`, `disbursed_at`, `supplier_id`; notifications `'disbursement.completed'` and (supplier user) `'disbursement.supplier_confirmed'`. failure: milestone `fund_release_status 'approved'`, `status 'approved'`; disbursement `status 'failed'`; first failure only (`fund_release_status === 'processing'` and disbursement not already failed) → `updateBalanceMinus(supplierUser ?? applicant, (float) $amount, 'lipr')`; notification `'disbursement.failed'` reason `'Supplier transfer failed'`. NO program wallet refund | none | milestone already released → `unlockNextWhenFinished` again, 200 `Callback received`; repeated failure → no second take-back, notification re-sent |
| `/api/lipr-callback/reviewer-payment` | `callbackForReviewerPayment` :459 | record by reference (lowercased); `ReviewerOrder::with('reviewer','program')->findOrFail(listingId)` | success: `'successful'`; failure: anything else | success: order `payment_status 'completed'`, `paid_at`, `work_status 'approved'`, `approved_at`; program wallet `balance -= $amount`, `total_disbursed += $amount` (the CALLBACK amount); reviewer balance `+$amount` (`'reviewer_payment'`); transactions `'reviewer_payment_sent'` / `'reviewer_payment_received'` (`'lipr'`); notification `'reviewer.payment_completed'`. failure: `payment_status 'failed'`; notification `'reviewer.payment_failed'` to the owner | none | order already `completed` → 200 `{"message":"Already processed"}` |
| `/api/lipr-callback/reviewer-payment-leg2` | `callbackForReviewerPaymentLeg2` — METHOD DOES NOT EXIST | — | — | — | — | a signed POST → 500 |
| `/api/lipr-callback/service-milestone` | `callbackForServiceMilestone` :588 | service bookings, not the program flow | | | | |
| `/api/lipr-callback/audit-fee` | `callbackForAuditFee` :49 | raw `metadata.listingId ?? metadata.listing_id` matched with `/^(mv\|sa\|ca\|pma)-(\d+)$/` | failed = status (lowercased) not in `['successful', 'success', 'completed']` | failed + match → `AuditFee::payoutFailed($m[1], (int) $m[2], reference ?: null)` (AuditFee.php:251) and `Log::warning('LIPR AUDIT FEE CALLBACK: payout failed', ...)`; NO `lipr_payments` write | none | always 200 `Callback received` |
| `/api/lipr-callback/transfer` | `callbackForTransfer` :66 | record by reference (lowercased) | non-`'successful'` → `Log::warning('LIPR transfer did not go through', ...)`; exactly `'failed'` (after lowercasing) → `OrganizationWithdrawal::failed(reference, metadata.listingId)` (OrganizationWithdrawal.php:149) refunds the org wallet once | as described | none | refund once (OrganizationWithdrawalTest) |
| `/api/lipr-callback/timeout` | `timeout` :88 | — | — | `Log::warning('LIPR TIMEOUT CALLBACK', ['payload' => $request->except(['sig'])])` only, no DB change | none | always 200 `{"message":"Callback received"}` |
| `/api/lipr-callback/commercial` | `CommercialMpesaController::callback` app/Modules/Commercial/Http/Controllers/Org/CommercialMpesaController.php:55 → `CommercialMpesaService::callback` :87 | `Payment` (method `mpesa`, `lockForUpdate`) by `reference`, else `meta->request_id` = payload `requestId` | success: lowercased status in `['successful', 'success', 'completed']` and (amount missing/non-numeric or `amount >= amount_kes`); failure: `'Amount received (X KES) is below the amount due (Y KES).'` or `'M-Pesa reported: <transactionStatus>'` | `provider_transaction_id = transaction.id`, `meta.callback_status`; `PaymentRecorder` succeed (invoice paid, bundle credits allotted, `meta.provider_amount_kes`) or fail | none | only a `pending` payment changes; always 200 `{"message":"Received."}` (exceptions reported, still 200) |

### b.3 Which callback follows which outbound call
1. Org wallet deposit (A3) → `/lipr-callback` writes the row → owner polls `organization-wallet/deposit-status`, which credits the org wallet.
2. Checkout `program_milestone` (A1) → `/lipr-callback/disbursement-direct` → leg 2 outbound inside the callback (A5 or A7)
   → `/lipr-callback/transfer-to-supplier` (or `/lipr-callback` for paybill/till/bank — milestone never settles).
3. Checkout `program_disbursement_escrow` (A1) → `/lipr-callback/disbursement-escrow` → owner calls release-funds
   `pay_from_escrow` per milestone (A5/A7) → `/lipr-callback/transfer-to-supplier`.
4. Release-funds `pay_from_wallet` (A5/A7) → `/lipr-callback/transfer-to-supplier`.
5. Reviewer: `ReviewerPaymentService::pay` (A6) → `/lipr-callback/reviewer-payment`. (Checkout purpose `reviewer_payment`
   also lands on `/lipr-callback/reviewer-payment`, which then marks the order paid and debits the program wallet even though
   the STK money went to the platform wallet; no W2W to the reviewer follows.)
6. Org withdrawal (A5) → `/lipr-callback/transfer`. Audit fee (A5) → `/lipr-callback/audit-fee`. Commercial (A8) → `/lipr-callback/commercial`.
7. Every outbound body also carries `timeoutUrl` = `/lipr-callback/timeout` (malformed for paybill/till/bank, see c).

### b.4 Payload examples

All: `POST <resultUrl exactly as logged>` with header `Content-Type: application/json`.

From tests (verbatim, PHP arrays):
- tests/.../LiprCallbackKeepsPayerTest.php:23 (`/lipr-callback`): `['transaction' => ['reference' => 'LIPR-REF-9', 'id' => 'TX-9', 'transactionStatus' => 'Successful', 'amount' => 1300000]]`
- MpesaSubscriptionCompletesTest.php:27-28: reference `'77001'`, amount `3900`.
- DirectPayoutCallbackTest.php:18-19 (`/lipr-callback/transfer-to-supplier`): `['transaction' => ['reference' => 'TR-9', 'id' => 'T9', 'transactionStatus' => $status, 'amount' => 5000], 'metadata' => ['listingId' => $this->ms->id]]` — posted with `'Successful'`, and with `'Failed'` twice (balance taken back once).
- DirectPayoutCallbackTest.php:45-46 (`/lipr-callback/transfer`): `['transaction' => ['reference' => 'UNL-1', 'id' => 'U1', 'transactionStatus' => 'Successful', 'amount' => 300], 'metadata' => []]`
- EscrowRemainderAmountTest.php:43-52 (`/lipr-callback/disbursement-escrow`): `['transaction' => ['reference' => 'ESC-1', 'id' => 'T-1', 'transactionStatus' => 'Successful', 'amount' => 30000], 'metadata' => ['listingId' => $this->m1->id]]` — a second post answers `'Callback already received'`.
- OrganizationWithdrawalTest.php:114-117 (`/lipr-callback/transfer`): `['transaction' => ['reference' => 'OW-REF-2', 'id' => 'T2', 'transactionStatus' => 'failed', 'amount' => 5000], 'metadata' => ['listingId' => 'ow-'.$org->id]]` — posted twice, refunded once.
- AuditFeeRetryTest.php:85-88 (`/lipr-callback/audit-fee`): `['transaction' => ['reference' => 'TR-1', 'transactionStatus' => 'failed'], 'metadata' => ['listingId' => 'mv-'.$id]]`
- CommercialMpesaTest.php:30 (`/lipr-callback/commercial`): `['transaction' => ['reference' => $reference, 'id' => 'TX1', 'transactionStatus' => $status, 'amount' => $amount]]` (e.g. `'REF-123'`, `'Successful'`, `25802`; `100` → failed).
- CoachJourneyFixesTest.php:21: reference `TR-C1`, amount `5000`.
- No passing test posts a valid callback to `disbursement-direct` or `reviewer-payment`; the examples below are constructed from the parser.

Constructed (numbers assume `tujitume_fee` 5 %, milestone 5000 KES, reviewer fee 1500):
```http
POST http://127.0.0.1:8000/api/lipr-callback/disbursement-direct?sig=<hex>
Content-Type: application/json

{"requestId":"stk-20261206101500-6752c0f1a2b3c",
 "transaction":{"id":"FLOWTX-0001","reference":"FLOWLIPR-RUN1-0001","transactionStatus":"Successful","amount":5000},
 "metadata":{"listingId":123}}
```
Failure: same body with `"transactionStatus":"Failed"` (recorded, nothing else happens).

Leg 2 (after the stub logged the W2W / payout made inside the call above; amount `round(0.935 × 5000)` = 4675):
```json
{"requestId":"stk-20261206101501-6752c0f1b9e01",
 "transaction":{"id":"FLOWTX-0002","reference":"FLOWLIPR-RUN1-0002","transactionStatus":"Successful","amount":4675},
 "metadata":{"listingId":123}}
```
to `.../api/lipr-callback/transfer-to-supplier?sig=<hex>`. For a release-funds payout the amount is `(int) round(milestone.amount)` (5000).

Reviewer payment (`listingId` = reviewer order id; amount must equal the W2W `amount`, it is what the program wallet is charged):
```json
{"requestId":"stk-20261206101502-6752c0f1c0a7d",
 "transaction":{"id":"FLOWTX-0003","reference":"FLOWLIPR-RUN1-0003","transactionStatus":"Successful","amount":1500},
 "metadata":{"listingId":45}}
```
Org wallet deposit (`/lipr-callback`; the request carried no metadata, so send `{}` or omit; amount is what gets credited):
```json
{"requestId":"stk-…","transaction":{"id":"FLOWTX-0004","reference":"FLOWLIPR-RUN1-0004","transactionStatus":"Successful","amount":100000},"metadata":{}}
```
Org withdrawal failure (`/lipr-callback/transfer`): `"transactionStatus":"Failed"`, `"metadata":{"listingId":"ow-7"}`.
Audit fee failure (`/lipr-callback/audit-fee`): `"transactionStatus":"Failed"`, `"metadata":{"listingId":"mv-12"}`.
Commercial: `{"requestId":"tjc-20261206101500-7-a1b2c3","transaction":{"id":"TX1","reference":"<REF>","transactionStatus":"Successful","amount":25802},"metadata":{"listingId":"commercial-invoice-7"}}`.
Timeout: `POST <timeoutUrl>` with any JSON → 200 `{"message":"Callback received"}`, log only.

Simulator contract (derived):
- echo `requestId` and `metadata` from the logged request; `transaction.reference` = the reference the stub returned;
  `transaction.id` unique; `transaction.amount` = the requested amount (`recipients[0].amount` or W2W `amount`).
- send only final statuses (`Successful` / `Failed`): any non-`successful` word is treated as a failure by
  transfer-to-supplier, reviewer-payment and audit-fee, and recorded verbatim by the others.
- fire the callback only after the initiating HTTP request has returned (release-funds and disbursement-direct make the
  LIPR call inside a DB transaction and update the milestone after it; an early callback sees stale state and is then
  overwritten back to `processing`).

---------------------------------------------------------------------------------------------------------------------

## (c) Signature

app/Service/LiprMpesa/LiprCallback.php, verbatim:
```php
public static function url(string $path): string                       // :14
{
    $path = '/'.ltrim($path, '/');
    return rtrim((string) config('app.api_url'), '/').$path.'?sig='.self::signature($path);
}
public static function signature(string $path): string                 // :21
{
    // Signed on the path after /api so the same URL verifies whatever host or prefix is in front
    $path = '/'.ltrim(preg_replace('#^/?api(?=/)#', '', $path), '/');
    return hash_hmac('sha256', $path, self::secret());
}
public static function valid(string $path, ?string $sig): bool         // :29
{
    return is_string($sig) && $sig !== '' && hash_equals(self::signature($path), $sig);
}
private static function secret(): string                               // :34
{
    return (string) (config('services.lipr.callback_secret') ?: config('app.key'));
}
```
app/Http/Middleware/VerifyLiprCallback.php:14, verbatim:
```php
if (! config('services.lipr.verify_callbacks', true)) { return $next($request); }
if (! LiprCallback::valid('/'.$request->path(), $request->query('sig'))) {
    Log::warning('LIPR callback refused: missing or wrong signature', ['path' => $request->path(), 'ip' => $request->ip()]);
    return response()->json(['message' => 'Invalid callback signature.'], 403);
}
```
- Scheme: hex `HMAC-SHA256(key = secret, message = "/lipr-callback/<name>")` — the path WITHOUT `/api`, no query, no
  host, no body. Secret = `LIPR_CALLBACK_SECRET`, else the literal `APP_KEY` string INCLUDING its `base64:` prefix (not decoded).
- Verification uses `'/'.$request->path()` (Laravel trims slashes) and strips a leading `/api`. Host, port and scheme
  are ignored; only the `sig` query parameter is read. The body is not signed (anyone holding a URL can post any body).
- Example with a made-up secret `flow-test-secret`:
  `/lipr-callback` → `7838ad037263ca5d4bb74f74a399c3157cf5cf25bb26b536aebfd053128e0481`;
  `/lipr-callback/disbursement-direct` → `00991fa019a87134ac56a909127b6d03204182dac40b976d436c23ecfd0d113c`;
  `/lipr-callback/timeout` → `209e3f8b164f22511e96e968ad3f3217e9e9f2b8218bb42408b2196bdf8ba0a1`.
- The URL LIPR receives: `rtrim(API_URL,'/') . '/lipr-callback/<name>?sig=<hex>'`, e.g.
  `http://127.0.0.1:8000/api/lipr-callback/disbursement-direct?sig=<hex>`. Posting the logged URL verbatim always verifies
  (as long as the server checking it has the same secret as the one that built it).
- If the app runs in-process (Pest) the host in the URL is not listening: strip scheme+host and post `path?sig=` to the
  test kernel. If the app runs as a separate server, its own `.env` secret applies (config overrides in the test process
  do not reach it).
- `LIPR_VERIFY_CALLBACKS=false` turns the check off completely.
- tests/.../LiprCallbackSignatureTest: every callback path → 403 with no sig or `?sig=abc`; a sig made for another path
  fails; `/api/lipr-callback/timeout?sig=<sig of /lipr-callback/timeout>` with an empty body → 200.
- Broken: `LiprPaymentService` paybill/till/bank use `"timeoutUrl" => $this->callbackUrl . '/timeout'` =
  `http://127.0.0.1:8000/api/lipr-callback?sig=<hex>/timeout` → path `/lipr-callback`, sig `<hex>/timeout` → 403.

---------------------------------------------------------------------------------------------------------------------

## (d) Polling

No polling endpoint calls LIPR (`LiprAuthService::transactions` is never used). Every poll reads `lipr_payments` /
milestone / order rows that only callbacks write. Polling alone NEVER completes a payment; a lost callback leaves it
pending forever. The only poll that does work is the org deposit-status (it credits), and only after the callback wrote
`Successful`; the bulk poll also starts W2W transfers.

| Endpoint | Handler | Body | Returns (verbatim) | Completes anything? |
|---|---|---|---|---|
| `POST /api/v1/programs/organization-wallet/deposit-status` | `OrganizationWalletController::depositStatus` :100 | `{reference}` (required string) | no row → `{"success":true,"status":"pending"}`; lowercased `failed` → `{"success":true,"status":"failed","message":"The payment was rejected or not made."}`; `completed` → `{"success":true,"status":"completed","data":<summary>}`; not `successful` → pending; `successful` → `OrgWallet::adjust(org, payment.amount)`, row `completed`, transaction `'deposit'`/`'org-wallet'`, → completed + summary | YES once the callback stored `Successful`: credits `organizations.wallet_balance` by the CALLBACK amount. No owner or purpose check on the reference |
| `POST /api/v1/programs/wallets/{wallet}/deposit-status` | `ProgramWalletController::deposit_status` :167 | `{reference_id}` | no row → `{"status":"pending",...}`; exactly `failed` → `'Customer rejected payment or did not pay'`; otherwise requires status `'processed'` (never written) → exception → 500; the credit path also sets misspelled column `$wallet->staus` → SQL error; the program.response wrapper strips `status` anyway | NO — dead |
| `POST /api/v1/lipr/disbursement-status` | `MpesaPollingController::programDisbursementStatus` :678 | `{milestone_id, referenceId}` | no row → `pending` `'Processing your payment...'`; lowercased `failed` → `failed` `'Payment failed or rejected.'`; milestone released and `fund_released` → `completed` `'Payment completed successfully.'`; `! application.escrow_funded` → `{"status":"pending"}`; payment `successful` or milestone `processing` → `disbursing` `'Payment received. Transferring to supplier...'`; else `pending` `'Processing...'` | NO. After a leg-2 failure it shows `pending` `'Processing...'` forever |
| `POST /api/v1/lipr-disbursement-status-bulk` | `CheckoutMpesaController::program_milestone_bulk` :185 | `{pitch_ids, referenceId}` | reads `$paymentExists->amount_usd` BEFORE the null check → 500 while no row; pending row → 422 `'Payment not ready for crediting.'`; failed → `'Customer rejected payment or did not pay'`; otherwise runs `processBulkMilestonePayment` (W2W per application) and returns the stored status verbatim; after completion → 500 | starts W2W transfers (A5) |
| `GET /api/v1/programs/reviewer-orders/{order}/payment-status` | `ReviewerOrderController::paymentStatus` :368 | — | `{payment_status, message, updated_at}`: unpaid `'Payment not initiated.'`; pending `'Processing payment...'`; leg1_processing `'Payment received. Transferring to reviewer...'`; completed `'Payment completed successfully.'`; failed `'Payment failed. Please retry.'` | NO |
| `GET /api/v1/commercial/org/payments/{payment}/status` | `CommercialMpesaController::status` :46 | — | `data.status.value` `pending` / `succeeded` / `failed` + invoice | NO |
| `POST /api/v1/lipr/deposit-status` | `WalletController::lipr_deposit_status` :409 | `{referenceId}` | 500 while the row is `pending`; `completed` after `successful` | credits the user wallet after the callback |
| `POST /api/v1/lipr-subscription` | `AccountController::lipr_subscription` :447 | — | accepts `'successful'` or `'processed'` | after the callback; no ownership check |
| `PATCH /api/v1/programs/disbursements/{disbursement}/mark-completed` | `ProgramDisbursementController::markCompleted` :135 | optional `referenceId` | with `referenceId`: needs status `'processed'` (never written) → 500; without: completes the disbursement and releases the milestone but does not unlock the next one | manual |

Frontend (tujitume-frontend): `LiprForm.jsx` polls 9 × 5 s; org wallet page 12 × 5 s; it calls `/lipr/escrow-status`,
which does not exist in the backend; the programMilestones store does not treat `disbursing` as pending.

---------------------------------------------------------------------------------------------------------------------

## (e) Fees and currency

- Fee setting: `CheckoutAmountCalculator::__construct` (app/Service/Balance/CheckoutAmountCalculator.php:12)
  `$this->tujitume_fee = (float) Setting::where('key', 'tujitume_fee')->first()?->value ?? 3;` — the cast binds first, so
  a missing setting gives 0 %, never the fallback 3. Seeded value 5.00.
- Gateway rates: `'mpesa' => 0.015`, `'local_card' => 0.029`, `'intl_card' => 0.038`, default 0.029.
- `mpesa($x)` (gross-up, :79): `($x + $x·fee%) / (1 - gateway)` → at 5 %: `1.05x / 0.985` ≈ 1.06599x (rounded 2 dp).
- `mpesaGC($x)` (net-down, :108): `$x - $x·fee% - gateway·$x` → at 5 %: `0.935x` (rounded 2 dp).
- What each program flow sends:
  - checkout `program_milestone`: STK `round(milestone.amount)` (owner pays the bare amount, no gross-up); leg 2 sends
    `round(mpesaGC(amount))` = 0.935 × amount; the 6.5 % stays in the platform wallet.
  - checkout `program_disbursement_escrow`: STK = total requested (or unreleased remainder); later releases send the full
    milestone amount from the platform wallet; no fee charged anywhere in code.
  - release-funds `pay_from_wallet`: recipient gets `(int) round(amount)`; `feeKes = (int) round(amount - mpesaGC(amount))`
    (325 on 5000) is charged to the program wallet on top (needs balance ≥ amount + fee).
  - reviewer payment: W2W `round(fee_amount, 2)`, no fee; program wallet charged by the callback amount.
  - capital (not program): `CapitalRelease::fee` = `round($amount - mpesaGC($amount), 2)` for M-Pesa.
- Currency: every LIPR amount is KES. `programs.currency` is `enum('KES','USD')` default `'KES'`, `program_wallets.currency`
  `char(3)` default `'KES'`, but no program path converts — a USD program's numbers are sent as KES. Exception: the bulk
  path multiplies `usdToKes × mpesaGC(milestone.amount)`. `lipr_payments.amount_usd` = KES × `KesToUsd()`.
- `CurrencyConverter` (app/Service/Balance/CurrencyConverter.php): curl to `https://api.frankfurter.dev/v2/rates?base=KES`
  (`KesToUsd`) and `?base=USD` (`UsdToKes`). On a curl error `KesToUsd` returns the error STRING (line 30) → callbacks do
  `KesToUsd() * $amount` → TypeError `Unsupported operand types: string * int` (not an `\Exception`, so not caught) → 500.
  The base Controller constructs a converter and calls `UsdToKes` on every request; `new CurrencyConverter()` call sites
  (WalletController.php:41, business/service controllers) bypass any container binding. Callbacks and `initiate_payment`
  use method injection, so a container fake does reach them (in-process only).
- Commercial: invoices in USD; `kesAmount = Dec::ceilInt(balanceDueMinor × rate / 100)` (rounded UP); rate =
  `invoice.fx_rate_snapshot` else `Fx::current()->rate` (source `fx.source_url`, max age 24 h) else `fx_unavailable`; fees
  absorbed by Tujitume; callback must report `amount >= amount_kes`.
- Subscriptions (not program): plans USD `'silver' => 9.99`, `'gold' => 29.99`, `'platinum' => 69.99` (config/subscriptions.php).

---------------------------------------------------------------------------------------------------------------------

## (f) Risks (harness-relevant first)

1. **Stub reply shape.** Current stub returns `data` as an object and no `account`: org wallet setup and org deposit
   (the main way an owner funds a program) are refused, user deposit/onboarding fail. Use the shapes in a.3.
2. **Reference reuse.** Stub references restart after `clear()`; `lipr_payments.reference_id` is UNIQUE and every lookup
   is `firstOrNew`. A reused reference attaches to an old row: no new pending row, and disbursement-direct/escrow answer
   `'Callback already received'` and stop. Make references unique per run (or reset the DB).
3. **FX TypeError.** Without a working `KesToUsd` (no network, or a separate server process where the container fake is
   not bound) every callback that converts returns 500; `rememberPaymentIntent` silently writes no pending row
   (`amount_usd` NOT NULL). A separate app server would also call frankfurter.dev (an external service).
4. **Callback HTTP details.** Must be `Content-Type: application/json`, must keep `?sig=` exactly, must include a unique
   `transaction.id` (NOT NULL UNIQUE) and the right `metadata.listingId`; missing listingId → `findOrFail(null)` → 500
   after the payment row was already recorded.
5. **Timing / deadlock.** Outbound curl calls have no timeout and run inside DB transactions. Post callbacks only after
   the initiating request returned. With `php artisan serve` use `PHP_CLI_SERVER_WORKERS` > 1, and never let the stub
   call back synchronously or "time out" by not answering (the app request would hang forever). A "timeout" scenario
   should answer normally, post to `timeoutUrl`, and never send the result.
6. **Lookup by listingId, not reference** (direct, escrow, transfer-to-supplier, reviewer): a stale callback from an
   earlier attempt acts on the current attempt; transfer-to-supplier takes the milestone's LATEST disbursement.
7. **Paybill/till/bank payouts never settle.** They report to plain `/lipr-callback` with no metadata, so the milestone
   stays `processing`; their `timeoutUrl` is malformed (403); bank transfers use dummy recipient data.
8. **Missing handler.** `/lipr-callback/reviewer-payment-leg2` routes to a method that does not exist → 500.
9. **Dead program wallet STK deposit.** `program_wallets.lipr_wallet` never set, poll needs `'processed'`, `staus` typo,
   wrapper strips `status`. Fund programs via org wallet deposit + `wallets/{wallet}/transfer` instead.
10. **Partial state in disbursement-direct.** Escrow flags and `available_amount` are changed before the supplier check
    and leg 2; no supplier / unsupported route / leg-2 refusal → 500 with the payment already `Successful`, and every
    retry is swallowed as `'Callback already received'`.
11. **Escrow callback ignored** unless the milestone is `approved` at callback time; later retries are swallowed.
12. **Status case.** Statuses are stored verbatim (`Successful`) on some paths; release-funds `whereIn('status',
    ['completed','SUCCESSFUL'])` matches only on MySQL's case-insensitive collation, not SQLite.
13. **No refund on payout failure.** Transfer-to-supplier failure resets the milestone but never returns money to the
    program wallet (pay_from_wallet already debited amount + fee); disbursement-status poll never reports leg-2 failure.
14. **Amounts come from the callback.** Org deposit credit, reviewer wallet debit and failure take-backs use
    `transaction.amount`; a wrong or missing amount (defaults to 0) silently corrupts balances.
15. **Generic callback overwrites.** `/lipr-callback` only protects `completed` rows; a `Failed` after `Successful`
    (before the poll credits) flips the outcome.
16. **Throttle.** Callbacks share the `api` group limit (120/min per user or IP) with unauthenticated harness traffic.
17. **No ownership checks** on org deposit-status and subscription polls; reviewer W2W reference never stored; org
    withdrawal refund only when the status lowercases to exactly `failed`; `'processed'` branches are unreachable.
18. **Frontend mismatches:** `/lipr/escrow-status` does not exist; `disbursing` not treated as pending.
