<?php

namespace Tests\Flow\Support;

/**
 * Values captured while the flow runs (ids, tokens, public ids, references), by name: "program.id",
 * "app.APP-001.id". Saved to tests/Fixtures/.generated/refs.json so later stages, snapshots, Postman and the browser
 * suites can use them. Auto-increment ids are never written into specs: steps always go through a ref.
 */
final class Refs
{
    private static ?array $refs = null;

    public static function path(): string
    {
        return (string) config('flow_test.paths.refs', base_path('tests/Fixtures/.generated/refs.json'));
    }

    public static function all(): array
    {
        if (self::$refs === null) {
            $file = self::path();
            self::$refs = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        }

        return self::$refs;
    }

    public static function has(string $key): bool
    {
        return array_key_exists($key, self::all());
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::all()[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        self::all();
        self::$refs[$key] = $value;
        self::save();
    }

    public static function forget(string $key): void
    {
        self::all();
        unset(self::$refs[$key]);
        self::save();
    }

    public static function replace(array $refs): void
    {
        self::$refs = $refs;
        self::save();
    }

    public static function reset(): void
    {
        self::$refs = [];
        self::save();
    }

    /** Re-read from disk (after a snapshot restore). */
    public static function reload(): void
    {
        self::$refs = null;
        self::all();
    }

    private static function save(): void
    {
        $dir = dirname(self::path());
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        ksort(self::$refs);
        file_put_contents(self::path(), json_encode(self::$refs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
