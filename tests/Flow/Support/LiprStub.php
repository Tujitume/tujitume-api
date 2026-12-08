<?php

namespace Tests\Flow\Support;

use RuntimeException;

/**
 * Starts / finds the LIPR stub server (tests/Flow/Support/lipr-stub-server.php) and reads its request log.
 */
final class LiprStub
{
    /** @var resource|null */
    private static $process = null;

    private static bool $shutdownRegistered = false;

    public static function logPath(): string
    {
        return rtrim((string) config('flow_test.paths.state', storage_path('flow')), '/\\').'/lipr-requests.jsonl';
    }

    public static function outcomesPath(): string
    {
        return rtrim((string) config('flow_test.paths.state', storage_path('flow')), '/\\').'/lipr-outcomes.json';
    }

    public static function url(string $path = ''): string
    {
        return 'http://'.config('flow_test.lipr_stub.host').':'.config('flow_test.lipr_stub.port').$path;
    }

    public static function healthy(): bool
    {
        $ch = curl_init(self::url('/__stub/health'));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2, CURLOPT_CONNECTTIMEOUT => 1]);
        $out = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200 || ! is_string($out)) {
            return false;
        }
        $data = json_decode($out, true);
        if (! is_array($data) || ! ($data['ok'] ?? false)) {
            return false;
        }
        // A stub started for another storage folder (another checkout) must not be reused
        $want = str_replace('\\', '/', self::logPath());
        $got = str_replace('\\', '/', (string) ($data['log'] ?? ''));

        return strcasecmp($want, $got) === 0 || (realpath($got) !== false && realpath($got) === realpath($want));
    }

    /** Make sure a stub is listening; start one in the background (killed when this process ends) if not. */
    public static function ensureRunning(): void
    {
        if (self::healthy()) {
            return;
        }
        $dir = dirname(self::logPath());
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (! is_file(self::logPath())) {
            touch(self::logPath());
        }
        $script = realpath(__DIR__.'/lipr-stub-server.php');
        $address = config('flow_test.lipr_stub.host').':'.config('flow_test.lipr_stub.port');
        $env = array_merge(getenv(), ['FLOW_LIPR_LOG' => self::logPath()]);
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        self::$process = proc_open([PHP_BINARY, '-S', $address, $script], [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, base_path(), $env);
        if (! is_resource(self::$process)) {
            throw new RuntimeException("Could not start the LIPR stub on {$address}");
        }
        if (! self::$shutdownRegistered) {
            register_shutdown_function([self::class, 'stop']);
            self::$shutdownRegistered = true;
        }
        $deadline = microtime(true) + 8;
        while (microtime(true) < $deadline) {
            if (self::healthy()) {
                return;
            }
            usleep(100000);
        }
        throw new RuntimeException("The LIPR stub did not start on {$address} (is the port taken? set FLOW_LIPR_STUB_PORT)");
    }

    public static function stop(): void
    {
        if (is_resource(self::$process)) {
            @proc_terminate(self::$process);
            @proc_close(self::$process);
        }
        self::$process = null;
    }

    /** @return array<int, array> every request the stub received, oldest first */
    public static function requests(): array
    {
        $file = self::logPath();
        if (! is_file($file)) {
            return [];
        }
        // On Windows a read fails while the stub holds its write lock (LOCK_EX is mandatory there): try again shortly
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        for ($try = 0; $lines === false && $try < 5; $try++) {
            usleep(50000);
            $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        }

        return array_values(array_filter(array_map(fn ($l) => json_decode($l, true), $lines ?: [])));
    }

    public static function count(): int
    {
        return count(self::requests());
    }

    public static function find(string $reference): ?array
    {
        foreach (array_reverse(self::requests()) as $r) {
            if ($r['reference'] === $reference || ($r['request_id'] ?? null) === $reference) {
                return $r;
            }
        }

        return null;
    }

    public static function outcomes(): array
    {
        $file = self::outcomesPath();

        return is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    }

    public static function recordOutcome(string $reference, string $outcome): void
    {
        $all = self::outcomes();
        $all[$reference] = $outcome;
        file_put_contents(self::outcomesPath(), json_encode($all, JSON_PRETTY_PRINT));
    }

    public static function clear(): void
    {
        @file_put_contents(self::logPath(), '');
        @unlink(self::outcomesPath());
    }
}
