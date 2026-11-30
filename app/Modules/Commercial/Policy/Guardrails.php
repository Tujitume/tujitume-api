<?php

namespace App\Modules\Commercial\Policy;

use App\Modules\Commercial\Money\Dec;

/**
 * Markup is not margin (Appendix A): ×2.00 = 100% markup = 50.0% margin; ×2.25 = 125% markup = 55.6% margin.
 *   markup %       = (factor − 1) × 100
 *   gross margin % = (1 − 1/factor) × 100, displayed to one decimal (half-up)
 */
final class Guardrails
{
    public static function markupPct(string $factor): string
    {
        return Dec::fixed(Dec::mul(Dec::sub($factor, 1), 100), 1);
    }

    public static function marginPct(string $factor): string
    {
        return Dec::fixed(Dec::mul(Dec::sub(1, Dec::div(1, $factor)), 100), 1);
    }

    /** Margin of a price over a cost (both in the same units), one decimal. Null when price is 0. */
    public static function marginOf(int|string $price, int|string $cost): ?string
    {
        if (Dec::cmp($price, 0) <= 0) return null;

        return Dec::fixed(Dec::mul(Dec::div(Dec::sub($price, $cost), $price), 100), 1);
    }

    /** price = cost / (1 − margin%) */
    public static function priceForMargin(int|string $cost, string $marginPct): string
    {
        $keep = Dec::sub(1, Dec::div($marginPct, 100));
        if (Dec::cmp($keep, 0) <= 0) throw new \InvalidArgumentException('Margin must be below 100%.');

        return Dec::div($cost, $keep);
    }
}
