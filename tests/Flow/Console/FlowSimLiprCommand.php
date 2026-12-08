<?php

namespace Tests\Flow\Console;

use Illuminate\Console\Command;
use Tests\Flow\Support\LiprSimulator;
use Tests\Flow\Support\LiprStub;

class FlowSimLiprCommand extends Command
{
    protected $signature = 'flow:sim-lipr
        {outcome? : success | failed | timeout (default: what the magic phone number chose, else success)}
        {--reference= : answer this request (default: the latest unanswered one)}
        {--path= : only requests whose callback URL contains this, e.g. disbursement-escrow}
        {--all : answer every unanswered request}
        {--duplicate : send the callback twice (idempotency check)}
        {--list : only list the requests the stub received}
        {--watch : keep answering new requests automatically (for manual QA in the browser); Ctrl+C to stop}
        {--delay=2 : with --watch, seconds to wait before answering}';

    protected $description = 'Send the LIPR callback for payments the app requested (the stub never moves money)';

    public function handle(): int
    {
        LiprStub::ensureRunning();
        if ($this->option('list')) {
            $outcomes = LiprStub::outcomes();
            $this->table(['Reference', 'Endpoint', 'Callback', 'Scenario', 'Amount', 'Answered'], array_map(fn ($r) => [
                $r['reference'], $r['method'].' '.$r['path'], $r['result_url'] ? parse_url($r['result_url'], PHP_URL_PATH) : '-',
                $r['scenario'], LiprSimulator::amount((array) $r['body']), $outcomes[$r['reference']] ?? '-',
            ], LiprStub::requests()));

            return self::SUCCESS;
        }

        if ($this->option('watch')) {
            $this->info('Watching '.LiprStub::logPath().' — every new payment request gets its callback. Ctrl+C to stop.');
            while (true) {
                foreach (array_reverse(LiprSimulator::pending($this->option('path'))) as $target) {
                    sleep(max(0, (int) $this->option('delay')));
                    $this->answer($target);
                }
                usleep(700000);
            }
        }

        $targets = [];
        if ($ref = $this->option('reference')) {
            $targets = array_filter([LiprStub::find($ref)]);
        } elseif ($this->option('all')) {
            $targets = array_reverse(LiprSimulator::pending($this->option('path')));
        } elseif ($t = LiprSimulator::latestPending($this->option('path'))) {
            $targets = [$t];
        }
        if (! $targets) {
            $this->warn('No unanswered LIPR request. Use --list to see what the stub received.');

            return self::FAILURE;
        }
        foreach ($targets as $target) {
            $this->answer($target);
        }

        return self::SUCCESS;
    }

    private function answer(array $target): void
    {
        $results = app(LiprSimulator::class)->respond($target, $this->argument('outcome'), (bool) $this->option('duplicate'), 'cli');
        foreach ($results as $r) {
            $this->line(sprintf('%s → %s · HTTP %d %s', $target['reference'], parse_url($r['url'], PHP_URL_PATH), $r['status'], mb_strimwidth($r['body'], 0, 120, '…')));
        }
    }
}
