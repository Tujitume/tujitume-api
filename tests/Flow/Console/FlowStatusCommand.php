<?php

namespace Tests\Flow\Console;

use Illuminate\Console\Command;
use Tests\Flow\Support\FlowClock;
use Tests\Flow\Support\LiprStub;
use Tests\Flow\Support\MailRecorder;
use Tests\Flow\Support\Refs;
use Tests\Flow\Support\Sandbox;
use Tests\Flow\Support\Snapshots;

class FlowStatusCommand extends Command
{
    protected $signature = 'flow:status';

    protected $description = 'Show the flow sandbox: database, clock, refs, snapshots, LIPR stub, last report';

    public function handle(): int
    {
        $now = FlowClock::current();
        $d0 = FlowClock::d0();
        $this->table(['Item', 'Value'], [
            ['Sandbox database', Sandbox::databaseName()],
            ['Flow clock', $now ? $now->toDateTimeString().sprintf(' (D%+d)', (int) floor($d0->diffInDays($now, false))) : 'not set (real time)'],
            ['Clock mode', ($s = FlowClock::state()) ? (! empty($s['frozen']) ? 'frozen' : 'flowing') : '-'],
            ['Refs captured', count(Refs::all())],
            ['Mail sent (sandbox)', count(MailRecorder::all())],
            ['LIPR stub', LiprStub::url().' · '.(LiprStub::healthy() ? 'running' : 'not running').' · '.LiprStub::count().' requests'],
            ['Snapshots', implode(', ', array_column(Snapshots::list(), 'name')) ?: '-'],
            ['Last report', collect(glob(config('flow_test.paths.reports').'/*.md') ?: [])->sort()->last() ?? '-'],
        ]);

        return self::SUCCESS;
    }
}
