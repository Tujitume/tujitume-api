<?php

/*
 * LIPR stub server (flow test sandbox). A router script for PHP's built-in server:
 *
 *     FLOW_LIPR_LOG=storage/flow/lipr-requests.jsonl php -S 127.0.0.1:8787 tests/Flow/Support/lipr-stub-server.php
 *
 * It stands in for the LIPR partner API at the network boundary: the app calls it with curl and Laravel's Http client
 * exactly as it calls LIPR. Nothing is forwarded and no money moves. Every business call is appended to the request
 * log; the callbacks LIPR would send later are posted by the simulator (Tests\Flow\Support\LiprSimulator, through
 * `do: lipr.callback` or `php artisan flow:sim-lipr`) from that log.
 *
 * Each reply has the shape its caller in the app checks (docs/qa/findings/G_lipr_payments.md lists the callers):
 *   POST …/auth/token                     {status:200, data:{accessToken}}                              not logged
 *   POST …/payments/mobile-money/stk      {status:200, success:true, data:[{success:true, reference}]}
 *   POST …/payments/mobile-money/send|paybill|till|pochi, …/payments/lipr, …/payments/bank-transfer/send,
 *        …/payments/disburse               the same list shape (supplier payouts, withdrawals)
 *   POST …/wallets/transfer               {status:200, success:true, data:{referenceId, reference}}     wallet to wallet
 *   POST …/wallets                        {status:200, success:true, data:{account}}                    new wallet id
 *   GET  …/wallets/{id}                   {status:200, success:true, data:{availableBalance}}           not logged
 *   POST …/preview                        {status:200, success:true, data:{amount, fee, totalAmount}}   no callback
 *   GET  …/app_transactions/{id}          the outcome the simulator recorded                            not logged
 *   anything else                         the STK list shape
 * The app needs `status` to be the integer 200, `data` a list for payments (data[0].success / data[0].reference) and
 * an object for wallet transfers (data.referenceId) and new wallets (data.account).
 *
 * References: FLOWLIPR<run><seq>, e.g. FLOWLIPRK7Q2XD0004. <run> is 6 random characters picked when the log is empty
 * (a new sandbox, or after LiprStub::clear()); <seq> is the entry's line number. References therefore never repeat
 * across clears and runs (lipr_payments.reference_id and transaction_id are unique in the app's database).
 *
 * Magic phone numbers, anywhere in the request body (so a wallet id such as LIPRW-254700000006 works too for wallet
 * transfers, which carry no phone), choose the scenario:
 *   254700000001 success · 254700000002 failure (callback "Failed") · 254700000003 success sent twice ·
 *   254700000004 success, answered 30 s late by `flow:sim-lipr` · 254700000005 timeout (only the timeout URL is called) ·
 *   254700000006 refused now (the reply refuses it; no callback ever comes)
 * Anything else: success.
 */

$log = getenv('FLOW_LIPR_LOG') ?: (__DIR__.'/../../../storage/flow/lipr-requests.jsonl');
$outcomesFile = dirname($log).'/lipr-outcomes.json';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = '/'.trim((string) preg_replace('~/+~', '/', (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/')), '/');
$raw = (string) file_get_contents('php://input');
$body = json_decode($raw, true);
if (! is_array($body)) {
    parse_str($raw, $body);
}

function stub_json(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
}

/** Which LIPR endpoint this is (the reply shape depends on it). */
function stub_kind(string $method, string $path): string
{
    return match (true) {
        str_starts_with($path, '/__stub/') => 'stub',
        str_ends_with($path, '/auth/token') => 'auth',
        (bool) preg_match('~/app_transactions/[^/]+$~', $path) => 'status',
        str_ends_with($path, '/preview') => 'preview',
        str_ends_with($path, '/wallets/transfer') => 'w2w',
        $method === 'GET' && (bool) preg_match('~/wallets/[^/]+$~', $path) => 'balance',
        $method === 'POST' && str_ends_with($path, '/wallets') => 'wallet_create',
        str_ends_with($path, '/payments/mobile-money/stk') => 'stk',
        (bool) preg_match('~/payments/(mobile-money/(send|paybill|till|pochi)|lipr|bank-transfer/send|bank|disburse)$~', $path) => 'payout',
        default => 'other',
    };
}

function stub_scenario(array $body): string
{
    if (preg_match('/2547000000(0[1-6])/', (string) json_encode($body), $m)) {
        return ['01' => 'success', '02' => 'failed', '03' => 'duplicate', '04' => 'delayed', '05' => 'timeout', '06' => 'refused'][$m[1]];
    }

    return 'success';
}

/** The amount the app asked for: recipients[0].amount (STK, payouts) or amount (wallet transfer). */
function stub_amount(array $body): int|float|null
{
    $first = $body['recipients'][0] ?? null;
    if (is_array($first) && isset($first['amount']) && is_numeric($first['amount'])) {
        return $first['amount'] + 0;
    }

    return isset($body['amount']) && is_numeric($body['amount']) ? $body['amount'] + 0 : null;
}

/** The phone in the request (STK payer, mobile payout payee), if there is one. */
function stub_phone(array $body): ?string
{
    foreach ([$body['customerAccountNumber'] ?? null, $body['recipients'][0]['account'] ?? null] as $value) {
        if (is_scalar($value) && preg_match('/^\+?\d{9,13}$/', (string) $value)) {
            return (string) $value;
        }
    }

    return null;
}

function stub_run_id(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $id = '';
    for ($i = 0; $i < 6; $i++) {
        $id .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }

    return $id;
}

function stub_record_outcome(string $file, string $reference, string $outcome): void
{
    $all = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    $all[$reference] = $outcome;
    file_put_contents($file, json_encode($all, JSON_PRETTY_PRINT), LOCK_EX);
}

$kind = stub_kind($method, $path);

if ($kind === 'stub') {
    if ($path === '/__stub/health') {
        stub_json(['ok' => true, 'log' => $log, 'stub' => 'flow-lipr', 'version' => 2]);
    } else {
        stub_json(['ok' => false, 'message' => 'Unknown stub path.'], 404);
    }

    return true;
}

// Authentication: LiprAuthService::authorize() needs a 2xx and data.accessToken
if ($kind === 'auth') {
    stub_json(['status' => 200, 'success' => true, 'message' => 'Token generated (flow LIPR stub)', 'data' => ['accessToken' => 'flow-stub-token', 'expiresIn' => 3600, 'tokenType' => 'Bearer']]);

    return true;
}

// Transaction status lookups: GET .../app_transactions/{id} (the app never calls this today; kept consistent with callbacks)
if ($kind === 'status') {
    preg_match('~/app_transactions/([^/]+)$~', $path, $m);
    $id = urldecode($m[1]);
    $outcomes = is_file($outcomesFile) ? (json_decode((string) file_get_contents($outcomesFile), true) ?: []) : [];
    $state = $outcomes[$id] ?? 'pending';
    $word = ['success' => 'Successful', 'failed' => 'Failed', 'refused' => 'Failed', 'pending' => 'Pending', 'timeout' => 'Pending'][$state] ?? 'Pending';
    stub_json(['status' => 200, 'success' => true, 'message' => 'ok', 'data' => [
        'id' => $id, 'referenceId' => $id, 'transactionId' => $id, 'status' => $word, 'transactionStatus' => $word,
        'resultCode' => $state === 'success' ? 0 : (in_array($state, ['failed', 'refused'], true) ? 1 : null),
    ]]);

    return true;
}

// Wallet balance: RetrieveBalanceService reads data.availableBalance (FLOW_LIPR_BALANCE, default 10,000,000 KES)
if ($kind === 'balance') {
    $balance = is_numeric(getenv('FLOW_LIPR_BALANCE')) ? getenv('FLOW_LIPR_BALANCE') + 0 : 10000000;
    stub_json(['status' => 200, 'success' => true, 'message' => 'Wallet retrieved (flow LIPR stub)', 'data' => [
        'account' => urldecode(basename($path)), 'availableBalance' => $balance, 'currentBalance' => $balance, 'currency' => 'KES',
    ]]);

    return true;
}

// Everything else is a request LIPR accepts (or refuses) now and, for payments, reports on later through the callback
if (! is_dir(dirname($log))) {
    @mkdir(dirname($log), 0775, true);
}
$lock = @fopen($log.'.lock', 'c');
if ($lock) {
    flock($lock, LOCK_EX);
}
try {
    $lines = is_file($log) ? (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
    $run = null;
    for ($i = count($lines) - 1; $i >= 0 && $run === null; $i--) {
        $previous = json_decode($lines[$i], true);
        $run = is_array($previous) && ! empty($previous['run']) ? (string) $previous['run'] : null;
    }
    $run ??= stub_run_id();
    $seq = count($lines) + 1;
    $reference = 'FLOWLIPR'.$run.sprintf('%04d', $seq);
    $scenario = stub_scenario($body);
    $hasCallback = ! in_array($kind, ['preview', 'wallet_create'], true);
    $first = is_array($body['recipients'][0] ?? null) ? $body['recipients'][0] : [];
    $entry = [
        'seq' => $seq,
        'run' => $run,
        'reference' => $reference,
        'kind' => $kind,
        'method' => $method,
        'path' => $path,
        'scenario' => $scenario,
        'request_id' => $body['requestId'] ?? null,
        'result_url' => $hasCallback ? ($body['resultUrl'] ?? $body['callbackUrl'] ?? $body['callBackUrl'] ?? null) : null,
        'timeout_url' => $hasCallback ? ($body['timeoutUrl'] ?? null) : null,
        'amount' => stub_amount($body),
        'phone' => stub_phone($body),
        'account' => $first['account'] ?? null,
        'business_number' => $first['businessNumber'] ?? null,
        'wallet' => $body['wallet'] ?? null,
        'from_wallet' => $body['fromWallet'] ?? null,
        'to_wallet' => $body['toWallet'] ?? null,
        'listing_id' => is_array($body['metadata'] ?? null) ? ($body['metadata']['listingId'] ?? $body['metadata']['listing_id'] ?? null) : null,
        'created_account' => $kind === 'wallet_create' && $scenario !== 'refused' ? 'FLOWWALLET'.$run.sprintf('%04d', $seq) : null,
        'body' => $body,
        'received_at' => gmdate('c'),
    ];
    file_put_contents($log, json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n", FILE_APPEND | LOCK_EX);
} finally {
    if ($lock) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

// Refused at request time: every caller reads one of these keys (status / success / data[0].success+reason / error)
if ($scenario === 'refused') {
    if ($entry['result_url']) {
        stub_record_outcome($outcomesFile, $reference, 'refused');
    }
    $reason = 'Insufficient balance (flow LIPR stub)';
    stub_json([
        'status' => 400, 'status_code' => 400, 'success' => false, 'message' => $reason, 'error' => $reason, 'errors' => [$reason],
        'data' => [['success' => false, 'reference' => null, 'reason' => $reason, 'message' => $reason]],
    ], 400);

    return true;
}

$requestId = $entry['request_id'];
stub_json(match ($kind) {
    // LiprW2W::send: status === 200, reference from data.referenceId
    'w2w' => [
        'status' => 200, 'status_code' => 200, 'success' => true, 'message' => 'Transfer initiated successfully', 'requestId' => $requestId,
        'data' => ['success' => true, 'referenceId' => $reference, 'reference' => $reference, 'requestId' => $requestId, 'status' => 'Pending'],
    ],
    // OrganizationWalletLipr::createAccount and WalletController::create_wallet: status === 200 and data.account
    'wallet_create' => [
        'status' => 200, 'status_code' => 200, 'success' => true, 'message' => 'Wallet created successfully',
        'data' => [
            'account' => $entry['created_account'], 'walletName' => $body['walletName'] ?? null, 'walletDescription' => $body['walletDescription'] ?? null,
            'parentWalletAccount' => $body['parentWalletAccount'] ?? null, 'availableBalance' => 0, 'currency' => 'KES',
        ],
    ],
    // LiprPreviewController passes the reply through; no fee is modelled
    'preview' => [
        'status' => 200, 'status_code' => 200, 'success' => true, 'message' => 'Preview (flow LIPR stub)',
        'data' => ['amount' => $entry['amount'], 'fee' => 0, 'totalAmount' => $entry['amount'], 'currency' => 'KES'],
    ],
    // STK and payouts: status === 200 (checkout, subscription), success (program wallet, LiprPaymentService), data[0].success
    // (organization and user deposits) and one reference, only in data[0].reference (every reference finder reaches it)
    default => [
        'status' => 200, 'status_code' => 200, 'success' => true, 'message' => 'Transactions initiated successfully', 'requestId' => $requestId,
        'data' => [['success' => true, 'reference' => $reference, 'reason' => null, 'message' => 'Request accepted (flow LIPR stub)']],
    ],
});

return true;
