<?php

/*
| The frontend under test (npm run dev on 5173, Playwright on 5174) calls the sandbox API from the browser, so the
| sandbox must answer those origins. Run: php artisan test -c phpunit.flow.xml --filter=SandboxCors
*/

use Tests\Feature\ProgramFlow\FlowSuite;

it('lets the local frontend origins call the sandbox API', function (string $origin) {
    FlowSuite::app();
    expect(config('cors.allowed_origins'))->toContain($origin)
        ->and(config('cors.allowed_origins'))->toContain('https://tujitume.com');
})->with(['http://localhost:5173', 'http://localhost:5174', 'http://127.0.0.1:5174']);
