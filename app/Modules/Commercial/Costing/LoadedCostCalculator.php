<?php

namespace App\Modules\Commercial\Costing;

use App\Modules\Commercial\Models\AllocationRule;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Micros;
use Carbon\CarbonInterface;

/**
 * Fully loaded AI cost = direct provider + OCR/document tools + retries/storage/monitoring + billing/support.
 * All four components are itemized and stored. Allocation rules (Q-ALLOC, pct_of_direct by default) are versioned
 * and effective-dated; per_period rules are applied at period close (AllocationEngine), not per event.
 */
class LoadedCostCalculator
{
    public const COMPONENTS = ['direct_provider', 'ocr_document_tools', 'retries_storage_monitoring', 'billing_support'];

    /** Explicit components (calculator input / golden example). Values are decimal strings in base currency. */
    public static function fromComponents(array $c): array
    {
        $out = [];
        $total = Micros::zero();
        foreach (self::COMPONENTS as $k) {
            $m = Micros::ofDecimal(Dec::input($c[$k] ?? '0'));
            $out[$k] = $m->value;
            $total = $total->add($m);
        }

        return ['components' => $out, 'loaded' => $total, 'allocation_version' => null];
    }

    /**
     * Components for one metered event.
     * @return array{components:array<string,int>, loaded:Micros, allocation_version:?int}
     */
    public function forEvent(Micros $direct, Micros $ocr, string|int $units = 1, ?CarbonInterface $at = null): array
    {
        $rules = $this->rules($at);
        $base = $direct;
        $components = ['direct_provider' => $direct->value, 'ocr_document_tools' => $ocr->value, 'retries_storage_monitoring' => 0, 'billing_support' => 0];
        $version = null;
        foreach ($rules as $rule) {
            if (! array_key_exists($rule->component, $components) || $rule->component === 'direct_provider') continue;
            $add = match ($rule->method) {
                'pct_of_direct' => $base->multiply(Dec::div(Dec::input($rule->value), 100))->value,
                'fixed_per_unit' => Dec::toInt(Dec::mul(Dec::input($rule->value), Dec::input($units))),
                default => 0, // per_period → period close
            };
            $components[$rule->component] += $add;
            $version = max($version ?? 0, (int) $rule->version);
        }
        $loaded = Micros::of(array_sum($components));

        return ['components' => $components, 'loaded' => $loaded, 'allocation_version' => $version];
    }

    /** Reference loaded cost of a unit given a reference direct cost (used to derive rate cards). */
    public function loadReference(Micros $direct, Micros $ocr = new Micros(0)): Micros
    {
        return $this->forEvent($direct, $ocr)['loaded'];
    }

    public function rules(?CarbonInterface $at = null)
    {
        $date = ($at ?? now())->toDateString();

        return AllocationRule::whereIn('status', ['active', 'retired'])->whereDate('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->orderBy('component')->orderByDesc('version')->get()->unique('component')->values();
    }
}
