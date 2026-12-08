<?php

namespace Tests\Flow\Runner;

/**
 * Dot paths into decoded JSON:
 *   data.status.value            nested keys
 *   data.items.0.id              list index
 *   data.items[id=12].status     first element whose id equals 12 (loose)
 *   data.items.*.status          every element (returns a list)
 */
final class JsonPath
{
    /** @return array{0: bool, 1: mixed} [found, value] */
    public static function get(mixed $data, string $path): array
    {
        if ($path === '' || $path === '$') {
            return [true, $data];
        }
        $tokens = self::tokens($path);

        return self::walk($data, $tokens);
    }

    private static function tokens(string $path): array
    {
        $tokens = [];
        foreach (preg_split('/\.(?![^\[]*\])/', $path) as $part) {
            if (preg_match('/^([^\[]*)((?:\[[^\]]*\])+)$/', $part, $m)) {
                if ($m[1] !== '') {
                    $tokens[] = $m[1];
                }
                preg_match_all('/\[([^\]]*)\]/', $m[2], $all);
                foreach ($all[1] as $inner) {
                    $tokens[] = '['.$inner.']';
                }
            } else {
                $tokens[] = $part;
            }
        }

        return $tokens;
    }

    private static function walk(mixed $data, array $tokens): array
    {
        if ($tokens === []) {
            return [true, $data];
        }
        $token = array_shift($tokens);

        if ($token === '*' || $token === '[*]') {
            if (! is_array($data)) {
                return [false, null];
            }
            $out = [];
            foreach ($data as $item) {
                [$found, $value] = self::walk($item, $tokens);
                if ($found) {
                    $out[] = $value;
                }
            }

            return [true, $out];
        }

        if (preg_match('/^\[([^=\]]+)(=|!=)(.*)\]$/', $token, $m)) {
            if (! is_array($data)) {
                return [false, null];
            }
            foreach ($data as $item) {
                if (! is_array($item)) {
                    continue;
                }
                [$has, $v] = self::get($item, $m[1]);
                $equal = $has && self::loose($v, $m[3]);
                if (($m[2] === '=' && $equal) || ($m[2] === '!=' && $has && ! $equal)) {
                    return self::walk($item, $tokens);
                }
            }

            return [false, null];
        }

        if (preg_match('/^\[(\d+)\]$/', $token, $m)) {
            $token = $m[1];
        }

        if (is_array($data) && array_key_exists($token, $data)) {
            return self::walk($data[$token], $tokens);
        }
        if (is_array($data) && ctype_digit($token) && array_key_exists((int) $token, $data)) {
            return self::walk($data[(int) $token], $tokens);
        }

        return [false, null];
    }

    public static function loose(mixed $a, mixed $b): bool
    {
        if (is_numeric($a) && is_numeric($b)) {
            return abs((float) $a - (float) $b) < 1e-9;
        }
        if (is_bool($a) || is_bool($b)) {
            return (bool) $a === (bool) (is_string($b) ? in_array(strtolower($b), ['1', 'true', 'yes'], true) : $b)
                && (! is_string($a) || in_array(strtolower($a), ['1', 'true', 'yes', '0', 'false', 'no', ''], true));
        }
        if ($a === null || $b === null) {
            return $a === $b || ($a === null && $b === 'null') || ($b === null && $a === 'null');
        }
        if (is_array($a) || is_array($b)) {
            return is_array($a) && is_array($b) && json_encode($a) === json_encode($b);
        }

        return (string) $a === (string) $b;
    }

    /** All keys anywhere in the structure (lower-cased), for "never exposes" checks. */
    public static function keys(mixed $data): array
    {
        $keys = [];
        $walk = function ($node) use (&$walk, &$keys) {
            if (! is_array($node)) {
                return;
            }
            foreach ($node as $k => $v) {
                if (is_string($k)) {
                    $keys[strtolower($k)] = true;
                }
                $walk($v);
            }
        };
        $walk($data);

        return array_keys($keys);
    }
}
