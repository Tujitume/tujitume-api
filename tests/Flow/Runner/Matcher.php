<?php

namespace Tests\Flow\Runner;

/**
 * Compares an actual value with an expectation from the spec. Returns null when it matches, else a short reason.
 *
 * Expectation forms:
 *   scalar                      loose equality (numbers by value: "90.00" == 90)
 *   {op: value, ...}            operators: eq ne gt gte lt lte in not_in contains not_contains starts_with ends_with
 *                               regex approx(+tol) exists type count min_count max_count empty not_empty
 *                               each (every element matches) some (one element matches) has_keys lacks_keys
 *   {key: expectation, ...}     subset of an object (other keys ignored)
 *   [a, b, c]                   a list with exactly these elements (in order)
 */
final class Matcher
{
    public const OPS = ['eq', 'ne', 'gt', 'gte', 'lt', 'lte', 'in', 'not_in', 'contains', 'not_contains', 'starts_with', 'ends_with',
        'regex', 'approx', 'tol', 'exists', 'type', 'count', 'min_count', 'max_count', 'empty', 'not_empty', 'each', 'some',
        'has_keys', 'lacks_keys', 'contains_ci'];

    public static function isOps(mixed $expected): bool
    {
        if (! is_array($expected) || $expected === [] || array_is_list($expected)) {
            return false;
        }
        foreach (array_keys($expected) as $k) {
            if (! in_array($k, self::OPS, true)) {
                return false;
            }
        }

        return true;
    }

    public static function check(mixed $actual, mixed $expected, bool $found = true): ?string
    {
        if (self::isOps($expected)) {
            return self::ops($actual, $expected, $found);
        }
        if (! $found) {
            return 'missing';
        }
        if (is_array($expected) && ! array_is_list($expected)) {
            if (! is_array($actual)) {
                return 'expected an object, got '.self::show($actual);
            }
            foreach ($expected as $key => $exp) {
                [$has, $value] = JsonPath::get($actual, (string) $key);
                if ($reason = self::check($value, $exp, $has)) {
                    return "{$key}: {$reason}";
                }
            }

            return null;
        }
        if (is_array($expected)) {
            if (! is_array($actual) || ! array_is_list($actual)) {
                return 'expected a list '.self::show($expected).', got '.self::show($actual);
            }
            if (count($actual) !== count($expected)) {
                return 'expected '.count($expected).' items '.self::show($expected).', got '.count($actual).' '.self::show($actual);
            }
            foreach ($expected as $i => $exp) {
                if ($reason = self::check($actual[$i], $exp)) {
                    return "[{$i}] {$reason}";
                }
            }

            return null;
        }

        return JsonPath::loose($actual, $expected) ? null : 'expected '.self::show($expected).', got '.self::show($actual);
    }

    private static function ops(mixed $actual, array $ops, bool $found): ?string
    {
        if (array_key_exists('exists', $ops)) {
            // exists: true = present AND not null (a DB column is always "present"; null means it was never set).
            // exists: false stays strict: the key must be absent (a key present with null still fails).
            $set = $ops['exists'] ? ($found && $actual !== null) : $found;
            if ((bool) $ops['exists'] !== $set) {
                return $ops['exists'] ? ($found ? 'null' : 'missing') : 'present but should be absent ('.self::show($actual).')';
            }
            if (! $found) {
                return null;
            }
        } elseif (! $found) {
            return 'missing';
        }
        foreach ($ops as $op => $value) {
            $fail = match ($op) {
                'exists', 'tol' => null,
                'eq' => JsonPath::loose($actual, $value) ? null : 'expected '.self::show($value),
                'ne' => JsonPath::loose($actual, $value) ? 'expected anything but '.self::show($value) : null,
                'gt' => is_numeric($actual) && $actual > $value ? null : "expected > {$value}",
                'gte' => is_numeric($actual) && $actual >= $value ? null : "expected >= {$value}",
                'lt' => is_numeric($actual) && $actual < $value ? null : "expected < {$value}",
                'lte' => is_numeric($actual) && $actual <= $value ? null : "expected <= {$value}",
                'approx' => is_numeric($actual) && abs((float) $actual - (float) $value) <= (float) ($ops['tol'] ?? 0.05) ? null : 'expected ≈ '.$value.' (±'.($ops['tol'] ?? 0.05).')',
                'in' => collect((array) $value)->contains(fn ($v) => JsonPath::loose($actual, $v)) ? null : 'expected one of '.self::show($value),
                'not_in' => collect((array) $value)->contains(fn ($v) => JsonPath::loose($actual, $v)) ? 'expected none of '.self::show($value) : null,
                'contains' => self::contains($actual, $value) ? null : 'expected to contain '.self::show($value),
                'contains_ci' => is_string($actual) && str_contains(mb_strtolower($actual), mb_strtolower((string) $value)) ? null : 'expected to contain (any case) '.self::show($value),
                'not_contains' => self::contains($actual, $value) ? 'expected NOT to contain '.self::show($value) : null,
                'starts_with' => is_string($actual) && str_starts_with($actual, (string) $value) ? null : 'expected to start with '.self::show($value),
                'ends_with' => is_string($actual) && str_ends_with($actual, (string) $value) ? null : 'expected to end with '.self::show($value),
                'regex' => is_scalar($actual) && preg_match($value, (string) $actual) ? null : 'expected to match '.$value,
                'type' => self::typeOf($actual) === $value ? null : "expected type {$value}, got ".self::typeOf($actual),
                'count' => is_countable($actual) && count($actual) === (int) $value ? null : "expected count {$value}, got ".(is_countable($actual) ? count($actual) : 'n/a'),
                'min_count' => is_countable($actual) && count($actual) >= (int) $value ? null : "expected at least {$value} items, got ".(is_countable($actual) ? count($actual) : 'n/a'),
                'max_count' => is_countable($actual) && count($actual) <= (int) $value ? null : "expected at most {$value} items, got ".(is_countable($actual) ? count($actual) : 'n/a'),
                'empty' => empty($actual) === (bool) $value ? null : ($value ? 'expected empty' : 'expected not empty'),
                'not_empty' => ! empty($actual) === (bool) $value ? null : 'expected not empty',
                'each' => self::each($actual, $value),
                'some' => is_array($actual) && collect($actual)->contains(fn ($item) => self::check($item, $value) === null) ? null : 'no element matches '.self::show($value),
                'has_keys' => is_array($actual) && collect((array) $value)->every(fn ($k) => JsonPath::get($actual, $k)[0]) ? null : 'expected keys '.self::show($value),
                'lacks_keys' => self::lacks($actual, (array) $value),
                default => "unknown operator {$op}",
            };
            if ($fail !== null) {
                return $fail.', got '.self::show($actual);
            }
        }

        return null;
    }

    private static function each(mixed $actual, mixed $expected): ?string
    {
        if (! is_array($actual)) {
            return 'expected a list';
        }
        foreach ($actual as $i => $item) {
            if ($reason = self::check($item, $expected)) {
                return "[{$i}] {$reason}";
            }
        }

        return null;
    }

    private static function lacks(mixed $actual, array $keys): ?string
    {
        $present = array_values(array_intersect(array_map('strtolower', $keys), JsonPath::keys($actual)));

        return $present ? 'must not contain keys '.implode(', ', $present) : null;
    }

    private static function contains(mixed $haystack, mixed $needle): bool
    {
        if (is_string($haystack)) {
            return str_contains($haystack, (string) $needle);
        }
        if (is_array($haystack)) {
            foreach ($haystack as $item) {
                if (JsonPath::loose($item, $needle) || (is_array($needle) && self::check($item, $needle) === null)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function typeOf(mixed $v): string
    {
        return match (true) {
            is_array($v) && array_is_list($v) => 'list',
            is_array($v) => 'object',
            is_int($v) => 'int',
            is_float($v) => 'float',
            is_bool($v) => 'bool',
            is_null($v) => 'null',
            is_string($v) => 'string',
            default => gettype($v),
        };
    }

    public static function show(mixed $v, int $max = 160): string
    {
        $s = is_string($v) ? '"'.$v.'"' : json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return mb_strlen((string) $s) > $max ? mb_substr((string) $s, 0, $max).'…' : (string) $s;
    }
}
