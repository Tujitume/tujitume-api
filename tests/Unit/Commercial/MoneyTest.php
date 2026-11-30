<?php

use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Money\Fx;
use App\Modules\Commercial\Money\Micros;
use App\Modules\Commercial\Money\Money;
use App\Modules\Commercial\Policy\Guardrails;

it('rounds half-up (away from zero) only when asked', function () {
    expect(Dec::round('2.345', 2))->toBe('2.35')
        ->and(Dec::round('2.344', 2))->toBe('2.34')
        ->and(Dec::round('-2.345', 2))->toBe('-2.35')
        ->and(Dec::round('0.5', 0))->toBe('1')
        ->and(Dec::toInt('112.5'))->toBe(113)
        ->and(Dec::ceilInt('516000.01'))->toBe(516001)
        ->and(Dec::ceilInt('516000'))->toBe(516000);
});

it('rejects floats everywhere', function () {
    expect(fn () => Dec::input(1.5))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Dec::of('abc'))->toThrow(InvalidArgumentException::class);
});

it('keeps money in integer minor units and formats without floats', function () {
    $m = Money::ofDecimal('1500.00');
    expect($m->minor)->toBe(150000)
        ->and($m->add(Money::ofDecimal('2500'))->minor)->toBe(400000)
        ->and($m->multiply('1.125')->minor)->toBe(168750)
        ->and(Money::minor(123456789)->format())->toBe('USD 1,234,567.89')
        ->and(Money::minor(-50)->format())->toBe('USD -0.50')
        ->and(fn () => $m->add(Money::zero('KES')))->toThrow(InvalidArgumentException::class);
});

it('keeps costs in micros and credits at 4 decimals', function () {
    $cost = Micros::ofDecimal('60')->add(Micros::ofDecimal('15'))->add(Micros::ofDecimal('10'))->add(Micros::ofDecimal('15'));
    expect($cost->value)->toBe(100000000)
        ->and($cost->toMoney()->minor)->toBe(10000)
        ->and(Micros::of(1)->toMoney()->minor)->toBe(0)
        ->and(Micros::of(5000)->toMoney()->minor)->toBe(1) // 0.005 → half-up 0.01
        ->and(Credits::of('200')->value)->toBe('200.0000')
        ->and(Credits::of('1.23456')->value)->toBe('1.2346')
        ->and(Credits::of('200')->display())->toBe('200');
});

it('converts USD to KES with a snapshotted rate string', function () {
    expect(Fx::convert(Money::ofDecimal('4000'), '129.00000000')->minor)->toBe(51600000)
        ->and(Fx::convert(Money::ofDecimal('1.00'), '129.555')->minor)->toBe(12956);
});

it('never confuses markup and margin for every factor in [1.75, 2.25]', function (string $factor, string $markup, string $margin) {
    expect(Guardrails::markupPct($factor))->toBe($markup)
        ->and(Guardrails::marginPct($factor))->toBe($margin);
})->with([
    ['1.75', '75.0', '42.9'],
    ['1.80', '80.0', '44.4'],
    ['1.875', '87.5', '46.7'],
    ['2.00', '100.0', '50.0'],
    ['2.10', '110.0', '52.4'],
    ['2.25', '125.0', '55.6'],
]);
