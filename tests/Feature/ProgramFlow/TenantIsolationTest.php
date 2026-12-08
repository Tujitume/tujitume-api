<?php

/*
| Tenant isolation: the second organization (po@othercorp.test) can neither read nor change anything of the first one
| (Harvest Forward Foundation). Two parts:
|   1. the ISO-* steps of the flow (written with real request bodies, inside their stages), from the golden path run;
|   2. a sweep after the golden path: every signed-in route of the program and commercial modules, called as po_other
|      with the first organization's ids (TenantSweep). Nothing may succeed, crash or show the first organization's
|      applicants.
| Run: php artisan test -c phpunit.flow.xml --filter=TenantIsolation
*/

use Tests\Feature\ProgramFlow\FlowSuite;
use Tests\Feature\ProgramFlow\TenantSweep;

describe('Isolation steps of the flow', function () {
    it(':dataset passes', function (string $case) {
        $steps = FlowSuite::tagged(FlowSuite::golden(), $case);
        if ($steps === [] && (getenv('FLOW_FROM') || getenv('FLOW_TO') || getenv('FLOW_ONLY'))) {
            $this->markTestSkipped("{$case} is outside this partial run");
        }
        expect($steps)->not->toBeEmpty("{$case} has no step that ran");

        $problems = FlowSuite::problems($steps);
        expect($problems)->toBe([], "{$case}:\n".implode("\n", $problems));
    })->with(fn () => FlowSuite::specTags('ISO'));
});

describe('Every route, called by the other organization', function () {
    it('refuses every route with the first organization\'s ids', function () {
        FlowSuite::golden();
        $result = TenantSweep::run();
        expect($result['calls'])->toBeGreaterThan(50, 'the sweep found too few routes with ids to fill');
        if ($result['known'] && ! getenv('FLOW_QUIET')) {
            fwrite(STDERR, '  tenant sweep: '.count($result['known'])." known issue(s), see docs/qa/FINDINGS.md\n    ".implode("\n    ", $result['known'])."\n");
        }

        expect($result['violations'])->toBe([], count($result['violations'])." route(s) answered po_other with the first organization's data:\n"
            .implode("\n", $result['violations'])."\nAnswers: ".json_encode($result['refused']));
        expect($result['leaks'])->toBe([], "the first organization's applicants reached po_other:\n".implode("\n", $result['leaks']));
    });

    it('never lists the first organization\'s applicants in its own lists', function () {
        FlowSuite::golden();
        $leaks = TenantSweep::lists();
        expect($leaks)->toBe([], implode("\n", $leaks));
    });
});
