<?php

namespace Tests\Flow\Console;

use Illuminate\Console\Command;
use Tests\Flow\Support\IntegrityChecks;

class FlowVerifyCommand extends Command
{
    protected $signature = 'flow:verify';

    protected $description = 'Check the sandbox invariants: money adds up, nothing left the machine, flow data is namespaced, no orphans';

    public function handle(): int
    {
        $checks = IntegrityChecks::run();
        $this->table(['Check', 'Result', 'Detail'], array_map(fn ($c) => [
            $c['name'], $c['ok'] === null ? 'skipped' : ($c['ok'] ? '<info>OK</info>' : '<fg=red>FAIL</>'), mb_strimwidth($c['detail'], 0, 160, '…'),
        ], $checks));
        $failed = array_filter($checks, fn ($c) => $c['ok'] === false);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
