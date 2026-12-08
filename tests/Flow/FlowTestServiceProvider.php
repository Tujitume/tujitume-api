<?php

namespace Tests\Flow;

use Illuminate\Support\ServiceProvider;
use Tests\Flow\Support\Sandbox;

/**
 * Dev/QA-only sandbox for the end-to-end program flow harness.
 *
 * Registered only when config('flow_test.enabled') is true (AppServiceProvider, one guarded line) or by the flow Pest
 * suites. It lives in tests/ (autoload-dev), so a production `composer install --no-dev` cannot even load it, and it
 * throws on boot for APP_ENV=production, an environment outside flow_test.allowed_envs, or a database outside
 * flow_test.allowed_databases.
 */
class FlowTestServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Sandbox::guard($this->app);
        Sandbox::applyConfig();
        Sandbox::bindFakes($this->app);
    }

    public function boot(): void
    {
        Sandbox::bootFakes($this->app);

        $this->loadRoutesFrom(__DIR__.'/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\FlowRunCommand::class,
                Console\FlowResetCommand::class,
                Console\FlowStatusCommand::class,
                Console\FlowVerifyCommand::class,
                Console\FlowClockCommand::class,
                Console\FlowTickCommand::class,
                Console\FlowSnapshotCommand::class,
                Console\FlowSimLiprCommand::class,
                Console\FlowMailCommand::class,
                Console\FlowFilesCommand::class,
                Console\FlowPlanCommand::class,
                Console\FlowFindingsCommand::class,
                Console\FlowChecklistCommand::class,
                Console\FlowCoverageCommand::class,
                Console\FlowPostmanCommand::class,
                Console\FlowSandboxCommand::class,
            ]);
        }
    }
}
