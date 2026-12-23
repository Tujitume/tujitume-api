<?php

namespace App\Modules\Governance\Console;

use App\Modules\Governance\Services\RetentionService;
use Illuminate\Console\Command;

/** Deletes audit entries older than each organization's retention (governance module on; once a day each, idempotent). */
class PurgeAuditLog extends Command
{
    protected $signature = 'governance:purge-audit';

    protected $description = 'Delete audit entries older than the organization\'s retention setting (once a day per organization)';

    public function handle(RetentionService $retention): int
    {
        $done = $retention->purgeAll();
        $this->info(sprintf('Audit retention: %d organizations purged, %d entries deleted, %d already done today.', $done['organizations'], $done['deleted'], $done['skipped']));

        return self::SUCCESS;
    }
}
