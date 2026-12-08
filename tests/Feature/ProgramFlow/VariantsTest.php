<?php

/*
| Variants of the review method and assignment (S13 of the flow design). They are separate programs inside the same run
| (D-42), each a stage of the spec: S13 AI-only program and credits, S13M commercial reports and controls, S13V manual and
| round-robin assignment. Every step passes or is a logged finding, and each variant stage stays within its 3-minute
| budget. Run: php artisan test -c phpunit.flow.xml --filter=Variants      (FLOW_FROM=S13 to start from the S12 snapshot)
*/

use Tests\Feature\ProgramFlow\FlowSuite;

$variantStages = [
    'S13' => 'AI-only program (FLOW-AIO), credits, alerts, bundle, sweep, finalize',
    'S13M' => 'commercial reports, controls (hard stop, capped pay-as-you-go, auto-recharge), renewal',
    'S13V' => 'manual (FLOW-MAN) and round-robin (FLOW-RR) assignment',
];

describe('Variants', function () use ($variantStages) {
    it(':dataset runs without an unexpected failure', function (string $stage, string $what) {
        $report = FlowSuite::golden();
        $results = FlowSuite::stage($report, $stage);
        if ($results === []) {
            $this->markTestSkipped("{$stage} was not part of this run (FLOW_FROM / FLOW_TO / FLOW_ONLY)");
        }
        $problems = FlowSuite::problems($results);
        expect($problems)->toBe([], "{$stage} ({$what}):\n".implode("\n", $problems)."\nFull report: {$report->mdPath}");
    })->with(fn () => array_map(fn ($s, $w) => [$s, $w], array_keys($variantStages), $variantStages));

    it(':dataset stays within 3 minutes', function (string $stage, string $what) {
        $report = FlowSuite::golden();
        if (! isset($report->stageTimes[$stage])) {
            $this->markTestSkipped("{$stage} was not part of this run");
        }
        expect((float) $report->stageTimes[$stage])->toBeLessThanOrEqual(180.0, "{$stage} took {$report->stageTimes[$stage]} s");
    })->with(fn () => array_map(fn ($s, $w) => [$s, $w], array_keys($variantStages), $variantStages));
});
