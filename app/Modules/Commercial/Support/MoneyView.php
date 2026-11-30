<?php

namespace App\Modules\Commercial\Support;

use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Fx;
use App\Modules\Commercial\Money\Money;

/** Customer-facing money shape: USD price + the KES amount below it (requirement 15). */
class MoneyView
{
    public static function of(?int $minor, ?string $rate, string $currency = 'USD'): ?array
    {
        if ($minor === null) return null;
        $m = Money::minor($minor, $currency);
        $out = ['amount_minor' => $m->minor, 'currency' => $m->currency, 'display' => $m->format()];
        if ($rate !== null && $currency === 'USD') {
            $kes = Fx::convert($m, $rate);
            $out['kes_minor'] = $kes->minor;
            $out['kes_display'] = $kes->format();
        } else {
            $out['kes_minor'] = null;
            $out['kes_display'] = null;
        }

        return $out;
    }

    /** Sub-cent unit prices (e.g. PAYG 1.125 per credit). */
    public static function unit(string $amount, ?string $rate, string $currency = 'USD'): array
    {
        $display = $currency.' '.Dec::group(self::atLeast2(Dec::trim(Dec::fixed($amount, 4))));
        $kes = $rate !== null ? 'KES '.Dec::group(Dec::fixed(Dec::mul($amount, $rate), 2)) : null;

        return ['amount' => Dec::fixed($amount, 4), 'currency' => $currency, 'display' => $display, 'kes_display' => $kes];
    }

    public static function fx(?string $rate, $asOf = null): ?array
    {
        if ($rate === null) return null;

        return ['base' => 'USD', 'quote' => 'KES', 'rate' => Dec::fixed($rate, 4), 'as_of' => $asOf ? \Carbon\Carbon::parse($asOf)->toDateString() : null];
    }

    public static function status(string $group, ?string $value): ?array
    {
        if ($value === null) return null;

        return ['value' => $value, 'label' => \Illuminate\Support\Str::headline($value), 'color' => config("commercial.status_colors.{$group}.{$value}", 'neutral')];
    }

    public static function option(?string $value, array $labels = []): ?array
    {
        if ($value === null) return null;

        return ['value' => $value, 'label' => $labels[$value] ?? \Illuminate\Support\Str::headline($value)];
    }

    public static function credits(mixed $v): string
    {
        return Dec::fixed(Dec::input($v), 4);
    }

    private static function atLeast2(string $v): string
    {
        if (! str_contains($v, '.')) return $v.'.00';
        [$i, $f] = explode('.', $v);

        return $i.'.'.str_pad($f, 2, '0');
    }
}
