<?php

/*
| Permission matrix of the program, milestone-verification and commercial routes (read from the router, RouteMatrix):
|   - a caller who is not signed in gets 401 on every user route, 401/419 on the staff console, 403 on M-Pesa callbacks;
|   - every route that answers without a login is reviewed in RouteMatrix::PUBLIC (a new one fails until reviewed);
|   - the wrong-role and correct-role rows are the PERM-* / NEG-* steps written inside the stages (viewer, editor,
|     applicant, coach, other organization), checked here from the golden path run.
| The other-organization column is TenantIsolationTest.
| Run: php artisan test -c phpunit.flow.xml --filter=PermissionMatrix
*/

use Tests\Feature\ProgramFlow\FlowSuite;
use Tests\Feature\ProgramFlow\RouteMatrix;

describe('Not signed in', function () {
    it('gets 401 on every signed-in route', function () {
        FlowSuite::golden();
        $bad = RouteMatrix::guestViolations('user');
        expect($bad)->toBe([], count($bad)." route(s):\n".implode("\n", $bad));
    });

    it('gets 401 / 419 on every staff console route', function () {
        FlowSuite::golden();
        $bad = RouteMatrix::guestViolations('staff');
        expect($bad)->toBe([], count($bad)." route(s):\n".implode("\n", $bad));
    });

    it('gets 403 on every M-Pesa callback without a valid signature', function () {
        FlowSuite::golden();
        $bad = RouteMatrix::guestViolations('callback');
        expect($bad)->toBe([], count($bad)." route(s):\n".implode("\n", $bad));
    });

    it('can reach only the reviewed public routes', function () {
        FlowSuite::app();
        $new = RouteMatrix::unreviewedPublicRoutes();
        expect($new)->toBe([], "public routes nobody reviewed (add each to RouteMatrix::PUBLIC with the reason it is safe):\n".implode("\n", $new));
    });
});

describe('Role steps of the flow', function () {
    it(':dataset passes', function (string $case) {
        $steps = FlowSuite::tagged(FlowSuite::golden(), $case);
        if ($steps === [] && (getenv('FLOW_FROM') || getenv('FLOW_TO') || getenv('FLOW_ONLY'))) {
            $this->markTestSkipped("{$case} is outside this partial run");
        }
        expect($steps)->not->toBeEmpty("{$case} has no step that ran");

        $problems = FlowSuite::problems($steps);
        expect($problems)->toBe([], "{$case}:\n".implode("\n", $problems));
    })->with(fn () => FlowSuite::specTags('PERM'));
});
