<?php

namespace Tests\Flow\Support;

/**
 * Config values a flow step sets at run time (e.g. commercial.single_admin=false for the four-eyes steps). Stored in
 * storage/flow/config.json and applied by the sandbox provider in every new application (each request, command and
 * worker), so the whole sandbox sees the same settings.
 */
final class SandboxConfig
{
    public static function path(): string
    {
        return rtrim((string) config('flow_test.paths.state', storage_path('flow')), '/\\').'/config.json';
    }

    public static function all(): array
    {
        $file = self::path();

        return is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    }

    public static function merge(array $values): void
    {
        $all = array_merge(self::all(), $values);
        file_put_contents(self::path(), json_encode($all, JSON_PRETTY_PRINT));
        config($values);
    }

    public static function apply(): void
    {
        if ($all = self::all()) {
            config($all);
        }
    }

    public static function clear(): void
    {
        @unlink(self::path());
    }
}
