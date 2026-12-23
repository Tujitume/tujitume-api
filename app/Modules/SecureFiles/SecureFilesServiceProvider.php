<?php

namespace App\Modules\SecureFiles;

use App\Modules\Access\AccessAudit;
use App\Modules\SecureFiles\Console\CheckCommand;
use App\Modules\SecureFiles\Console\RescanCommand;
use App\Modules\SecureFiles\Scanners\Scanner;
use App\Modules\SecureFiles\Scanners\ScannerFactory;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Secure files (program expansion, shared by Library and Group messaging): typed, quarantined, virus-scanned
 * uploads opened only through authorized controllers or short-lived signed links. Not a switchable module: with no
 * scanner configured (FILE_SCANNER=none, the default) uploads are refused (Q-17). To remove it: delete
 * app/Modules/SecureFiles, routes/api/secure_files.php, config/secure_files.php, the 2026_12_23_050001 migration
 * (roll back first) and this provider's line in config/app.php.
 */
class SecureFilesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Not a singleton: the config is read on every use, so tests (and a changed .env) switch it at once
        $this->app->bind(Scanner::class, fn () => ScannerFactory::make());
    }

    public function boot(): void
    {
        AccessAudit::register(['file_infected']);

        // Signed links: per address and file (video seeking makes many requests), and per address overall
        RateLimiter::for('secure-files', function (Request $request) {
            $perFile = max(1, (int) config('secure_files.downloads_per_minute', 120));

            return [
                Limit::perMinute($perFile)->by('secure-files:'.$request->ip().':'.(string) $request->route('file')),
                Limit::perMinute($perFile * 10)->by('secure-files-ip:'.$request->ip()),
            ];
        });

        $this->loadRoutesFrom(base_path('routes/api/secure_files.php'));

        if ($this->app->runningInConsole()) {
            $this->commands([RescanCommand::class, CheckCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('secure-files:rescan')->everyFifteenMinutes()->withoutOverlapping(30)->onOneServer();
        });
    }
}
