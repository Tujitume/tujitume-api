<?php

namespace App\Modules\Commercial\Money;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The exact-decimal operations the money classes need. Uses the bcmath extension when the server has it, else brick/math
 * (installed with Laravel), with the same results: values are truncated to $scale and padded with zeros. Never floats.
 */
final class Bc
{
    public static function add(string $a, string $b, int $scale): string
    {
        return self::native() ? \bcadd($a, $b, $scale) : self::cut(BigDecimal::of($a)->plus($b), $scale);
    }

    public static function sub(string $a, string $b, int $scale): string
    {
        return self::native() ? \bcsub($a, $b, $scale) : self::cut(BigDecimal::of($a)->minus($b), $scale);
    }

    public static function mul(string $a, string $b, int $scale): string
    {
        return self::native() ? \bcmul($a, $b, $scale) : self::cut(BigDecimal::of($a)->multipliedBy($b), $scale);
    }

    public static function div(string $a, string $b, int $scale): string
    {
        return self::native() ? \bcdiv($a, $b, $scale) : (string) BigDecimal::of($a)->dividedBy($b, $scale, RoundingMode::DOWN);
    }

    public static function comp(string $a, string $b, int $scale): int
    {
        if (self::native()) return \bccomp($a, $b, $scale);

        return BigDecimal::of(self::cut(BigDecimal::of($a), $scale))->compareTo(self::cut(BigDecimal::of($b), $scale));
    }

    /** 10 to the power of a small non-negative integer. */
    public static function pow10(int $exponent): string
    {
        return '1'.str_repeat('0', $exponent);
    }

    private static function cut(BigDecimal $v, int $scale): string
    {
        return (string) $v->toScale($scale, RoundingMode::DOWN);
    }

    private static function native(): bool
    {
        return function_exists('bcadd');
    }
}
