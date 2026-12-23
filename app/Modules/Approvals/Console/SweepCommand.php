<?php

namespace App\Modules\Approvals\Console;

use App\Modules\Access\Modules;
use App\Modules\Approvals\Services\Engine;
use Illuminate\Console\Command;

/**
 * approvals:sweep (every 15 minutes, app/Console/Kernel.php): reminders, overdue notices, escalation, approvers who
 * lost their access, delegates, void on a material change, actions stuck in "running". Idempotent: each reminder,
 * overdue notice and escalation is stamped on its step, so running it twice does nothing twice.
 */
class SweepCommand extends Command
{
    protected $signature = 'approvals:sweep';

    protected $description = 'Approval requests: reminders, deadlines, escalation, delegates and voiding changed records';

    public function handle(Engine $engine): int
    {
        if (! Modules::platformOn('approvals')) {
            $this->info('The approvals module is off.');

            return self::SUCCESS;
        }
        $done = $engine->sweep();
        $this->info(collect($done)->map(fn ($n, $k) => "{$k}: {$n}")->implode(', '));

        return self::SUCCESS;
    }
}
