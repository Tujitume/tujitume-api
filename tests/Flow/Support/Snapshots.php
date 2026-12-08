<?php

namespace Tests\Flow\Support;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Stage snapshots: the database (SQLite file copy or mysqldump), the sandbox "s3" files, refs, clock, sandbox config,
 * mail and LIPR logs. Restoring one puts QA (or a UI test) at the start of any stage in seconds.
 */
final class Snapshots
{
    public static function dir(?string $name = null): string
    {
        $base = rtrim((string) config('flow_test.paths.snapshots', storage_path('flow-snapshots')), '/\\');

        return $name === null ? $base : $base.'/'.preg_replace('/[^A-Za-z0-9_.-]/', '_', $name);
    }

    public static function list(): array
    {
        $out = [];
        foreach (glob(self::dir().'/*/meta.json') ?: [] as $meta) {
            $data = json_decode((string) file_get_contents($meta), true) ?: [];
            $out[] = ['name' => basename(dirname($meta))] + $data;
        }
        usort($out, fn ($a, $b) => strcmp($a['saved_at'] ?? '', $b['saved_at'] ?? ''));

        return $out;
    }

    public static function exists(string $name): bool
    {
        return is_file(self::dir($name).'/meta.json');
    }

    public static function save(string $name): array
    {
        $fs = new Filesystem();
        $dir = self::dir($name);
        $fs->deleteDirectory($dir);
        $fs->makeDirectory($dir, 0775, true);

        $conn = DB::connection();
        $driver = $conn->getDriverName();
        if ($driver === 'sqlite') {
            $file = $conn->getDatabaseName();
            if ($file === ':memory:') {
                throw new RuntimeException('Cannot snapshot an in-memory SQLite database; use database/flow.sqlite.');
            }
            DB::disconnect();
            copy($file, $dir.'/database.sqlite');
        } elseif ($driver === 'mysql') {
            self::mysqldump($dir.'/database.sql');
        } else {
            throw new RuntimeException("Snapshots support sqlite and mysql (got {$driver}).");
        }

        $files = (string) config('flow_test.paths.files');
        if (is_dir($files)) {
            $fs->copyDirectory($files, $dir.'/files');
        }
        $state = (string) config('flow_test.paths.state');
        $fs->makeDirectory($dir.'/state', 0775, true, true);
        foreach (['clock.json', 'config.json', 'mail.jsonl', 'lipr-requests.jsonl', 'lipr-outcomes.json', 'fake-llm.json'] as $f) {
            if (is_file("{$state}/{$f}")) {
                copy("{$state}/{$f}", "{$dir}/state/{$f}");
            }
        }
        if (is_dir("{$state}/cache")) {
            $fs->copyDirectory("{$state}/cache", "{$dir}/state/cache");
        }
        if (is_file(Refs::path())) {
            copy(Refs::path(), $dir.'/refs.json');
        }
        $meta = ['saved_at' => date('c'), 'driver' => $driver, 'flow_now' => FlowClock::current()?->toIso8601String(), 'refs' => count(Refs::all())];
        file_put_contents($dir.'/meta.json', json_encode($meta, JSON_PRETTY_PRINT));

        return $meta;
    }

    public static function restore(string $name): array
    {
        $dir = self::dir($name);
        if (! is_file($dir.'/meta.json')) {
            throw new RuntimeException("No snapshot '{$name}'. Saved: ".implode(', ', array_column(self::list(), 'name')).'. Run: php artisan flow:run --to='.$name.' --snapshot');
        }
        $fs = new Filesystem();
        $meta = json_decode((string) file_get_contents($dir.'/meta.json'), true) ?: [];
        $conn = DB::connection();
        $driver = $conn->getDriverName();
        if ($driver !== ($meta['driver'] ?? $driver)) {
            throw new RuntimeException("Snapshot {$name} was saved from {$meta['driver']}; the sandbox now uses {$driver}.");
        }
        if ($driver === 'sqlite') {
            $file = $conn->getDatabaseName();
            DB::disconnect();
            gc_collect_cycles();
            if (! @copy($dir.'/database.sqlite', $file)) {
                throw new RuntimeException("Could not overwrite {$file}: stop the sandbox web server (php artisan serve) and try again.");
            }
            @unlink($file.'-journal');
        } else {
            self::mysqlRestore($dir.'/database.sql');
        }
        DB::reconnect();

        $files = (string) config('flow_test.paths.files');
        $fs->deleteDirectory($files);
        if (is_dir($dir.'/files')) {
            $fs->copyDirectory($dir.'/files', $files);
        }
        $state = (string) config('flow_test.paths.state');
        foreach (['clock.json', 'config.json', 'mail.jsonl', 'lipr-requests.jsonl', 'lipr-outcomes.json', 'fake-llm.json'] as $f) {
            @unlink("{$state}/{$f}");
            if (is_file("{$dir}/state/{$f}")) {
                copy("{$dir}/state/{$f}", "{$state}/{$f}");
            }
        }
        if (is_file($dir.'/refs.json')) {
            copy($dir.'/refs.json', Refs::path());
        }
        Refs::reload();
        FlowClock::applyFromState();
        try {
            Cache::store('flow_limiter')->flush();
            // The sandbox cache comes back exactly as it was saved (batched AI notices, cooldowns), never the app's own
            $fs->deleteDirectory("{$state}/cache");
            if (is_dir("{$dir}/state/cache")) {
                $fs->copyDirectory("{$dir}/state/cache", "{$state}/cache");
            }
        } catch (\Throwable) {
        }

        return $meta;
    }

    private static function mysqlArgs(): array
    {
        $c = config('database.connections.'.config('database.default'));

        return ['--host='.$c['host'], '--port='.$c['port'], '--user='.$c['username'], $c['database'], 'pw' => (string) ($c['password'] ?? '')];
    }

    private static function mysqldump(string $to): void
    {
        $a = self::mysqlArgs();
        $pw = $a['pw'];
        unset($a['pw']);
        $process = new Process([config('flow_test.mysqldump', 'mysqldump'), ...array_slice($a, 0, 3), '--single-transaction', '--skip-lock-tables', '--routines', '--result-file='.$to, $a[0 + 3]], null, ['MYSQL_PWD' => $pw]);
        $process->setTimeout(120)->mustRun();
    }

    private static function mysqlRestore(string $from): void
    {
        $a = self::mysqlArgs();
        $pw = $a['pw'];
        unset($a['pw']);
        $process = new Process([config('flow_test.mysql', 'mysql'), ...array_slice($a, 0, 3), $a[3]], null, ['MYSQL_PWD' => $pw]);
        $process->setInput(fopen($from, 'rb'))->setTimeout(120)->mustRun();
    }
}
