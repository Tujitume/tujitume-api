<?php

namespace App\Modules\Approvals\Support;

/** A stable fingerprint of a subject's material fields (key order and number formats do not matter) */
final class Snapshot
{
    public static function hash(array $snapshot): string
    {
        return hash('sha256', (string) json_encode(self::sorted($snapshot)));
    }

    private static function sorted($value)
    {
        if (is_array($value)) {
            ksort($value);

            return array_map([self::class, 'sorted'], $value);
        }
        if (is_float($value) || is_int($value) || (is_string($value) && is_numeric($value))) {
            return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
        }

        return $value;
    }
}
