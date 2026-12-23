<?php

namespace App\Modules\Approvals\Support;

/**
 * Simple rules on a request's context ("amount gt 500000", "currency eq KES") that decide whether a step applies.
 * Numbers compare as numbers, text without case. A field the context does not have counts as met: a step guarding
 * money never drops out because a caller forgot a value (fail closed).
 */
final class Conditions
{
    public const OPERATORS = ['eq', 'ne', 'gt', 'gte', 'lt', 'lte', 'in', 'not_in'];

    public const FIELD_PATTERN = '/^[a-z][a-z0-9_]{0,39}(\.[a-z0-9_]{1,40}){0,2}$/';

    /** @param list<array{field:string, operator:string, value:mixed}> $conditions */
    public static function hold(array $conditions, string $match, array $context): bool
    {
        if ($conditions === []) {
            return true;
        }
        $results = array_map(fn (array $c) => self::one($c, $context), $conditions);

        return $match === 'any' ? in_array(true, $results, true) : ! in_array(false, $results, true);
    }

    public static function one(array $condition, array $context): bool
    {
        $field = (string) ($condition['field'] ?? '');
        $operator = (string) ($condition['operator'] ?? 'eq');
        $expected = $condition['value'] ?? null;
        if (! array_key_exists($field, $context) && data_get($context, $field) === null) {
            return true; // unknown in this request: the step applies
        }
        $actual = data_get($context, $field);

        switch ($operator) {
            case 'eq': return self::equal($actual, $expected);
            case 'ne': return ! self::equal($actual, $expected);
            case 'gt': return self::compare($actual, $expected) > 0;
            case 'gte': return self::compare($actual, $expected) >= 0;
            case 'lt': return self::compare($actual, $expected) < 0;
            case 'lte': return self::compare($actual, $expected) <= 0;
            case 'in': return self::inList($actual, $expected);
            case 'not_in': return ! self::inList($actual, $expected);
        }

        return true;
    }

    private static function equal($a, $b): bool
    {
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }
        if (is_bool($a) || is_bool($b)) {
            return (bool) $a === (bool) $b;
        }

        return strtolower(trim((string) $a)) === strtolower(trim((string) $b));
    }

    private static function compare($a, $b): int
    {
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a <=> (float) $b;
        }

        return strcmp(strtolower((string) $a), strtolower((string) $b));
    }

    private static function inList($a, $list): bool
    {
        foreach ((array) $list as $item) {
            if (self::equal($a, $item)) {
                return true;
            }
        }

        return false;
    }
}
