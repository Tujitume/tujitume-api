<?php

namespace App\Modules\Access;

use App\Modules\Access\Http\Middleware\AccessGate;
use App\Modules\Access\Http\Middleware\EnsureAccessEnabled;
use App\Modules\Access\Http\Middleware\EnsureModuleEnabled;
use App\Modules\Access\Services\AssignmentService;
use App\Modules\Access\Services\OffboardingService;
use App\Modules\Access\Services\OwnershipTransferService;
use App\Modules\Access\Services\RoleService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * The access engine (program expansion, Phase 1): roles, permissions with scopes, organization structure, team
 * lifecycle and its safeguards. Behind config('access.enabled') and a per-organization switch (Features): while off,
 * its routes answer 404, access.gate lets everything through and the old access code decides, exactly as before.
 * To remove it: delete app/Modules/Access, routes/api/access.php, config/access.php, config/access_routes.php, the
 * three 2026_12_22 migrations (roll back first), this provider's line in config/app.php and the seams listed in
 * docs/program-expansion/PHASE1_DESIGN.md section 5.
 */
class AccessServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([RoleService::class, AssignmentService::class, OffboardingService::class, OwnershipTransferService::class] as $class) {
            $this->app->singleton($class);
        }
    }

    public function boot(): void
    {
        /** @var Router $router */
        $router = $this->app['router'];
        $router->aliasMiddleware('access.gate', AccessGate::class);
        $router->aliasMiddleware('access.enabled', EnsureAccessEnabled::class);
        // The program expansion modules (Phases 2 to 9): program.module:{module}[,audience] (MODULE_CONVENTIONS.md)
        $router->aliasMiddleware('program.module', EnsureModuleEnabled::class);

        // Role and assignment changes: 30 a minute per person (PHASE1_DESIGN.md section 6)
        RateLimiter::for('access-changes', fn (Request $request) => Limit::perMinute((int) config('access.changes_per_minute', 30))
            ->by('access-changes:'.($request->user()?->id ?: $request->ip())));
        // Ownership transfer start and code entry (a password and a code are checked there): 5 every 10 minutes
        RateLimiter::for('access-transfer', fn (Request $request) => Limit::perMinutes(10, 5)
            ->by('access-transfer:'.($request->user()?->id ?: $request->ip())));

        $this->loadRoutesFrom(base_path('routes/api/access.php'));

        // A queue worker runs many jobs in one process: each job starts with fresh answers
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Queue\Events\JobProcessing::class, function () {
            AccessEngine::forgetMemo();
            Features::forget();
            Modules::forget();
        });
    }
}
