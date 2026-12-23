<?php

namespace App\Modules\Mentorship\Console;

use App\Models\Programs\ProgramMilestone;
use App\Modules\Access\Modules;
use App\Modules\Mentorship\Services\MentorshipNotices;
use App\Modules\Mentorship\Services\MentorshipService;
use App\Modules\Mentorship\Support\MentorshipModule;
use App\Service\Misc\ErrorLogService;
use Illuminate\Console\Command;

/**
 * Once a day, for active mentorship milestones of organizations with the module on:
 *   late      a milestone past its target date and not approved is late: the applicant and the program team are told
 *             once (late_notified_at is claimed first, so a second run or another server skips it);
 *   no hours  the coach of a current milestone has no Office Hours, so nobody can book: the coach is reminded (at
 *             most once a day, MentorshipNotices::remindCoachWithoutHours).
 * Nothing runs while the mentorship platform switch is off.
 */
class MentorshipDaily extends Command
{
    protected $signature = 'mentorship:daily';

    protected $description = 'Tell people about late mentorship milestones (once) and remind coaches without Office Hours.';

    public function handle(MentorshipService $service, MentorshipNotices $notices): int
    {
        if (! Modules::platformOn(MentorshipModule::KEY)) {
            return self::SUCCESS;
        }
        $late = 0;
        $reminded = 0;
        $today = now()->toDateString();

        ProgramMilestone::with('application.program')
            ->where('milestone_type', ProgramMilestone::TYPE_MENTORSHIP)
            ->where('status', '!=', 'completion_approved')
            ->whereHas('application', fn ($q) => $q->where('funding_setup_status', 'completed'))
            ->orderBy('id')
            ->chunkById(200, function ($milestones) use ($service, $notices, $today, &$late, &$reminded) {
                foreach ($milestones as $milestone) {
                    try {
                        if (! MentorshipModule::on($milestone) || ! $service->planActive($milestone)) {
                            continue;
                        }
                        $date = $milestone->estimated_completion_date ? substr((string) $milestone->estimated_completion_date, 0, 10) : null;
                        if ($date !== null && $date < $today && $milestone->late_notified_at === null) {
                            $claimed = ProgramMilestone::whereKey($milestone->id)->whereNull('late_notified_at')->update(['late_notified_at' => now()]);
                            if ($claimed) {
                                $notices->late($milestone);
                                $late++;
                            }
                        }
                        if ($service->isCurrent($milestone) && MentorshipModule::bookingOn(MentorshipModule::organizationOf($milestone))
                            && $notices->remindCoachWithoutHours($milestone)) {
                            $reminded++;
                        }
                    } catch (\Throwable $e) {
                        ErrorLogService::report($e, ['mentorship_daily' => $milestone->id]);
                    }
                }
            });

        $this->info("Late notices: {$late}. Office Hours reminders: {$reminded}.");

        return self::SUCCESS;
    }
}
