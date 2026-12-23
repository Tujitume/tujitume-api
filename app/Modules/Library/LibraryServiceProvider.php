<?php

namespace App\Modules\Library;

use App\Modules\Access\AccessAudit;
use App\Modules\Access\RouteMap;
use App\Modules\Library\Console\LibraryTickCommand;
use App\Modules\Library\Listeners\LibraryFileScanned;
use App\Modules\Library\Services\AnalyticsService;
use App\Modules\Library\Services\ChangeService;
use App\Modules\Library\Services\LibraryService;
use App\Modules\Library\Services\ReaderService;
use App\Modules\Library\Services\ShareService;
use App\Modules\Library\Support\Audiences;
use App\Modules\Library\Support\Publication;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Program Library (program expansion, Phase 6): folders, categories, items with versions, audiences computed at read
 * time, required reading and acknowledgements, analytics, approval before publication and secure files. Off unless
 * LIBRARY_MODULE_ENABLED and the organization's module switch (program.module:library): while off, its routes answer
 * 404 and nothing else changes. To remove it: delete app/Modules/Library, routes/api/library.php,
 * config/library_module.php, resources/views/library, app/Service/Pending/Scenarios/Library, the 2026_12_23_500001
 * migration (roll back first), this provider's line in config/app.php, its two schedule lines in app/Console/Kernel.php
 * and its two status lists in config/status.php. docs/program-expansion/PHASE6_DESIGN.md
 */
class LibraryServiceProvider extends ServiceProvider
{
    public const AUDIT_ACTIONS = [
        'library_item_created', 'library_item_updated', 'library_published', 'library_unpublished', 'library_archived',
        'library_item_deleted', 'library_version_added', 'library_shared', 'library_access_revoked', 'library_downloaded',
        'library_acknowledged', 'library_folder_created', 'library_folder_updated', 'library_folder_deleted',
        'library_category_created', 'library_category_updated', 'library_category_deleted', 'library_exported',
        'library_change_submitted', 'library_change_decided',
    ];

    public function register(): void
    {
        foreach ([LibraryService::class, ShareService::class, ReaderService::class, AnalyticsService::class, ChangeService::class] as $class) {
            $this->app->singleton($class);
        }
    }

    public function boot(): void
    {
        RouteMap::extend(require __DIR__.'/route_permissions.php');
        AccessAudit::register(self::AUDIT_ACTIONS);

        RateLimiter::for('library-changes', fn (Request $r) => Limit::perMinute((int) config('library_module.changes_per_minute', 30))
            ->by('library-changes:'.($r->user()?->id ?: $r->ip())));
        RateLimiter::for('library-downloads', fn (Request $r) => Limit::perMinute((int) config('library_module.downloads_per_minute', 60))
            ->by('library-downloads:'.($r->user()?->id ?: $r->ip())));

        $this->loadRoutesFrom(base_path('routes/api/library.php'));

        if (class_exists(\App\Modules\SecureFiles\Events\FileScanned::class)) {
            Event::listen(\App\Modules\SecureFiles\Events\FileScanned::class, LibraryFileScanned::class);
        }
        Publication::register();

        if ($this->app->runningInConsole()) {
            $this->commands([LibraryTickCommand::class]);
        }

        // A queue worker runs many jobs in one process: each job starts with fresh answers
        Event::listen(\Illuminate\Queue\Events\JobProcessing::class, fn () => Audiences::forget());
    }
}
