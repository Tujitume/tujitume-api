<?php

namespace App\Modules\Delegation\Console;

use App\Modules\Delegation\Services\DelegationService;
use Illuminate\Console\Command;

/**
 * Starts and ends temporary delegations by the clock, expires unanswered requests and ends delegations whose people
 * left (scheduled every five minutes; running it twice changes nothing more).
 */
class SweepDelegations extends Command
{
    protected $signature = 'delegation:sweep';

    protected $description = 'Start, end and expire delegations by their dates (idempotent)';

    public function handle(DelegationService $service): int
    {
        $done = $service->sweep();
        $this->info(sprintf('Delegations: %d started, %d ended, %d unanswered expired, %d ended because a member left.',
            $done['started'], $done['expired'], $done['unanswered'], $done['ended']));

        return self::SUCCESS;
    }
}
