<?php

namespace Tests\Flow\Console;

use Illuminate\Console\Command;
use Tests\Flow\Support\Snapshots;

class FlowSnapshotCommand extends Command
{
    protected $signature = 'flow:snapshot {action=list : save | restore | list} {name? : stage id, e.g. S5}';

    protected $description = 'Save or restore a stage snapshot (database, files, refs, clock) of the flow sandbox';

    public function handle(): int
    {
        $name = (string) $this->argument('name');
        $t = microtime(true);
        switch ($this->argument('action')) {
            case 'save':
                Snapshots::save($name);
                $this->info(sprintf('Snapshot %s saved (%.1fs)', $name, microtime(true) - $t));
                break;
            case 'restore':
                $meta = Snapshots::restore($name);
                $this->info(sprintf('Snapshot %s restored (%.1fs). Flow time: %s', $name, microtime(true) - $t, $meta['flow_now'] ?? '-'));
                break;
            default:
                $this->table(['Name', 'Saved', 'Flow time', 'Refs'], array_map(fn ($s) => [$s['name'], $s['saved_at'] ?? '', $s['flow_now'] ?? '', $s['refs'] ?? ''], Snapshots::list()));
        }

        return self::SUCCESS;
    }
}
