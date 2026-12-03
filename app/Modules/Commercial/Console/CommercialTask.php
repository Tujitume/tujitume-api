<?php

namespace App\Modules\Commercial\Console;

use App\Modules\Commercial\Billing\InvoiceBuilder;
use App\Modules\Commercial\Billing\PeriodCloser;
use App\Modules\Commercial\Credits\AllotmentService;
use App\Modules\Commercial\Credits\ContinuationService;
use App\Modules\Commercial\Credits\CreditLedger;
use App\Modules\Commercial\Credits\PausedWork;
use App\Modules\Commercial\Credits\ThresholdAlerts;
use App\Modules\Commercial\Intake\RequestAccounts;
use App\Modules\Commercial\Metering\UsageMeter;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\MeteringFailure;
use App\Modules\Commercial\Money\Fx;
use App\Modules\Commercial\Money\Money;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use App\Modules\Commercial\Pricing\ContractService;
use App\Modules\Commercial\Pricing\ProposalService;
use App\Modules\Commercial\Pricing\RenewalAdvisor;
use App\Modules\Commercial\Support\OrgAccess;
use Illuminate\Console\Command;

/** Scheduled commercial jobs (all idempotent). The provider registers the schedule; run one by name to test. */
class CommercialTask extends Command
{
    protected $signature = 'commercial:task {name : thresholds|expire-allotments|release-reservations|included-credits|discount-reminders|invoices|overdue|period-close|pilot-reviews|reconcile|metering-retry|expire-proposals|expire-continuations|fx-refresh|resume-paused|clean-unclaimed} {--period= : YYYY-MM for period-close (default: previous month)}';

    protected $description = 'Run one commercial module scheduled task.';

    public const TASKS = ['thresholds', 'expire-allotments', 'release-reservations', 'included-credits', 'discount-reminders', 'invoices', 'overdue', 'period-close',
        'pilot-reviews', 'reconcile', 'metering-retry', 'expire-proposals', 'expire-continuations', 'fx-refresh', 'resume-paused', 'clean-unclaimed'];

    public function handle(): int
    {
        $name = (string) $this->argument('name');
        if (! config('commercial.enabled')) {
            $this->line('commercial.enabled is off: nothing to do.');

            return self::SUCCESS;
        }
        if (! in_array($name, self::TASKS, true)) {
            $this->error("Unknown task {$name}");

            return self::INVALID;
        }
        $result = match ($name) {
            'thresholds' => Contract::where('status', 'active')->get()->mapWithKeys(fn ($c) => [$c->id => app(ThresholdAlerts::class)->check($c)])->filter()->all(),
            'expire-allotments' => app(AllotmentService::class)->expireDue(),
            'release-reservations' => app(AllotmentService::class)->releaseStale(),
            'included-credits' => app(ContractService::class)->allotDueIncluded(),
            'discount-reminders' => $this->discountReminders(),
            'invoices' => app(InvoiceBuilder::class)->runDue(),
            'overdue' => app(InvoiceBuilder::class)->markOverdue(),
            'period-close' => app(PeriodCloser::class)->close($this->option('period') ?: now()->subMonthNoOverflow()->format('Y-m')),
            'pilot-reviews' => app(RenewalAdvisor::class)->remindDue(),
            'reconcile' => $this->reconcile(),
            'metering-retry' => $this->meteringRetry(),
            'expire-proposals' => app(ProposalService::class)->expireOld(),
            'expire-continuations' => app(ContinuationService::class)->expireOld(),
            'fx-refresh' => app(Fx::class)->refresh()?->rate,
            'clean-unclaimed' => app(RequestAccounts::class)->cleanUnclaimed(),
            'resume-paused' => Contract::where('status', 'active')->whereNotNull('organization_id')->pluck('organization_id')->unique()
                ->mapWithKeys(fn ($org) => [$org => app(PausedWork::class)->resume((int) $org)])->filter()->all(),
        };
        $this->line($name.': '.json_encode($result));

        return self::SUCCESS;
    }

    /** 30 / 14 / 7 days before the pilot price ends (once each). Never extends anything. */
    private function discountReminders(): int
    {
        $n = 0;
        foreach (config('commercial.contracts.discount_reminder_days', [30, 14, 7]) as $days) {
            Contract::where('status', 'active')->whereNotNull('pilot_subscription_minor')->whereDate('discount_expiry_date', now()->addDays($days)->toDateString())
                ->each(function (Contract $c) use ($days, &$n) {
                    if (! ThresholdAlerts::once($c->id, 'discount', 'discount_'.$days)) return;
                    app(CommercialNotifier::class)->customer('commercial.pilot_discount_expiring', OrgAccess::accountAdmins((int) $c->organization_id), [
                        'expiry' => $c->discount_expiry_date->toDateString(), 'pilot' => Money::minor((int) $c->pilot_subscription_minor)->format().' per month',
                        'normal' => Money::minor((int) $c->subscription_minor)->format().' per month',
                    ]);
                    $n++;
                });
        }

        return $n;
    }

    private function reconcile(): array
    {
        $drift = app(CreditLedger::class)->reconcile();
        if ($drift) app(CommercialNotifier::class)->internal('commercial.reconciliation_drift', ['summary' => count($drift).' contract balance(s) differ from the ledger. Open metering health.']);

        return $drift;
    }

    private function meteringRetry(): array
    {
        $result = app(UsageMeter::class)->retryFailures();
        $stuck = MeteringFailure::whereNull('resolved_at')->where('attempts', '>=', (int) config('commercial.metering_retry.max_attempts', 5))->count();
        if ($stuck && ThresholdAlerts::once(0, now()->toDateString(), 'metering_health')) {
            app(CommercialNotifier::class)->internal('commercial.metering_health', ['summary' => "{$stuck} usage event(s) could not be recorded after retries."]);
        }

        return $result + ['stuck' => $stuck];
    }
}
