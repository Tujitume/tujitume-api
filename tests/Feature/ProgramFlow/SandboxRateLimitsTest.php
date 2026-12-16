<?php

/*
| Browser tests send every request from 127.0.0.1, so their sandbox API runs with FLOW_TEST_RATE_LIMITS=false: the
| limiter store is then per request and no limit builds up. flow:run keeps the real limits for its NEG steps.
| Run: php artisan test -c phpunit.flow.xml --filter=SandboxRateLimits
*/

use Tests\Feature\ProgramFlow\FlowSuite;
use Tests\Flow\Support\Sandbox;

it('keeps real rate limits by default', function () {
    FlowSuite::app();
    expect(config('flow_test.rate_limits'))->toBeTrue()
        ->and(config('cache.stores.flow_limiter.driver'))->toBe('file')
        ->and(config('cache.limiter'))->toBe('flow_limiter');
});

it('turns rate limits off for browser tests', function () {
    FlowSuite::app();
    $before = config('cache.stores.flow_limiter');
    try {
        config(['flow_test.rate_limits' => false]);
        Sandbox::applyConfig();
        expect(config('cache.stores.flow_limiter.driver'))->toBe('array');
    } finally {
        config(['flow_test.rate_limits' => true, 'cache.stores.flow_limiter' => $before]);
    }
});
