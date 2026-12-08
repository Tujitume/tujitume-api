<?php

/*
| Negative and edge cases (NEG-1 … NEG-21 and E-1 … E-7 of the flow design, NEG-22 … added for M&E). They run inside their stages during the flow
| (each needs the state its stage builds), so this file checks their results from the same run: every case must have at
| least one step in the spec, and each of its steps passes or is a logged finding (KNOWN).
| Run: php artisan test -c phpunit.flow.xml --filter=NegativeCases
*/

use Tests\Feature\ProgramFlow\FlowSuite;

/**
 * The design's case ids (NEG-1 … NEG-21) plus the ones added while building the flow (NEG-22 … in S11, S12). A design
 * case with no step at all is a coverage gap and fails here.
 */
$negativeCases = array_values(array_unique(array_merge(
    array_map(fn ($n) => "NEG-{$n}", range(1, 21)),
    array_values(array_filter(FlowSuite::specTags('NEG'), fn ($t) => preg_match('/^NEG-\d+$/', $t)))
)));
$edgeCases = array_map(fn ($n) => "E-{$n}", range(1, 7));

describe('Negative cases', function () use ($negativeCases) {
    it(':dataset is covered by the spec and behaves as designed', function (string $case) {
        $steps = FlowSuite::tagged(FlowSuite::golden(), $case);
        expect($steps)->not->toBeEmpty("{$case} has no step in tests/Flow/spec (or none ran): write it, or mark it NOT-APPLICABLE with a reason");

        $problems = FlowSuite::problems($steps);
        expect($problems)->toBe([], "{$case}:\n".implode("\n", $problems));
    })->with($negativeCases);
});

describe('Edge cases', function () use ($edgeCases) {
    it(':dataset is covered by the spec and behaves as designed', function (string $case) {
        $steps = FlowSuite::tagged(FlowSuite::golden(), $case);
        expect($steps)->not->toBeEmpty("{$case} has no step in tests/Flow/spec (or none ran)");

        $problems = FlowSuite::problems($steps);
        expect($problems)->toBe([], "{$case}:\n".implode("\n", $problems));
    })->with($edgeCases);
});
