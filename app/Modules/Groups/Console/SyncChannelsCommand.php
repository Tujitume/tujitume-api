<?php

namespace App\Modules\Groups\Console;

use App\Modules\Access\Models\OrganizationFeature;
use App\Modules\Access\Modules;
use App\Modules\Groups\Services\ChannelSync;
use App\Modules\Groups\Services\GroupService;
use Illuminate\Console\Command;

/**
 * Program and cohort channels made right for every organization with group messaging on (or one): created where
 * missing, members added and removed to match cohort membership. Idempotent; the events keep them right in between.
 * Also gives every private group whose owners all lost access a new owner (see GroupService::ensureOwner).
 */
class SyncChannelsCommand extends Command
{
    protected $signature = 'groups:sync-channels {--organization= : One organization id}';

    protected $description = 'Create and fill the program and cohort channels from cohort membership.';

    public function handle(ChannelSync $sync, GroupService $groups): int
    {
        $ids = $this->option('organization')
            ? [(int) $this->option('organization')]
            : (config('program_modules.all_organizations')
                ? OrganizationFeature::where('feature', 'access')->pluck('organization_id')->all()
                : OrganizationFeature::where('feature', 'groups')->pluck('organization_id')->all());
        foreach (array_unique(array_map('intval', $ids)) as $organizationId) {
            $stats = $sync->sync($organizationId);
            if (array_sum($stats) > 0) {
                $this->line("Organization {$organizationId}: ".json_encode($stats));
            }
            if (Modules::on('groups', $organizationId) && ($moved = $groups->repairOwners($organizationId)) > 0) {
                $this->line("Organization {$organizationId}: {$moved} group(s) given a new owner");
            }
        }
        $this->info('Done.');

        return self::SUCCESS;
    }
}
