<?php

namespace App\Modules\Commercial\Money;

/**
 * A cost in integer micro-units of the base currency: 1,000,000 = 1.00. Used for provider, OCR and allocated costs,
 * which are often far below one cent per action. Immutable.
 */
final class Micros
{
    public const PER_UNIT = 1000000;

    public function __construct(public readonly int $value)
    {
    }

    public static function of(int $value): self { return new self($value); }
    public static function zero(): self { return new self(0); }

    /** "60.00" → 60,000,000 (half-up beyond 6 decimals). */
    public static function ofDecimal(int|string $amount): self
    {
        return new self(Dec::toInt(Dec::mul($amount, self::PER_UNIT)));
    }

    public function add(Micros $o): self { return new self($this->value + $o->value); }
    public function sub(Micros $o): self { return new self($this->value - $o->value); }

    public function multiply(int|string $factor): self
    {
        return new self(Dec::toInt(Dec::mul($this->value, $factor)));
    }

    /** Exact decimal amount in base currency units (6 places). */
    public function toDecimal(int $places = 6): string
    {
        return Dec::div($this->value, self::PER_UNIT, $places);
    }

    /** Convert to Money (minor units), half-up. Used only where a cost becomes a price/invoice line. */
    public function toMoney(string $currency = 'USD'): Money
    {
        $places = Money::DECIMALS[$currency] ?? 2;

        return Money::minor(Dec::toInt(Dec::div(Dec::mul($this->value, bcpow('10', (string) $places)), self::PER_UNIT)), $currency);
    }

    public static function fromMoney(Money $m): self
    {
        return new self(Dec::toInt(Dec::div(Dec::mul($m->minor, self::PER_UNIT), bcpow('10', (string) $m->decimals()))));
    }

    public function isZero(): bool { return $this->value === 0; }
}
