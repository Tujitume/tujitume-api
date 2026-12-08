<?php

/*
| Golden path: the whole program lifecycle (tests/Flow/spec, ai_assisted) through the real API, one describe block per
| stage in run order. The flow runs once per process (FlowSuite) and the stages share its refs, exactly as flow:run.
| A step that fails with a logged finding is KNOWN (docs/qa/FINDINGS.md) and does not fail its stage.
| Run: php artisan test -c phpunit.flow.xml --filter=GoldenPath        (FLOW_FROM=S5 to start from a Pest snapshot)
*/

use Tests\Feature\ProgramFlow\FlowSuite;

foreach (FlowSuite::spec()->stages as $stage) {
    describe("{$stage['stage']} · {$stage['title']}", function () use ($stage) {
        it('runs every step without an unexpected failure', function () use ($stage) {
            $report = FlowSuite::golden();
            $results = FlowSuite::stage($report, $stage['stage']);
            if ($results === []) {
                $this->markTestSkipped("{$stage['stage']} was not part of this run (FLOW_FROM / FLOW_TO, or a variant-only stage)");
            }

            $problems = FlowSuite::problems($results);
            expect($problems)->toBe([], "{$stage['stage']}: ".count($problems)." step(s) failed without a logged finding\n".implode("\n", $problems)
                ."\nFull report: {$report->mdPath}");
        });
    });
}

// The ten applicants of Appendix A.5: every step of each applicant's journey passes or is a known issue
describe('Applicant journeys (A.5)', function () {
    it('completes every step for :dataset', function (string $ref) {
        $report = FlowSuite::golden();
        $results = FlowSuite::applicant($report, $ref);
        expect($results)->not->toBeEmpty("no step of the run mentions {$ref}");

        $problems = FlowSuite::problems($results);
        expect($problems)->toBe([], "{$ref}: ".implode("\n", $problems));
    })->with(fn () => array_keys(FlowSuite::spec()->dataset['applicants'] ?? []));
});

describe('Time budget', function () {
    it('runs the backend golden path within 5 minutes', function () {
        $report = FlowSuite::golden();
        if (getenv('FLOW_FROM') || getenv('FLOW_TO') || getenv('FLOW_ONLY')) {
            $this->markTestSkipped('partial run (FLOW_FROM / FLOW_TO / FLOW_ONLY)');
        }
        expect($report->seconds)->toBeLessThanOrEqual(300.0, "golden path took {$report->seconds} s; per stage: ".json_encode($report->stageTimes));
    });
});
