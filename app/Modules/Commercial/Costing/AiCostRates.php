<?php

namespace App\Modules\Commercial\Costing;

use App\Modules\Commercial\Models\AiCostRate;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Micros;
use Carbon\CarbonInterface;

/**
 * Effective-dated, versioned provider unit costs. Rates are micros per 1,000,000 units (token prices are tiny).
 * Free-tier providers cost 0 but stay listed (is_free_tier). Unknown provider/model → cost 0 with `estimated`.
 */
class AiCostRates
{
    /** @return array{rate:?AiCostRate} */
    public function resolve(string $provider, ?string $model, string $unit, ?CarbonInterface $at = null): ?AiCostRate
    {
        $date = ($at ?? now())->toDateString();

        return AiCostRate::whereIn('status', ['active', 'retired'])->where('provider', $provider)->where('unit', $unit)
            ->whereIn('model', array_filter([$model, '*']))
            ->whereDate('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->orderByRaw("CASE WHEN model = '*' THEN 1 ELSE 0 END")->orderByDesc('version')->first();
    }

    /**
     * Direct cost of an action from its measured units.
     * @param array<string,int> $units e.g. ['input_token' => 1200, 'output_token' => 300]
     * @return array{cost:Micros, version:?int, free_tier:bool, unknown:bool, lines:array}
     */
    public function cost(string $provider, ?string $model, array $units, ?CarbonInterface $at = null): array
    {
        $total = Micros::zero();
        $version = null;
        $free = true;
        $unknown = false;
        $lines = [];
        foreach ($units as $unit => $qty) {
            if ((int) $qty <= 0) continue;
            $rate = $this->resolve($provider, $model, $unit, $at);
            if (! $rate) {
                $unknown = true;
                $free = false;
                $lines[] = ['unit' => $unit, 'quantity' => (int) $qty, 'rate_id' => null, 'cost_micros' => 0];
                continue;
            }
            $cost = Micros::of(Dec::toInt(Dec::div(Dec::mul($qty, $rate->unit_cost_micros_per_million), 1000000)));
            $total = $total->add($cost);
            $version = max($version ?? 0, (int) $rate->version);
            $free = $free && $rate->is_free_tier;
            $lines[] = ['unit' => $unit, 'quantity' => (int) $qty, 'rate_id' => $rate->id, 'cost_micros' => $cost->value];
        }

        return ['cost' => $total, 'version' => $version, 'free_tier' => $free && ! $unknown && $lines !== [], 'unknown' => $unknown, 'lines' => $lines];
    }

    public static function currentVersion(): int
    {
        return (int) AiCostRate::where('status', 'active')->max('version');
    }
}
