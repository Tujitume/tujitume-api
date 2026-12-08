<?php

/*
| Integrity of the sandbox right after the golden path (Section 6 of the flow design, tests/Flow/Support/IntegrityChecks):
| money adds up (milestones = award, wallet identity, credit ledger = allotments, no negative balances, no payout twice),
| rounds and awards are consistent, approvals are audited, nothing left the machine and every row is namespaced.
| The same checks run with `php artisan flow:verify --env=flow` on the sandbox at any time.
| Run: php artisan test -c phpunit.flow.xml --filter=Integrity
*/

use Tests\Feature\ProgramFlow\FlowSuite;

describe('After the golden path', function () {
    it(':dataset', function (string $name) {
        $check = collect(FlowSuite::integrity())->firstWhere('name', $name);
        expect($check)->not->toBeNull("check {$name} did not run");
        if ($check['ok'] === null) {
            $this->markTestSkipped($check['detail']);
        }
        expect($check['ok'])->toBeTrue($check['detail']);
    })->with(fn () => array_map(
        fn ($m) => trim(strtolower(preg_replace('/([A-Z])/', ' $1', substr($m, 5)))),
        array_values(array_filter(get_class_methods(\Tests\Flow\Support\IntegrityChecks::class), fn ($m) => str_starts_with($m, 'check')))
    ));
});
