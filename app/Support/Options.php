<?php

namespace App\Support;


/**
 * The app's shared option lists (config/options.php), the one source for every dropdown (owner, 2026-12-07).
 *
 *   Options::lists()                 everything, for GET /api/v1/options
 *   Options::values('genders')       the stored values
 *   Options::rule('genders')         validation: a value or one of its older spellings (alias)
 *   Options::in('rubric_modes')      validation: exactly a stored value (codes)
 *   Options::normalize('genders', 'F')            'Female' (alias → value; unknown stays as given)
 *   Options::normalizeMany('impact_areas', [...]) the same for a list, without duplicates
 *   Options::label('genders', 'Female', 'sw')     'Mwanamke'
 */
class Options
{
    /** @return array<string, array<int, array{value:string, en:string, sw:string, aliases:array}>> */
    public static function lists(): array
    {
        return (array) config('options', []);
    }

    public static function list(string $key): array
    {
        $list = config("options.$key");
        if (! is_array($list)) throw new \InvalidArgumentException("Unknown option list: {$key}");

        return $list;
    }

    /** @return string[] */
    public static function values(string $key): array
    {
        return array_column(self::list($key), 'value');
    }

    /** Values and their aliases: what a request may send. */
    public static function accepted(string $key): array
    {
        return array_values(array_unique(array_merge(...array_map(
            fn ($o) => [$o['value'], ...($o['aliases'] ?? [])], self::list($key)))));
    }

    /**
     * Strict: exactly a stored value (codes such as round settings, where a loose match would save an unknown spelling).
     */
    public static function in(string $key): \Illuminate\Validation\Rules\In
    {
        return \Illuminate\Validation\Rule::in(self::values($key));
    }

    /** A value of the list, one of its older spellings, or either written with other case or spacing. */
    public static function rule(string $key): \Closure
    {
        self::list($key); // an unknown list is a programming error, raised at once

        return function (string $attribute, mixed $value, \Closure $fail) use ($key) {
            if (! is_scalar($value) || ! self::isKnown($key, $value)) $fail('The selected :attribute is invalid.');
        };
    }

    public static function normalize(string $key, mixed $value): mixed
    {
        if ($value === null || $value === '') return $value;
        $given = trim((string) $value);
        foreach (self::list($key) as $o) {
            if ($o['value'] === $given || in_array($given, $o['aliases'] ?? [], true)) return $o['value'];
        }
        // Case and spacing differences of a value or alias
        $loose = mb_strtolower(preg_replace('/[\s_\-]+/', ' ', $given));
        foreach (self::list($key) as $o) {
            foreach ([$o['value'], ...($o['aliases'] ?? [])] as $candidate) {
                if (mb_strtolower(preg_replace('/[\s_\-]+/', ' ', $candidate)) === $loose) return $o['value'];
            }
        }

        return $value;
    }

    public static function normalizeMany(string $key, mixed $values): mixed
    {
        if (! is_array($values)) return $values;

        return array_values(array_unique(array_map(fn ($v) => self::normalize($key, $v), $values)));
    }

    public static function isKnown(string $key, mixed $value): bool
    {
        return in_array(self::normalize($key, $value), self::values($key), true);
    }

    public static function label(string $key, mixed $value, string $locale = 'en'): ?string
    {
        $value = self::normalize($key, $value);
        foreach (self::list($key) as $o) {
            if ($o['value'] === $value) return $o[$locale] ?? $o['en'];
        }

        return $value === null ? null : (string) $value;
    }

    /** One fact (meta) of an option, e.g. Options::meta('payment_methods', 'mpesa', 'gateway_fee'); $default when absent. */
    public static function meta(string $key, mixed $value, string $field, mixed $default = null): mixed
    {
        $value = self::normalize($key, $value);
        foreach (self::list($key) as $o) {
            if ($o['value'] === $value) return $o['meta'][$field] ?? $default;
        }

        return $default;
    }

    /** What the app receives: [{value, label: {en, sw}, aliases, description?: {en, sw}, meta?}] per list. */
    public static function forClients(): array
    {
        return array_map(fn ($list) => array_map(fn ($o) => array_filter([
            'value' => $o['value'],
            'label' => ['en' => $o['en'], 'sw' => $o['sw']],
            'aliases' => array_values($o['aliases'] ?? []),
            'description' => $o['description'] ?? null,
            'meta' => $o['meta'] ?? null,
        ], fn ($v) => $v !== null), $list), self::lists());
    }
}
