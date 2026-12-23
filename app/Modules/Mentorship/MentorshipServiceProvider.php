<?php

namespace App\Modules\Mentorship;

use App\Models\Programs\ProgramMilestone;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\RouteMap;
use App\Modules\Mentorship\Approvals\ChangeApproval;
use App\Modules\Mentorship\Approvals\CompletionApproval;
use App\Modules\Mentorship\Console\MentorshipDaily;
use App\Modules\Mentorship\Linkables\MentorshipMilestoneLinkable;
use App\Modules\Mentorship\Services\MentorshipNotices;
use App\Modules\Mentorship\Services\MentorshipService;
use App\Modules\Mentorship\Services\MentorshipTemplates;
use App\Modules\Mentorship\Support\MentorshipModule;
use App\Service\Misc\ErrorLogService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Mentorship milestones (program expansion, Phase 10C, guide sections 11 and 13; module key "mentorship"). Off by
 * default (MENTORSHIP_MODULE_ENABLED, config/program_modules.php): its routes answer 404, the milestone template routes
 * refuse milestone_type "mentorship" and answer exactly as before, the daily command does nothing.
 * Sessions are booked through the shared Meetings (10B, linkable "mentorship_milestone").
 * To remove it: delete app/Modules/Mentorship, routes/api/mentorship.php, resources/views/mentorship, the
 * 2026_12_23_92000x migrations (roll back first), this provider's line in config/app.php, its line in
 * app/Console/Kernel.php, its group in config/status.php and the mentorship branches in ProgramMilestoneController.
 */
class MentorshipServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(MentorshipNotices::class);
        $this->app->singleton(MentorshipService::class);
        $this->app->singleton(MentorshipTemplates::class);
    }

    public function boot(): void
    {
        RouteMap::extend(require __DIR__.'/route_permissions.php');
        AccessAudit::register([
            'mentorship_award_option_changed', 'mentorship_award_chosen', 'mentorship_completion_submitted', 'mentorship_completion_approved',
            'mentorship_completion_sent_back', 'mentorship_changed', 'mentorship_coach_order_created',
        ]);

        RateLimiter::for('mentorship-changes', fn (Request $request) => Limit::perMinute(30)->by('mentorship-changes:'.($request->user()?->id ?: $request->ip())));

        $this->loadRoutesFrom(base_path('routes/api/mentorship.php'));

        if ($this->app->runningInConsole()) {
            $this->commands([MentorshipDaily::class]);
        }

        if (class_exists(\App\Modules\Approvals\ApprovalGate::class)) {
            \App\Modules\Approvals\ApprovalGate::handler(CompletionApproval::PERMISSION, CompletionApproval::class);
            \App\Modules\Approvals\ApprovalGate::handler(ChangeApproval::PERMISSION, ChangeApproval::class);
        }

        if (class_exists(\App\Modules\Meetings\Support\Linkables::class)) {
            \App\Modules\Meetings\Support\Linkables::register(MentorshipMilestoneLinkable::TYPE, new MentorshipMilestoneLinkable());
        }

        // A mentorship milestone became the current one (the plan was activated, or the one before it finished)
        Event::listen('mentorship.milestone_opened', function (ProgramMilestone $milestone) {
            try {
                $this->app->make(MentorshipNotices::class)->opened($milestone->fresh() ?? $milestone);
            } catch (\Throwable $e) {
                ErrorLogService::report($e, ['mentorship_opened' => $milestone->id]);
            }
        });

        Event::listen(\Illuminate\Queue\Events\JobProcessing::class, fn () => MentorshipModule::forget());
    }
}
