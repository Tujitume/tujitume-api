<?php

namespace Tests\Flow\Support;

/**
 * File-backed state of the fake AI provider (storage/flow/fake-llm.json), shared by every fresh application, the queue
 * worker and the runner: one-time behaviours already used, armed failures, and a call log for assertions.
 */
final class FakeLlmState
{
    public static function path(): string
    {
        return rtrim((string) config('flow_test.paths.state'), '/\\').'/fake-llm.json';
    }

    public static function logPath(): string
    {
        return rtrim((string) config('flow_test.paths.state'), '/\\').'/fake-llm.jsonl';
    }

    public static function all(): array
    {
        $file = self::path();

        return is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::all()[$key] ?? $default;
    }

    public static function put(string $key, mixed $value): void
    {
        $state = self::all();
        $state[$key] = $value;
        @mkdir(dirname(self::path()), 0775, true);
        file_put_contents(self::path(), json_encode($state, JSON_PRETTY_PRINT), LOCK_EX);
    }

    /** Make the next AI call(s) for an application fail once: kind server_error | rate_limited | quota_exhausted | auth_error. */
    public static function armError(string $ref, string $kind = 'server_error', int $times = 1): void
    {
        $armed = self::get('errors', []);
        $armed[$ref] = ['kind' => $kind, 'remaining' => $times];
        self::put('errors', $armed);
    }

    /** Consume one armed error for this ref; returns its kind or null. */
    public static function takeError(string $ref): ?string
    {
        $armed = self::get('errors', []);
        if (empty($armed[$ref]) || $armed[$ref]['remaining'] < 1) {
            return null;
        }
        $armed[$ref]['remaining']--;
        self::put('errors', $armed);

        return $armed[$ref]['kind'];
    }

    /** True the first time it is asked for this key, false afterwards. */
    public static function once(string $key): bool
    {
        $done = self::get('once', []);
        if (! empty($done[$key])) {
            return false;
        }
        $done[$key] = true;
        self::put('once', $done);

        return true;
    }

    public static function log(array $entry): void
    {
        @mkdir(dirname(self::logPath()), 0775, true);
        file_put_contents(self::logPath(), json_encode($entry + ['at' => now()->toIso8601String()])."\n", FILE_APPEND | LOCK_EX);
    }

    public static function calls(): array
    {
        $file = self::logPath();
        if (! is_file($file)) {
            return [];
        }

        return array_values(array_filter(array_map(fn ($l) => json_decode($l, true), file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES))));
    }

    public static function clear(): void
    {
        @unlink(self::path());
        @unlink(self::logPath());
    }
}
