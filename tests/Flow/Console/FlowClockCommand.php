<?php

namespace Tests\Flow\Console;

use Illuminate\Console\Command;
use Tests\Flow\Support\FlowClock;

class FlowClockCommand extends Command
{
    protected $signature = 'flow:clock
        {action=show : show | set | advance | reset}
        {value? : for set: D+38, "D+38 10:00" or a date; for advance: +37d, +2h, +30m}
        {--frozen : keep the clock still (default for set/advance from the CLI: flowing, so the UI feels normal)}';

    protected $description = 'Read or move the sandbox clock (applies to the API, commands and workers)';

    public function handle(): int
    {
        $frozen = (bool) $this->option('frozen');
        switch ($this->argument('action')) {
            case 'set':
                $at = FlowClock::set((string) $this->argument('value'), $frozen);
                break;
            case 'advance':
                $at = FlowClock::advance((string) $this->argument('value'), $frozen);
                break;
            case 'reset':
                FlowClock::reset();
                $this->info('Clock reset: the sandbox uses real time.');

                return self::SUCCESS;
            default:
                $at = FlowClock::current();
        }
        if (! $at) {
            $this->line('Clock not set: real time. D0 = '.FlowClock::d0()->toDateTimeString());

            return self::SUCCESS;
        }
        $days = (int) floor(FlowClock::d0()->diffInDays($at, false));
        $this->info(sprintf('Flow time: %s (D%+d)%s', $at->toDateTimeString(), $days, ! empty(FlowClock::state()['frozen']) ? ' · frozen' : ' · flowing'));

        return self::SUCCESS;
    }
}
