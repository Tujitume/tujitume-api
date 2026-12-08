<?php

namespace App\Service\Demo;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Test money of 7-day demo accounts. The owner decided (2026-12-07) that a demo can do everything, with test money that
 * is never mixed with real money. The rules, enforced here and nowhere else:
 *
 *  - A demo wallet exists only in demo_wallets: its account starts with "demo-" and is never created at LIPR.
 *  - Every LIPR call goes through intercept() first. A call that involves a demo wallet, or that is made while a demo
 *    account is acting (or while a simulated result is being processed), is answered here and never sent.
 *  - Demo money moves only between demo wallets (or into Tujitume's own wallet, where it just disappears). Real money is
 *    never sent to a demo wallet, and a demo can never move real money: those calls are refused.
 *  - While a demo is acting, LIPR's address is pointed at a host that does not exist, the LIPR token is a dummy and
 *    Stripe's HTTP client refuses every call: a payment path this class does not know still cannot reach a provider.
 */
class DemoMoney
{
    public const PREFIX = 'demo-';
    public const DUMMY_TOKEN = 'demo-no-token';
    private const NOWHERE = 'https://lipr.demo.invalid';

    private static bool $context = false;
    private static ?string $savedBasePath = null;
    /** @var array<int, array{url: string, payload: array}> */
    private static array $pending = [];
    private static bool $flushScheduled = false;

    // ─── Who is acting ──────────────────────────────────────────────────

    public static function isDemoWallet(?string $account): bool
    {
        return is_string($account) && str_starts_with($account, self::PREFIX);
    }

    public static function isDemoUser(?User $user): bool
    {
        if (! $user) return false;

        // Not cached: ids are reused (tests, a deleted demo) and a worker serves many people
        return (bool) ($user->organization_id
            && Organization::whereKey($user->organization_id)->where('is_trial', true)->exists());
    }

    /** True while a demo account is acting or a simulated result is being processed: nothing may reach a provider. */
    public static function active(): bool
    {
        if (self::$context) return true;
        try {
            return self::isDemoUser(auth()->user() ?? auth('sanctum')->user());
        } catch (\Throwable) {
            return false;
        }
    }

    /** Switches every provider off for the rest of this request (DemoMoneyGuard, and while results are processed). */
    public static function enter(): void
    {
        if (self::$context) return;
        self::$context = true;
        self::$savedBasePath = (string) config('services.lipr.base_path');
        config(['services.lipr.base_path' => self::NOWHERE]);
        \Stripe\ApiRequestor::setHttpClient(new DemoStripeBlocker());
    }

    public static function leave(): void
    {
        if (! self::$context) return;
        self::$context = false;
        config(['services.lipr.base_path' => self::$savedBasePath]);
        self::$savedBasePath = null;
        \Stripe\ApiRequestor::setHttpClient(null);
    }

    /** Runs $fn with every provider switched off; leaves the state as it found it. */
    public static function run(callable $fn): mixed
    {
        $entered = ! self::$context;
        self::enter();
        try {
            return $fn();
        } finally {
            if ($entered) self::leave();
        }
    }

    /** For tests: forget everything kept between calls. */
    public static function reset(): void
    {
        self::leave();
        self::$pending = [];
        self::$flushScheduled = false;
    }

    // ─── Ledger ─────────────────────────────────────────────────────────

    public static function balance(string $account): ?float
    {
        $balance = DB::table('demo_wallets')->where('account', $account)->value('balance');

        return $balance === null ? null : (float) $balance;
    }

    public static function openWallet(?string $label, ?int $organizationId, ?int $userId, float $opening = 0): string
    {
        $account = self::PREFIX.Str::lower(Str::random(16));
        DB::table('demo_wallets')->insert([
            'account' => $account, 'organization_id' => $organizationId, 'user_id' => $userId, 'label' => $label,
            'balance' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($opening > 0) self::credit($account, $opening, 'opening', null, null, 'Test money to try Tujitume');

        return $account;
    }

    /**
     * Opens a demo person's My Wallet: a demo account with KSh 0 (the owner decided 2026-12-07 that a demo starts empty,
     * like a real account: they set up the wallet and deposit test money themselves). Only for people of a demo
     * organization, and only once; a real wallet is never touched.
     */
    public static function openForUser(User $user): string
    {
        if (! self::isDemoUser($user)) {
            throw new DemoMoneyRefused('Test money is only for demo accounts.');
        }
        if (filled($user->lipr_wallet)) {
            if (! self::isDemoWallet($user->lipr_wallet)) {
                throw new DemoMoneyRefused('This demo account has a real wallet; test money is not added to it.');
            }

            return $user->lipr_wallet;
        }

        $account = self::openWallet(trim($user->first_name.' '.$user->last_name), $user->organization_id, $user->id);
        $user->forceFill(['lipr_wallet' => $account])->save();

        return $account;
    }

    /** Opens a demo organization's wallet: a demo account with KSh 0. Only for demo organizations, and only once. */
    public static function openForOrganization(Organization $organization): string
    {
        if (! $organization->is_trial) {
            throw new DemoMoneyRefused('Test money is only for demo organizations.');
        }
        if (filled($organization->lipr_wallet)) {
            if (! self::isDemoWallet($organization->lipr_wallet)) {
                throw new DemoMoneyRefused('This demo organization has a real wallet; test money is not added to it.');
            }

            return $organization->lipr_wallet;
        }

        $account = self::openWallet($organization->name, $organization->id, null);
        $organization->forceFill(['lipr_wallet' => $account])->save();

        return $account;
    }

    /** Deletes a demo's wallets and their history (with the demo). */
    public static function forget(int $organizationId, array $userIds = []): void
    {
        $accounts = DB::table('demo_wallets')->where('organization_id', $organizationId)
            ->orWhereIn('user_id', $userIds ?: [0])->pluck('account');
        DB::table('demo_wallet_entries')->whereIn('account', $accounts)->delete();
        DB::table('demo_wallets')->whereIn('account', $accounts)->delete();
    }

    private static function credit(string $account, float $amount, string $kind, ?string $reference, ?string $counterparty, ?string $narration): void
    {
        self::apply($account, $amount, $kind, $reference, $counterparty, $narration);
    }

    private static function debit(string $account, float $amount, string $kind, ?string $reference, ?string $counterparty, ?string $narration): void
    {
        self::apply($account, -$amount, $kind, $reference, $counterparty, $narration);
    }

    private static function apply(string $account, float $amount, string $kind, ?string $reference, ?string $counterparty, ?string $narration): void
    {
        if (! self::isDemoWallet($account)) {
            throw new DemoMoneyRefused('Only demo wallets hold test money.');
        }
        DB::transaction(function () use ($account, $amount, $kind, $reference, $counterparty, $narration) {
            $wallet = DB::table('demo_wallets')->where('account', $account)->lockForUpdate()->first();
            if (! $wallet) throw new DemoMoneyRefused('This demo wallet does not exist.');
            $after = round((float) $wallet->balance + $amount, 2);
            if ($after < 0) throw new DemoMoneyRefused('Not enough test money in this demo wallet.');
            DB::table('demo_wallets')->where('account', $account)->update(['balance' => $after, 'updated_at' => now()]);
            DB::table('demo_wallet_entries')->insert([
                'account' => $account, 'amount' => round($amount, 2), 'balance_after' => $after, 'kind' => $kind,
                'reference' => $reference, 'counterparty' => $counterparty ? Str::limit($counterparty, 97) : null,
                'narration' => $narration ? Str::limit($narration, 188) : null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    // ─── The gate in front of LIPR ──────────────────────────────────────

    /**
     * Call before any LIPR request. Null: not a demo matter, send it. An array: LIPR's answer, simulated (or a refusal in
     * LIPR's shape); the request must not be sent.
     */
    public static function intercept(string $method, string $url, array $fields = []): ?array
    {
        $path = self::pathOf($url);
        $active = self::active();
        [$source, $receivers] = self::walletsOf($path, $fields);
        $anyDemo = self::isDemoWallet($source) || collect($receivers)->contains(fn ($r) => self::isDemoWallet($r['account']));
        if (! $active && ! $anyDemo) return null;

        try {
            return self::simulate(strtoupper($method), $path, $fields, $source, $receivers, $active);
        } catch (DemoMoneyRefused $e) {
            Log::info('Demo money refused', ['path' => $path, 'reason' => $e->getMessage()]);

            return self::refusal($e->getMessage());
        }
    }

    /** The part after /partners/v1, e.g. "/wallets/transfer". */
    private static function pathOf(string $url): string
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? $url);
        $at = strpos($path, 'partners/v1');

        return '/'.ltrim($at === false ? $path : substr($path, $at + strlen('partners/v1')), '/');
    }

    /** @return array{0: ?string, 1: array<int, array{account: ?string, amount: float}>} */
    private static function walletsOf(string $path, array $fields): array
    {
        if (preg_match('#^/wallets/([^/]+)$#', $path, $m) && $m[1] !== 'transfer') return [urldecode($m[1]), []];
        if (str_starts_with($path, '/wallets/transfer')) {
            return [$fields['fromWallet'] ?? null, [['account' => $fields['toWallet'] ?? null, 'amount' => (float) ($fields['amount'] ?? 0)]]];
        }
        if (str_starts_with($path, '/payments/lipr')) {
            return [$fields['wallet'] ?? null, array_map(fn ($r) => ['account' => $r['account'] ?? null, 'amount' => (float) ($r['amount'] ?? 0)], $fields['recipients'] ?? [])];
        }
        if (str_starts_with($path, '/payments/disburse')) return [$fields['payment']['wallet_account'] ?? null, []];

        return [$fields['wallet'] ?? null, []];
    }

    private static function simulate(string $method, string $path, array $fields, ?string $source, array $receivers, bool $active): array
    {
        if ($path === '/auth/token') return ['status' => 200, 'data' => ['accessToken' => self::DUMMY_TOKEN]];

        // Fee previews: test money has no fees
        if (str_ends_with($path, '/preview')) {
            $amount = (float) ($fields['amount'] ?? collect($fields['recipients'] ?? [])->sum('amount'));

            return ['status' => 200, 'success' => true, 'data' => ['amount' => $amount, 'fee' => 0, 'charges' => 0, 'totalAmount' => $amount, 'demo' => true]];
        }

        if ($method === 'GET' && str_starts_with($path, '/app_transactions/')) {
            return ['status' => 200, 'data' => ['reference' => basename($path), 'transactionStatus' => 'Successful']];
        }

        if ($method === 'GET' && str_starts_with($path, '/wallets/')) {
            if (! self::isDemoWallet($source)) throw new DemoMoneyRefused('A demo account cannot read a real wallet.');
            $balance = self::balance($source);
            if ($balance === null) throw new DemoMoneyRefused('This demo wallet does not exist.');

            return ['status' => 200, 'success' => true, 'message' => 'Wallet', 'data' => [
                'account' => $source, 'availableBalance' => $balance, 'balance' => $balance, 'currency' => 'KES', 'demo' => true,
            ]];
        }

        if ($method === 'POST' && $path === '/wallets') {
            if (! $active) throw new DemoMoneyRefused('Demo wallets are only opened for demo accounts.');
            $user = auth()->user() ?? auth('sanctum')->user();
            $account = self::openWallet($fields['walletName'] ?? null, $user?->organization_id, $user?->id);

            return ['status' => 200, 'success' => true, 'message' => 'Wallet created', 'data' => ['account' => $account, 'demo' => true]];
        }

        $reference = 'demo-ref-'.Str::lower(Str::random(14));
        $narration = $fields['narration'] ?? $fields['payment']['narration'] ?? null;
        $platform = (string) \App\Models\Misc\Setting::where('key', 'platform_lipr_wallet')->value('value');

        // Money paid in by M-Pesa (STK): no phone is ever asked to pay; it lands in the demo wallet straight away
        if (str_starts_with($path, '/payments/mobile-money/stk')) {
            $amount = (float) collect($fields['recipients'] ?? [])->sum('amount');
            if (self::isDemoWallet($source)) {
                if (! $active) throw new DemoMoneyRefused('Real money can never be paid into a demo wallet.');
                self::credit($source, $amount, 'deposit', $reference, null, $narration);
            } elseif (! $active) {
                throw new DemoMoneyRefused('Real money can never be paid into a demo wallet.');
            }
            // else: a demo paying Tujitume (a checkout) — the test money is accepted and goes nowhere

            return self::accepted($reference, $fields, $amount);
        }

        if (str_starts_with($path, '/wallets/transfer') || str_starts_with($path, '/payments/lipr')) {
            $total = 0;
            DB::transaction(function () use ($source, $receivers, $platform, $active, $reference, $narration, &$total) {
                foreach ($receivers as $receiver) {
                    self::transfer($source, $receiver['account'], $receiver['amount'], $platform, $active, $reference, $narration);
                    $total += $receiver['amount'];
                }
            });

            return self::accepted($reference, $fields, $total);
        }

        // Money paid out (M-Pesa, paybill, till, bank): nothing is ever sent anywhere
        if (preg_match('#^/payments/(mobile-money/(send|paybill|till|pochi)|bank-transfer/send|disburse)#', $path)) {
            $amount = (float) ($fields['payment']['amount'] ?? collect($fields['recipients'] ?? [])->sum('amount') ?: ($fields['amount'] ?? 0));
            if (self::isDemoWallet($source)) {
                self::debit($source, $amount, 'payout', $reference, $fields['customerAccountNumber'] ?? $fields['payment']['till_number'] ?? null, $narration);
            } elseif (! ($active && $source === $platform && $platform !== '')) {
                throw new DemoMoneyRefused('A demo account cannot move real money.');
            }

            return self::accepted($reference, $fields, $amount);
        }

        throw new DemoMoneyRefused('This payment is not available in a demo account.');
    }

    private static function transfer(?string $from, ?string $to, float $amount, string $platform, bool $active, string $reference, ?string $narration): void
    {
        $fromDemo = self::isDemoWallet($from);
        $toDemo = self::isDemoWallet($to);
        $isPlatform = fn (?string $w) => $platform !== '' && $w === $platform;

        if ($fromDemo && $toDemo) {
            self::debit($from, $amount, 'transfer_out', $reference, $to, $narration);
            self::credit($to, $amount, 'transfer_in', $reference, $from, $narration);
        } elseif ($fromDemo && $isPlatform($to)) {
            // A demo paying Tujitume: the test money leaves the demo wallet and goes nowhere
            self::debit($from, $amount, 'transfer_out', $reference, 'tujitume', $narration);
        } elseif ($fromDemo) {
            throw new DemoMoneyRefused('Test money can only go to other demo wallets.');
        } elseif ($isPlatform($from) && $toDemo && $active) {
            // Tujitume paying out a demo's own test payment (milestones, fees): no real money leaves Tujitume's wallet
            self::credit($to, $amount, 'transfer_in', $reference, 'tujitume', $narration);
        } elseif ($toDemo) {
            throw new DemoMoneyRefused('Real money can never be sent to a demo wallet.');
        } else {
            throw new DemoMoneyRefused('A demo account cannot move real money.');
        }
    }

    /** LIPR's "accepted" answer (every shape the callers read), and its result callback, as LIPR would send it. */
    private static function accepted(string $reference, array $fields, float $amount): array
    {
        $resultUrl = $fields['resultUrl'] ?? $fields['payment']['callback_url'] ?? null;
        if (is_string($resultUrl) && $resultUrl !== '') {
            self::queueCallback($resultUrl, [
                'requestId' => $fields['requestId'] ?? null,
                'metadata' => $fields['metadata'] ?? $fields['payment']['metadata'] ?? null,
                'transaction' => [
                    'reference' => $reference, 'id' => 'demo-tx-'.Str::lower(Str::random(12)),
                    'transactionStatus' => 'Successful', 'amount' => $amount,
                ],
            ]);
        }

        return [
            'status' => 200, 'success' => true, 'message' => 'Transactions initiated successfully', 'demo' => true,
            'referenceId' => $reference,
            'data' => [['success' => true, 'reference' => $reference, 'requestId' => $fields['requestId'] ?? null]],
        ];
    }

    private static function refusal(string $message): array
    {
        return [
            'status' => 422, 'status_code' => 422, 'success' => false, 'message' => $message, 'error' => $message, 'demo' => true,
            'data' => [['success' => false, 'reason' => $message]],
        ];
    }

    // ─── Results (what LIPR would post back) ────────────────────────────

    private static function queueCallback(string $url, array $payload): void
    {
        self::$pending[] = ['url' => $url, 'payload' => $payload];
        if (self::$flushScheduled || app()->runningUnitTests()) return;
        self::$flushScheduled = true;
        // After the response: the caller first writes its own pending row for the reference, as with real LIPR
        app()->terminating(function () {
            self::$flushScheduled = false;
            self::flushCallbacks();
        });
    }

    /** Delivers the simulated results to the app's own callback routes, with every provider switched off. */
    public static function flushCallbacks(): void
    {
        self::run(function () {
            $guard = 0;
            while (($callback = array_shift(self::$pending)) && $guard++ < 50) {
                try {
                    $request = Request::create($callback['url'], 'POST', [], [], [], [
                        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
                    ], json_encode($callback['payload']));
                    $response = app(HttpKernel::class)->handle($request);
                    if ($response->getStatusCode() >= 400) {
                        Log::warning('Demo money result was refused', ['url' => strtok($callback['url'], '?'), 'status' => $response->getStatusCode()]);
                    }
                } catch (\Throwable $e) {
                    Log::warning('Demo money result failed: '.$e->getMessage());
                }
            }
        });
    }
}
