<?php

namespace App\Modules\Trainers;

use App\Modules\Access\AccessAudit;
use App\Modules\Access\RouteMap;
use App\Modules\Trainers\Console\DeliverableReminders;
use App\Modules\Trainers\Services\TrainerPerformance;
use App\Modules\Trainers\Services\TrainerService;
use App\Modules\Trainers\Services\TrainerWorkService;
use App\Modules\Trainers\Support\TrainerFiles;
use App\Modules\Trainers\Support\TrainerSessions;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Trainers and facilitators (program expansion, Phase 5): internal trainers (team members) and external trainers
 * (service provider accounts), their profiles, assignments, availability, materials, deliverables, contracts, ratings
 * and performance. Behind the `trainers` module switch (config/program_modules.php): while off, its routes answer 404
 * and nothing else changes. To remove it: delete app/Modules/Trainers, routes/api/trainers.php,
 * config/trainers_module.php, resources/views/trainers, the 2026_12_23_4000xx migration (roll back first), this
 * provider's line in config/app.php and the schedule line in app/Console/Kernel.php.
 */
class TrainersServiceProvider extends ServiceProvider
{
    public const AUDIT_ACTIONS = [
        'trainer_added', 'trainer_invited', 'trainer_invite_accepted', 'trainer_invite_declined', 'trainer_updated', 'trainer_removed',
        'trainer_assigned', 'trainer_unassigned', 'trainer_availability_updated', 'trainer_material_added', 'trainer_material_removed',
        'trainer_deliverable_created', 'trainer_deliverable_updated', 'trainer_deliverable_submitted', 'trainer_deliverable_accepted',
        'trainer_deliverable_returned', 'trainer_deliverable_deleted', 'trainer_contract_created', 'trainer_contract_updated',
        'trainer_contract_deleted', 'trainer_rated', 'trainers_exported',
    ];

    public function register(): void
    {
        foreach ([TrainerSessions::class, TrainerFiles::class, TrainerService::class, TrainerWorkService::class, TrainerPerformance::class] as $class) {
            $this->app->singleton($class);
        }
    }

    public function boot(): void
    {
        RouteMap::extend(require __DIR__.'/route_permissions.php');
        AccessAudit::register(self::AUDIT_ACTIONS);
        RateLimiter::for('trainers-changes', fn (Request $request) => Limit::perMinute((int) config('trainers_module.changes_per_minute', 30))
            ->by('trainers-changes:'.($request->user()?->id ?: $request->ip())));
        $this->loadRoutesFrom(base_path('routes/api/trainers.php'));

        if ($this->app->runningInConsole()) {
            $this->commands([DeliverableReminders::class]);
        }
    }
}
