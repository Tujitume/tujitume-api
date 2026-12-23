<?php

namespace App\Modules\Trainers\Console;

use App\Modules\Access\Modules;
use App\Modules\Trainers\Models\TrainerDeliverable;
use App\Modules\Trainers\Support\TrainerNotices;
use Illuminate\Console\Command;

/**
 * Reminds trainers of deliverables due soon (config trainers_module.reminder_days, default 2 days ahead), once per
 * deliverable (reminded_at). Safe to run again: a deliverable already reminded is skipped. Scheduled daily.
 */
class DeliverableReminders extends Command
{
    protected $signature = 'trainers:deliverable-reminders';

    protected $description = 'Remind trainers of deliverables due soon (once each)';

    public function handle(): int
    {
        if (! Modules::platformOn('trainers')) {
            $this->info('The trainers module is off.');

            return self::SUCCESS;
        }
        $until = now()->addDays(max(0, (int) config('trainers_module.reminder_days', 2)))->toDateString();
        $sent = 0;
        TrainerDeliverable::whereIn('status', ['pending', 'returned'])->whereNull('reminded_at')->whereNotNull('due_on')
            ->whereDate('due_on', '>=', now()->toDateString())->whereDate('due_on', '<=', $until)
            ->with('trainer.user')->orderBy('id')->chunkById(200, function ($deliverables) use (&$sent) {
                foreach ($deliverables as $deliverable) {
                    $trainer = $deliverable->trainer;
                    if (! $trainer || ! $trainer->user_id || ! Modules::on('trainers', (int) $trainer->organization_id)) {
                        continue;
                    }
                    // Mark first: a failed notice is never sent twice
                    if (TrainerDeliverable::whereKey($deliverable->id)->whereNull('reminded_at')->update(['reminded_at' => now()]) === 0) {
                        continue;
                    }
                    TrainerNotices::toTrainer($trainer, null, 'Reminder: '.$deliverable->title.' is due on '.$deliverable->due_on->format('d/m/Y'),
                        'Open your trainer page to submit it.', true);
                    $sent++;
                }
            });
        $this->info("Reminders sent: {$sent}");

        return self::SUCCESS;
    }
}
