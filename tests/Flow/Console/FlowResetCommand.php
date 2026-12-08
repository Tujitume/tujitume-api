<?php

namespace Tests\Flow\Console;

use Illuminate\Console\Command;
use Tests\Flow\Support\Sandbox;
use Tests\Flow\Support\SandboxState;

class FlowResetCommand extends Command
{
    protected $signature = 'flow:reset {--state-only : keep the database, clear refs, clock, mail and LIPR logs, files}';

    protected $description = 'Reset the flow sandbox: fresh sandbox database with reference data, no flow data, clock at D-8';

    public function handle(): int
    {
        if ($this->option('state-only')) {
            SandboxState::clearState();
            $this->info('Sandbox state cleared (database kept).');

            return self::SUCCESS;
        }
        $t = microtime(true);
        SandboxState::fresh($this->output);
        $this->info(sprintf('Sandbox database %s is fresh (%.1fs). Next: php artisan flow:run', Sandbox::databaseName(), microtime(true) - $t));

        return self::SUCCESS;
    }
}
