<?php

namespace Tests\Flow\Console;

use Illuminate\Console\Command;
use Tests\Flow\Runner\AppFactory;
use Tests\Flow\Runner\Context;
use Tests\Flow\Runner\FlowRunner;
use Tests\Flow\Runner\Spec;
use Tests\Flow\Support\LiprStub;
use Tests\Flow\Support\Sandbox;
use Tests\Flow\Support\SandboxState;
use Tests\Flow\Support\Snapshots;

class FlowRunCommand extends Command
{
    protected $signature = 'flow:run
        {--variant=ai_assisted : ai_assisted | ai_only | manual | round_robin}
        {--from= : first stage (restores the snapshot of the stage before it)}
        {--to= : last stage}
        {--only=* : only steps whose id starts with this (repeatable)}
        {--fail-fast : stop at the first unexpected failure}
        {--snapshot : save a snapshot after every stage}
        {--no-reset : keep the current sandbox data (default: a fresh database when starting at the first stage)}
        {--shared-app : one application for all requests (faster, less realistic)}
        {--strict-http : fail any outgoing HTTP call the sandbox does not fake}
        {--steps : print every failure detail while running}';

    protected $description = 'Run the program lifecycle flow (tests/Flow/spec) through the real API in the sandbox';

    public function handle(): int
    {
        @ini_set('memory_limit', '1G');
        $spec = Spec::load();
        $variant = (string) $this->option('variant');
        $from = $this->option('from');
        AppFactory::$shared = (bool) $this->option('shared-app');
        Sandbox::$strayPolicy = $this->option('strict-http') ? 'throw' : null;

        $this->line('<info>Tujitume flow runner</info> · sandbox DB: '.Sandbox::databaseName().' · variant: '.$variant);

        if ($from && $spec->position($from) > 0) {
            $previous = $spec->stageIds()[$spec->position($from) - 1];
            if (! $this->option('no-reset')) {
                if (! Snapshots::exists($previous)) {
                    $this->error("Starting at {$from} needs the snapshot of {$previous}. Run first: php artisan flow:run --to={$previous} --snapshot");

                    return self::FAILURE;
                }
                $t = microtime(true);
                Snapshots::restore($previous);
                $this->line(sprintf('Restored snapshot %s (%.1fs)', $previous, microtime(true) - $t));
            }
        } elseif (! $this->option('no-reset')) {
            $t = microtime(true);
            SandboxState::fresh($this->output);
            $this->line(sprintf('Fresh sandbox database (%.1fs)', microtime(true) - $t));
        }

        LiprStub::ensureRunning();

        $ctx = new Context($spec->dataset, array_filter([
            'variant' => $variant, 'from' => $from, 'to' => $this->option('to'), 'only' => $this->option('only') ?: null,
            'fail_fast' => $this->option('fail-fast'), 'snapshot' => $this->option('snapshot'), 'verbose' => $this->option('steps'),
        ], fn ($v) => $v !== null && $v !== false));
        $ctx->out = fn (string $line) => $this->line($line);

        $report = (new FlowRunner($spec, $ctx))->run();
        $report->write();

        $c = $report->counts();
        $this->newLine();
        $this->line(sprintf('<options=bold>%d PASS · %d FAIL · %d KNOWN · %d BLOCKED · %d N/A</> in %.1fs', $c['PASS'], $c['FAIL'], $c['KNOWN'], $c['BLOCKED'], $c['NOT-APPLICABLE'], $report->seconds));
        foreach ($report->unexpected() as $r) {
            $this->line("<fg=red>  {$r->result} {$r->id}</> {$r->title}");
            foreach (array_slice($r->failures, 0, 4) as $f) {
                $this->line('      - '.mb_strimwidth($f, 0, 400, '…'));
            }
        }
        $this->line('Report: '.$report->mdPath);

        return $report->hasUnexpectedFailure() ? self::FAILURE : self::SUCCESS;
    }
}
