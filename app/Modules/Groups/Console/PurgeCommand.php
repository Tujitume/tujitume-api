<?php

namespace App\Modules\Groups\Console;

use App\Modules\Groups\Services\RetentionPurge;
use Illuminate\Console\Command;

/** The group retention policy (Q-06), daily. Idempotent. */
class PurgeCommand extends Command
{
    protected $signature = 'groups:purge';

    protected $description = 'Delete group messages and files past their organization\'s retention period, wipe removed messages and purge deleted groups.';

    public function handle(RetentionPurge $purge): int
    {
        $totals = $purge->run();
        $this->info(sprintf('Messages deleted: %d, files deleted: %d, removed bodies wiped: %d, groups purged: %d',
            $totals['messages'], $totals['attachments'], $totals['bodies_wiped'], $totals['groups']));

        return self::SUCCESS;
    }
}
