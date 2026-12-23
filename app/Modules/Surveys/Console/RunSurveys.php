<?php

namespace App\Modules\Surveys\Console;

use App\Modules\Surveys\Services\SurveyRunner;
use Illuminate\Console\Command;

/** Opens and closes surveys on time, asks newcomers, sends due reminders, logs anonymous counts. Safe to run again. */
class RunSurveys extends Command
{
    protected $signature = 'surveys:run';

    protected $description = 'Program surveys: open and close on schedule, refresh audiences, send due reminders.';

    public function handle(SurveyRunner $runner): int
    {
        $stats = $runner->run();
        $this->line(sprintf('opened %d, closed %d, asked %d, reminded %d, counts logged %d',
            $stats['opened'], $stats['closed'], $stats['added'], $stats['reminded'], $stats['logged']));

        return self::SUCCESS;
    }
}
