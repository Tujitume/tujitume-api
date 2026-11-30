<?php

namespace App\Modules\Commercial\Money;

use JsonSerializable;

/** A credit quantity, decimal(18,4) as a BCMath string. 1 credit = policy.credit_value of prepaid-rate value. */
final class Credits implements JsonSerializable
{
    public const SCALE = 4;

    public readonly string $value;

    public function __construct(int|string $value)
    {
        $this->value = Dec::round(Dec::of($value), self::SCALE);
    }

    public static function of(mixed $value): self { return new self(Dec::input($value)); }
    public static function zero(): self { return new self('0'); }

    public function add(Credits $o): self { return new self(Dec::add($this->value, $o->value)); }
    public function sub(Credits $o): self { return new self(Dec::sub($this->value, $o->value)); }
    public function multiply(int|string $f): self { return new self(Dec::mul($this->value, $f)); }
    public function negate(): self { return new self(Dec::mul($this->value, '-1')); }
    public function cmp(Credits $o): int { return Dec::cmp($this->value, $o->value); }
    public function gt(Credits $o): bool { return $this->cmp($o) > 0; }
    public function gte(Credits $o): bool { return $this->cmp($o) >= 0; }
    public function lt(Credits $o): bool { return $this->cmp($o) < 0; }
    public function isZero(): bool { return Dec::isZero($this->value); }
    public function isPositive(): bool { return Dec::cmp($this->value, 0) > 0; }
    public function isNegative(): bool { return Dec::isNegative($this->value); }
    public function min(Credits $o): self { return $this->lte($o) ? $this : $o; }
    public function lte(Credits $o): bool { return $this->cmp($o) <= 0; }

    public function display(): string { return Dec::trim($this->value); }

    public function jsonSerialize(): string { return $this->value; }

    public function __toString(): string { return $this->value; }
}
