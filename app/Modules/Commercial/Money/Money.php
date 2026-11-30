<?php

namespace App\Modules\Commercial\Money;

use InvalidArgumentException;
use JsonSerializable;

/** An amount in integer minor units of one ISO currency (USD and KES: 2 decimals). Immutable. */
final class Money implements JsonSerializable
{
    public const DECIMALS = ['USD' => 2, 'KES' => 2, 'EUR' => 2, 'GBP' => 2];

    private function __construct(public readonly int $minor, public readonly string $currency)
    {
    }

    public static function minor(int $minor, string $currency = 'USD'): self
    {
        $currency = strtoupper($currency);
        if (! isset(self::DECIMALS[$currency])) throw new InvalidArgumentException("Unsupported currency {$currency}");

        return new self($minor, $currency);
    }

    public static function zero(string $currency = 'USD'): self { return self::minor(0, $currency); }

    /** "1500.00" → 150000 (half-up beyond the currency's decimals). */
    public static function ofDecimal(int|string $amount, string $currency = 'USD'): self
    {
        $places = self::DECIMALS[strtoupper($currency)] ?? 2;

        return self::minor(Dec::toInt(Dec::mul($amount, bcpow('10', (string) $places))), $currency);
    }

    public function decimals(): int { return self::DECIMALS[$this->currency]; }

    public function toDecimal(): string
    {
        return Dec::div($this->minor, bcpow('10', (string) $this->decimals()), $this->decimals());
    }

    public function add(Money $o): self { $this->same($o); return new self($this->minor + $o->minor, $this->currency); }
    public function sub(Money $o): self { $this->same($o); return new self($this->minor - $o->minor, $this->currency); }

    /** Multiply by a decimal factor, half-up to minor units. */
    public function multiply(int|string $factor): self
    {
        return new self(Dec::toInt(Dec::mul($this->minor, $factor)), $this->currency);
    }

    public function isZero(): bool { return $this->minor === 0; }
    public function isNegative(): bool { return $this->minor < 0; }
    public function gt(Money $o): bool { $this->same($o); return $this->minor > $o->minor; }
    public function gte(Money $o): bool { $this->same($o); return $this->minor >= $o->minor; }
    public function lt(Money $o): bool { $this->same($o); return $this->minor < $o->minor; }

    /** Round to a multiple of $increment minor units (half-up), e.g. increment 100 → whole dollars. */
    public function roundTo(int $increment): self
    {
        if ($increment <= 1) return $this;

        return new self(Dec::toInt(Dec::div($this->minor, $increment)) * $increment, $this->currency);
    }

    /** Round UP to a multiple of $increment (used for recommendation floors so they are never below cost). */
    public function ceilTo(int $increment): self
    {
        if ($increment <= 1) return $this;

        return new self(Dec::ceilInt(Dec::div($this->minor, $increment)) * $increment, $this->currency);
    }

    public function format(): string
    {
        return $this->currency.' '.Dec::group($this->toDecimal());
    }

    public function jsonSerialize(): array
    {
        return ['amount_minor' => $this->minor, 'currency' => $this->currency, 'display' => $this->format()];
    }

    private function same(Money $o): void
    {
        if ($o->currency !== $this->currency) throw new InvalidArgumentException("Currency mismatch {$this->currency} vs {$o->currency}");
    }
}
