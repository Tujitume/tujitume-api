<?php

namespace App\Modules\Commercial;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\DemoRequest;
use App\Modules\Commercial\Pricing\LeadService;
use App\Modules\Commercial\Console\CommercialStaff;
use App\Modules\Commercial\Console\CommercialTask;
use App\Modules\Commercial\Credits\AllotmentService;
use App\Modules\Commercial\Credits\ContinuationService;
use App\Modules\Commercial\Credits\CreditGate;
use App\Modules\Commercial\Credits\CreditLedger;
use App\Modules\Commercial\Credits\PausedWork;
use App\Modules\Commercial\Credits\ThresholdAlerts;
use App\Modules\Commercial\Http\Middleware\EnsureOrganizationMember;
use App\Modules\Commercial\Http\Middleware\EnsureStaffPermission;
use App\Modules\Commercial\Intake\RequestAccounts;
use App\Modules\Commercial\Metering\AiReviewMetering;
use App\Modules\Commercial\Metering\UsageMeter;
use App\Modules\Commercial\Models\Approval;
use App\Modules\Commercial\Money\Fx;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use App\Modules\Commercial\Pricing\NextStep;
use App\Modules\Commercial\Pricing\RateCards;
use App\Modules\Commercial\Support\Hooks;
use App\Modules\Commercial\Support\StaffAccess;
use App\Service\Misc\ErrorLogService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * The Commercial module (pricing, proposals, contracts, AI credits, metering, invoices). Everything is behind
 * config('commercial.enabled'): when off, every module route answers 404, every hook returns its neutral default and
 * every scheduled task exits at once, so the platform behaves exactly as before. Core code calls the module only through the container closures in Support\Hooks (approved seams).
 * To remove the module: delete app/Modules/Commercial, routes/api/pricing.php, config/commercial.php,
 * resources/views/commercial, the commercial migrations, and this provider's line in config/app.php.
 */
class CommercialServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([Fx::class, RateCards::class, CreditLedger::class, AllotmentService::class, ContinuationService::class, CreditGate::class,
            ThresholdAlerts::class, UsageMeter::class, AiReviewMetering::class, CommercialNotifier::class, PausedWork::class] as $class) {
            $this->app->singleton($class);
        }
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) $this->commands([CommercialTask::class, CommercialStaff::class]);

        /** @var Router $router */
        $router = $this->app['router'];
        $router->aliasMiddleware('commercial.staff', EnsureStaffPermission::class);
        $router->aliasMiddleware('commercial.org', EnsureOrganizationMember::class);
        $router->aliasMiddleware('commercial.enabled', \App\Modules\Commercial\Http\Middleware\EnsureCommercialEnabled::class);

        // Routes are registered once and answer 404 while config('commercial.enabled') is false; hooks and tasks check the
        // flag on every call, so the switch works at runtime and the platform is untouched while it is off.
        $this->loadRoutesFrom(base_path('routes/api/pricing.php'));
        $this->bindHooks();
        $this->callAfterResolving(Schedule::class, fn (Schedule $s) => $this->schedule($s));
    }

    private function bindHooks(): void
    {
        $safe = fn (callable $fn, $default = null) => function (...$args) use ($fn, $default) {
            if (! config('commercial.enabled')) return $default;
            try {
                return $fn(...$args);
            } catch (\Throwable $e) {
                ErrorLogService::report($e, ['area' => 'commercial.hook']);

                return $default;
            }
        };

        // S7: an active commercial contract counts as the organization's plan
        $this->app->instance(Hooks::CONTRACT_ACCESS, $safe(function (User $user): bool {
            $orgId = (int) $user->user_type_id === 4 ? (int) $user->organization_id : 0;

            return $orgId > 0 && \App\Modules\Commercial\Models\Contract::where('organization_id', $orgId)->where('status', 'active')->exists();
        }, false));

        // S2: AI review pre-flight (pause instead of fail) and per-run metering
        $this->app->instance(Hooks::AI_REVIEW_GATE, $safe(fn ($review) => app(AiReviewMetering::class)->gate($review)));
        $this->app->instance(Hooks::AI_REVIEW_METER, $safe(fn ($review, array $run) => app(AiReviewMetering::class)->meter($review, $run)));
        // S6: may a paused review resume?
        $this->app->instance(Hooks::AI_REVIEW_RESUME, $safe(fn ($review) => app(AiReviewMetering::class)->mayResume($review), false));
        // A round can be switched to AI review only while AI would run (credits, or no contract / enforcement off)
        $this->app->instance(Hooks::AI_CHOICE, $safe(fn (int $organizationId) => app(\App\Modules\Commercial\Credits\CreditGate::class)->aiChoiceBlocked($organizationId)));
        // S1: other router calls logged to ai_usage_logs
        $this->app->instance(Hooks::AI_LOG_METER, $safe(fn ($log) => app(AiReviewMetering::class)->aiLog($log)));
        // One AI action outside a review run (the AI document check): blocked like a review when credits or the contract say so
        $this->app->instance(Hooks::AI_ACTION_GATE, $safe(function (?int $organizationId, string $action): ?string {
            $decision = app(\App\Modules\Commercial\Credits\CreditGate::class)->authorize($organizationId, $action, 1);

            return $decision->allowed() ? null : ($decision->message() ?? 'AI actions are paused: credits exhausted.');
        }));
        // S5: import AI + Google Form guessing
        $this->app->instance(Hooks::AI_TASK_METER, $safe(fn (array $usage) => app(AiReviewMetering::class)->task($usage)));
        // S9: pilot / proposal requests from the website form become leads with an account of their own
        $this->app->instance(Hooks::REQUEST_GATE, $safe(fn (array $data, ?string $ip) => app(RequestAccounts::class)->gate($data, $ip)));
        $this->app->instance(Hooks::LEAD_FROM_DEMO, $safe(fn (DemoRequest $r) => app(RequestAccounts::class)->fromRequest($r)));
        $this->app->instance(Hooks::REQUEST_STATUS, $safe(fn (array $ids) => NextStep::ofRequests($ids), []));
        // From a demo: the team starts a proposal or pilot for its person (not wrapped in $safe: the admin must see a failure)
        $this->app->instance(Hooks::LEAD_FOR_DEMO, fn (DemoRequest $r, string $kind, ?int $adminId) => app(LeadService::class)->forDemo($r, $kind, $adminId));
        $this->app->instance(Hooks::LEADS_FOR_DEMO, $safe(fn (DemoRequest $r) => app(LeadService::class)->ofDemo($r), []));
        $this->app->instance(Hooks::TODO_COUNT, $safe(fn () => StaffAccess::single() ? NextStep::todoCount() : Approval::whereNull('decision')->count(), 0));
        $this->app->instance(Hooks::INVITATION_INFO, $safe(fn (OrganizationUserRole $m) => app(RequestAccounts::class)->invitationInfo($m)));
        $this->app->instance(Hooks::INVITATION_RESEND, $safe(fn (OrganizationUserRole $m) => app(RequestAccounts::class)->resend($m), false));
    }

    private function schedule(Schedule $s): void
    {
        $task = fn (string $name) => $s->command("commercial:task {$name}")->withoutOverlapping(30)->onOneServer();
        $task('release-reservations')->everyFiveMinutes();
        $task('metering-retry')->everyTenMinutes();
        $task('resume-paused')->everyTenMinutes();
        $task('expire-allotments')->hourly();
        $task('included-credits')->hourly();
        $task('invoices')->hourly();
        $task('expire-continuations')->hourly();
        $task('thresholds')->dailyAt('06:00');
        $task('discount-reminders')->dailyAt('07:00');
        $task('overdue')->dailyAt('01:00');
        $task('pilot-reviews')->dailyAt('07:30');
        $task('reconcile')->dailyAt('02:30');
        $task('expire-proposals')->dailyAt('00:30');
        $task('fx-refresh')->dailyAt('05:00');
        $task('period-close')->monthlyOn(1, '03:00');
        $task('clean-unclaimed')->dailyAt('02:00');
    }
}
