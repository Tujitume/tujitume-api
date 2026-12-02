<?php

namespace App\Modules\Commercial\Money;

use InvalidArgumentException;

/**
 * Decimal arithmetic on numeric strings with BCMath. Floats are rejected everywhere: pass strings or ints.
 * Rounding is half-up (half away from zero) and is applied only where a caller asks for it explicitly.
 */
final class Dec
{
    public const SCALE = 12;

    public static function of(int|string $v): string
    {
        if (is_int($v)) return (string) $v;
        $v = trim($v);
        if ($v === '' || ! preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)$/', $v)) {
            throw new InvalidArgumentException("Not a decimal number: '{$v}'");
        }
        if (str_starts_with($v, '+')) $v = substr($v, 1);
        if (str_starts_with($v, '.')) $v = '0'.$v;
        if (str_starts_with($v, '-.')) $v = '-0'.substr($v, 1);

        return $v;
    }

    /** Accepts anything a request or a DB driver hands over (int, numeric string, decimal column string) — never float. */
    public static function input(mixed $v): string
    {
        if ($v === null || $v === '') return '0';
        if (is_float($v)) throw new InvalidArgumentException('Floats are not allowed in money arithmetic.');
        if (is_bool($v)) return $v ? '1' : '0';

        return self::of(is_int($v) ? $v : (string) $v);
    }

    public static function add(int|string $a, int|string $b, int $scale = self::SCALE): string { return Bc::add(self::of($a), self::of($b), $scale); }
    public static function sub(int|string $a, int|string $b, int $scale = self::SCALE): string { return Bc::sub(self::of($a), self::of($b), $scale); }
    public static function mul(int|string $a, int|string $b, int $scale = self::SCALE): string { return Bc::mul(self::of($a), self::of($b), $scale); }

    public static function div(int|string $a, int|string $b, int $scale = self::SCALE): string
    {
        if (Bc::comp(self::of($b), '0', self::SCALE) === 0) throw new InvalidArgumentException('Division by zero.');

        return Bc::div(self::of($a), self::of($b), $scale);
    }

    public static function cmp(int|string $a, int|string $b): int { return Bc::comp(self::of($a), self::of($b), self::SCALE); }
    public static function isZero(int|string $a): bool { return self::cmp($a, 0) === 0; }
    public static function isNegative(int|string $a): bool { return self::cmp($a, 0) < 0; }
    public static function max(int|string $a, int|string $b): string { return self::cmp($a, $b) >= 0 ? self::of($a) : self::of($b); }
    public static function min(int|string $a, int|string $b): string { return self::cmp($a, $b) <= 0 ? self::of($a) : self::of($b); }

    /** Half-up (away from zero) rounding to $places decimals. */
    public static function round(int|string $v, int $places = 0): string
    {
        $v = self::of($v);
        $neg = str_starts_with($v, '-');
        $abs = $neg ? substr($v, 1) : $v;
        $half = '0.'.str_repeat('0', $places).'5';
        $rounded = Bc::add($abs, $half, $places);
        if ($neg && Bc::comp($rounded, '0', $places) !== 0) $rounded = '-'.$rounded;

        return $rounded;
    }

    /** Half-up to an integer. */
    public static function toInt(int|string $v): int
    {
        return (int) self::round($v, 0);
    }

    /** Ceiling to an integer (positive values; used for whole-shilling M-Pesa amounts). */
    public static function ceilInt(int|string $v): int
    {
        $v = self::of($v);
        $floor = Bc::add($v, '0', 0);
        if (self::cmp($v, $floor) > 0) $floor = Bc::add($floor, '1', 0);

        return (int) $floor;
    }

    /** Fixed $places, half-up. */
    public static function fixed(int|string $v, int $places): string
    {
        return self::round($v, $places);
    }

    /** Trailing zeros removed (display). */
    public static function trim(int|string $v): string
    {
        $v = self::of($v);
        if (! str_contains($v, '.')) return $v;
        $v = rtrim(rtrim($v, '0'), '.');

        return $v === '-0' ? '0' : $v;
    }

    /** Group thousands of a fixed decimal string, e.g. 1234567.50 → 1,234,567.50 (no float conversion). */
    public static function group(string $fixed): string
    {
        $neg = str_starts_with($fixed, '-');
        if ($neg) $fixed = substr($fixed, 1);
        [$int, $frac] = array_pad(explode('.', $fixed, 2), 2, null);
        $int = ltrim($int, '0') ?: '0';
        $grouped = strrev(implode(',', str_split(strrev($int), 3)));

        return ($neg ? '-' : '').$grouped.($frac !== null ? '.'.$frac : '');
    }
}
