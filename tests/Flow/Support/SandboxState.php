<?php

namespace Tests\Flow\Support;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Fresh sandbox: empty database with reference data only, no files, no refs, clock at D-8. */
final class SandboxState
{
    /** Reference data only. The other seeders (users, admins, organizations, listings) hold real people's details. */
    public const SEEDERS = [
        \Database\Seeders\CategorySeeder::class,
        \Database\Seeders\ServiceCategorySeeder::class,
        \Database\Seeders\ProgramIndustrySeeder::class,
        \Database\Seeders\ProgramMetadataSeeder::class,
        \Database\Seeders\RoleSeeder::class,
        \Database\Seeders\PlatformSettingSeeder::class,
        \Database\Seeders\UserTypeSeeder::class,
    ];

    public static function fresh($output = null): void
    {
        self::ensureSqliteFile();
        self::clearState();
        FlowClock::set(FlowClock::resolve('D-8'));

        Artisan::call('migrate:fresh', ['--force' => true], $output && method_exists($output, 'isVerbose') && $output->isVerbose() ? $output : null);
        foreach (self::SEEDERS as $seeder) {
            if (class_exists($seeder)) {
                Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]);
            }
        }
    }

    public static function clearState(): void
    {
        $fs = new Filesystem();
        Refs::reset();
        MailRecorder::clear();
        LiprStub::clear();
        SandboxConfig::clear();
        FakeLlmState::clear();
        $fs->deleteDirectory((string) config('flow_test.paths.files'));
        @unlink(rtrim((string) config('flow_test.paths.state'), '/\\').'/stray-http.jsonl');
        Sandbox::$strays = [];
        try {
            Cache::store('flow_limiter')->flush();
            Cache::store('flow_cache')->flush();
        } catch (\Throwable) {
        }
    }

    public static function ensureSqliteFile(): void
    {
        // From the config, not DB::connection(): connecting to a missing SQLite file already fails
        $name = (string) config('database.default');
        if (config("database.connections.{$name}.driver") !== 'sqlite') {
            return;
        }
        $file = (string) config("database.connections.{$name}.database");
        if ($file !== ':memory:' && ! is_file($file)) {
            @mkdir(dirname($file), 0775, true);
            touch($file);
        }
    }
}
