<?php

namespace App\Modules\Commercial\Metering;

use App\Modules\Commercial\Costing\AiCostRates;
use App\Modules\Commercial\Costing\LoadedCostCalculator;
use App\Modules\Commercial\Credits\ContinuationService;
use App\Modules\Commercial\Credits\CreditLedger;
use App\Modules\Commercial\Credits\ThresholdAlerts;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\MeteringFailure;
use App\Modules\Commercial\Models\Reservation;
use App\Modules\Commercial\Models\UsageEvent;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Micros;
use App\Modules\Commercial\Money\Money;
use App\Modules\Commercial\Policy\PricingPolicy;
use App\Modules\Commercial\Pricing\RateCards;
use App\Modules\Commercial\Support\OrgAccess;
use App\Service\Misc\ErrorLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The one metering entry point (Section 7). Called at every metering point. It:
 *   1. is idempotent on `idempotency_key` (reference type + id + stage + attempt);
 *   2. computes direct cost from effective cost rates (snapshotting versions); estimates tokens from text length
 *      when a provider returns none (cost_estimated = true);
 *   3. applies allocation rules → fully loaded cost with the four itemized components;
 *   4. classifies usage (customer / retry / failure / internal_test / system);
 *   5. charges credits for successful billable customer usage (settling the gate's reservation), PAYG only when the
 *      gate allowed it, then runs the threshold alerts;
 *   6. writes one append-only usage event.
 * It never throws: a failure is logged, stored for retry (commercial_metering_failures) and shown on the health page.
 */
class UsageMeter
{
    public function __construct(
        private AiCostRates $rates = new AiCostRates(),
        private LoadedCostCalculator $loaded = new LoadedCostCalculator(),
        private CreditLedger $ledger = new CreditLedger(),
        private RateCards $rateCards = new RateCards(),
        private ThresholdAlerts $alerts = new ThresholdAlerts(),
        private ContinuationService $continuations = new ContinuationService(),
    ) {
    }

    public function record(array $e): ?UsageEvent
    {
        if (! config('commercial.enabled')) return null;
        if (! config('commercial.metering') && empty($e['reservation_key'])) return null;
        try {
            return $this->write($e);
        } catch (\Throwable $ex) {
            $this->failed($e, $ex);

            return null;
        }
    }

    /** Retry stored failures (scheduler). */
    public function retryFailures(): array
    {
        $done = ['resolved' => 0, 'failed' => 0];
        $max = (int) config('commercial.metering_retry.max_attempts', 5);
        MeteringFailure::whereNull('resolved_at')->where('attempts', '<', $max)->orderBy('id')->limit(200)->get()->each(function (MeteringFailure $f) use (&$done) {
            try {
                $this->write($f->payload);
                $f->update(['resolved_at' => now()]);
                $done['resolved']++;
            } catch (\Throwable $ex) {
                $f->update(['attempts' => $f->attempts + 1, 'error' => mb_substr($ex->getMessage(), 0, 1000)]);
                $done['failed']++;
            }
        });

        return $done;
    }

    private function write(array $e): UsageEvent
    {
        $key = (string) ($e['idempotency_key'] ?? '');
        if ($key === '') throw new \InvalidArgumentException('idempotency_key is required');
        if ($existing = UsageEvent::where('idempotency_key', $key)->first()) return $existing;

        $occurred = isset($e['occurred_at']) ? \Carbon\Carbon::parse($e['occurred_at']) : now();
        $orgId = isset($e['organization_id']) ? (int) $e['organization_id'] : null;
        $contract = OrgAccess::contractFor($orgId);
        $policy = PricingPolicy::forContract($contract);
        $action = (string) ($e['action_type'] ?? 'knowledge_task');
        $units = Dec::input($e['units'] ?? 1);
        $status = (string) ($e['status'] ?? 'success');

        // 2. Direct cost
        $estimated = false;
        $tokensIn = (int) ($e['tokens_in'] ?? 0);
        $tokensOut = (int) ($e['tokens_out'] ?? 0);
        if ($tokensIn === 0 && $tokensOut === 0 && ! empty($e['text_chars'])) {
            $tokensIn = (int) ceil(((int) $e['text_chars']) / 4);
            $tokensOut = (int) ceil(((int) ($e['output_chars'] ?? 0)) / 4);
            $estimated = true;
        }
        $provider = $e['provider'] ?? null;
        $direct = ['cost' => Micros::zero(), 'version' => null, 'free_tier' => false, 'unknown' => false, 'lines' => []];
        if ($provider && ($tokensIn || $tokensOut)) {
            $direct = $this->rates->cost((string) $provider, $e['model'] ?? null, ['input_token' => $tokensIn, 'output_token' => $tokensOut], $occurred);
            if ($direct['unknown']) $estimated = true;
        }
        if (isset($e['extra_direct_cost_micros'])) $direct['cost'] = $direct['cost']->add(Micros::of((int) $e['extra_direct_cost_micros']));
        $pages = (int) ($e['pages'] ?? 0);
        $ocrPages = (int) ($e['ocr_pages'] ?? 0);
        $ocr = $this->rates->cost('local', '*', ['ocr_page' => $ocrPages, 'document_page' => max(0, $pages - $ocrPages)], $occurred);

        // 3. Loaded cost
        $lc = $this->loaded->forEvent($direct['cost'], $ocr['cost'], $units, $occurred);

        // 4. Class
        $class = UsageClassifier::classify($e + ['organization_id' => $orgId]);

        // 5. Credits
        $credits = Credits::zero();
        if ($status === 'success' && $policy->charges($class) && $contract) {
            $credits = $this->rateCards->credits($contract, $action, $units);
        }
        $reservationKey = $e['reservation_key'] ?? null;
        $mode = OrgAccess::enforcement($orgId);

        return DB::transaction(function () use ($e, $key, $occurred, $orgId, $contract, $policy, $action, $units, $status, $estimated, $tokensIn, $tokensOut,
            $provider, $direct, $pages, $lc, $class, $credits, $reservationKey, $mode, $ocr) {
            $charged = ['prepaid' => Credits::zero(), 'payg' => Credits::zero(), 'uncharged' => Credits::zero(), 'allotments' => []];
            if ($contract && $credits->isPositive()) {
                $reservation = $reservationKey ? Reservation::where('reference_key', $reservationKey)->first() : null;
                $allowPayg = $reservation?->charge_basis === 'payg';
                $charged = $this->ledger->consume($contract, $credits, $key, $reservationKey, $allowPayg);
                if ($charged['payg']->isPositive()) $this->continuations->recordPaygUse($contract, $charged['payg']);
            } elseif ($contract && $reservationKey && ($r = Reservation::where('reference_key', $reservationKey)->where('status', 'open')->first())) {
                $this->ledger->release($r, $status === 'success' ? 'not_charged' : 'failed');
            }

            $basis = 'none';
            if ($charged['payg']->isPositive() && ! $charged['prepaid']->isPositive()) $basis = 'payg';
            elseif ($charged['prepaid']->isPositive()) {
                $sources = array_unique(array_column($charged['allotments'], 'source'));
                $basis = array_diff($sources, ['included', 'rollover', 'goodwill', 'adjustment']) ? 'prepaid' : 'included';
            }
            $chargedTotal = $charged['prepaid']->add($charged['payg']);
            $paygMinor = $charged['payg']->isPositive() ? Money::ofDecimal(Dec::mul($charged['payg']->value, $policy->paygPricePerCredit()))->minor : 0;

            $event = UsageEvent::create([
                'uuid' => (string) Str::uuid(), 'idempotency_key' => $key, 'organization_id' => $orgId, 'contract_id' => $contract?->id,
                'program_id' => $e['program_id'] ?? null, 'round_id' => $e['round_id'] ?? null, 'application_id' => $e['application_id'] ?? null,
                'user_id' => $e['user_id'] ?? null, 'action_type' => $action, 'units' => $units, 'status' => $status, 'usage_class' => $class,
                'provider' => $provider, 'model' => $e['model'] ?? null, 'tokens_in' => $tokensIn, 'tokens_out' => $tokensOut, 'pages' => $pages,
                'direct_cost_micros' => $lc['components']['direct_provider'], 'loaded_cost_micros' => $lc['loaded']->value,
                'cost_estimated' => $estimated, 'free_tier' => (bool) ($direct['free_tier'] || ($provider === null && $ocr['free_tier'])),
                'cost_components' => $lc['components'], 'credits_charged' => $chargedTotal->value, 'charge_basis' => $basis,
                'payg_credits' => $charged['payg']->value, 'payg_amount_minor' => $paygMinor, 'shadow' => $mode === 'off',
                'rate_card_version' => $contract ? $this->rateCards->forContract($contract)?->version : null,
                'cost_rate_version' => $direct['version'] ?? $ocr['version'], 'allocation_version' => $lc['allocation_version'],
                'policy_version' => $policy->version(), 'occurred_at' => $occurred,
                'reference_type' => $e['reference_type'] ?? null, 'reference_id' => isset($e['reference_id']) ? (string) $e['reference_id'] : null,
                'meta' => array_filter(array_merge((array) ($e['meta'] ?? []), [
                    'attempt' => $e['attempt'] ?? null, 'uncharged_credits' => $charged['uncharged']->isPositive() ? $charged['uncharged']->value : null,
                    'cost_lines' => array_merge($direct['lines'], $ocr['lines']) ?: null, 'allotments' => $charged['allotments'] ?: null,
                ]), fn ($v) => $v !== null),
                'created_at' => now(),
            ]);

            if ($contract && $chargedTotal->isPositive()) {
                DB::afterCommit(function () use ($contract) {
                    try {
                        $this->alerts->check($contract);
                    } catch (\Throwable $ex) {
                        ErrorLogService::report($ex, ['area' => 'commercial.alerts']);
                    }
                });
            }

            return $event;
        });
    }

    private function failed(array $e, \Throwable $ex): void
    {
        // An open reservation is kept: the retry settles it, or the stale-reservation job releases it.
        try {
            MeteringFailure::create(['idempotency_key' => $e['idempotency_key'] ?? null, 'payload' => $e, 'error' => mb_substr($ex->getMessage(), 0, 1000)]);
            ErrorLogService::report($ex, ['area' => 'commercial.metering', 'key' => $e['idempotency_key'] ?? null]);
        } catch (\Throwable) {
            // Metering must never fail the customer's action.
        }
    }
}
