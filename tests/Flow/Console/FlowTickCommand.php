<?php

namespace Tests\Flow\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Tests\Flow\Support\FlowClock;

class FlowTickCommand extends Command
{
    protected $signature = 'flow:tick {--advance= : move the clock first, e.g. +1d} {--command=* : run only these scheduled commands instead of schedule:run}';

    protected $description = 'Advance the sandbox clock, run the scheduler (or given commands), then drain the queue';

    public function handle(): int
    {
        if ($by = $this->option('advance')) {
            $at = FlowClock::advance($by);
            $this->info('Flow time: '.$at->toDateTimeString());
        }
        $commands = $this->option('command') ?: ['schedule:run'];
        foreach ($commands as $command) {
            $this->line("> {$command}");
            Artisan::call($command, [], $this->output);
        }
        if (config('queue.default') !== 'sync') {
            $this->line('> queue:work --stop-when-empty');
            Artisan::call('queue:work', ['--stop-when-empty' => true, '--queue' => 'default,ai-review'], $this->output);
        }

        return self::SUCCESS;
    }
}
