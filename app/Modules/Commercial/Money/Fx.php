<?php

namespace App\Modules\Commercial\Money;

use App\Modules\Commercial\Models\FxRate;
use App\Service\Misc\ErrorLogService;
use Illuminate\Support\Facades\Http;

/**
 * USD→KES snapshots (Q-FX: USD base, KES display). Rates are stored as decimal strings in commercial_fx_rates and every
 * proposal / invoice keeps the rate it used. The live source is refreshed at most once per `fx.max_age_hours`; when it
 * fails, the latest stored rate is used. Floats from the source are formatted to 8 decimals once, then only BCMath.
 */
class Fx
{
    public function current(string $quote = 'KES'): ?FxRate
    {
        $latest = FxRate::where('base', 'USD')->where('quote', $quote)->orderByDesc('effective_at')->orderByDesc('id')->first();
        $maxAge = (int) config('commercial.fx.max_age_hours', 24);
        if ($latest && $latest->effective_at->gt(now()->subHours($maxAge))) return $latest;

        return $this->refresh($quote) ?? $latest;
    }

    public function refresh(string $quote = 'KES'): ?FxRate
    {
        if (app()->runningUnitTests() && ! config('commercial.fx.fetch_in_tests', false)) return null;
        try {
            $response = Http::timeout(10)->get((string) config('commercial.fx.source_url'));
            if (! $response->ok()) return null;
            $rate = null;
            $json = $response->json();
            foreach ((array) $json as $row) {
                if (is_array($row) && ($row['quote'] ?? null) === $quote) $rate = $row['rate'] ?? null;
            }
            $rate ??= $json['rates'][$quote] ?? null;
            if (! is_numeric($rate) || $rate <= 0) return null;

            return $this->store(sprintf('%.8F', $rate), 'frankfurter', null, $quote);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['area' => 'commercial.fx']);

            return null;
        }
    }

    public function store(string $rate, string $source, ?int $adminId = null, string $quote = 'KES'): FxRate
    {
        return FxRate::create(['base' => 'USD', 'quote' => $quote, 'rate' => Dec::fixed($rate, 8), 'effective_at' => now(), 'source' => $source, 'created_by' => $adminId]);
    }

    /** USD money → KES money at a rate (half-up to cents). */
    public static function convert(Money $usd, string $rate, string $quote = 'KES'): Money
    {
        return Money::minor(Dec::toInt(Dec::mul($usd->minor, $rate)), $quote);
    }
}
