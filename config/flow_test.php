<?php

/*
|--------------------------------------------------------------------------
| Flow test sandbox (dev / QA only)
|--------------------------------------------------------------------------
| The end-to-end program flow harness lives in tests/Flow (autoload-dev: it does not exist in a `composer install --no-dev`
| production build). It is OFF unless FLOW_TEST_MODE=true, and even then it refuses to start when:
|   - APP_ENV is not one of `allowed_envs` (never production), or
|   - the default database is not in `allowed_databases` (so it can never touch the normal dev or a shared database).
| When on, every outside service is replaced: LIPR payments go to a local stub, the AI provider is a fixture-driven fake,
| mail is written to a log, broadcasting is off, "s3" is a local folder with signed links, captcha is off.
| See docs/qa/FLOW_TEST_STRATEGY.md and docs/qa/QA_QUICKSTART.md.
*/

$list = fn (string $key, string $default) => array_values(array_filter(array_map('trim', explode(',', (string) env($key, $default)))));

return [
    'enabled' => (bool) env('FLOW_TEST_MODE', false),

    'allowed_envs' => $list('FLOW_TEST_ENVS', 'local,testing,staging,flow'),

    // Database names (MySQL) or SQLite file names that the sandbox may use. Never the normal dev or a production database.
    'allowed_databases' => $list('FLOW_TEST_DATABASES', 'tujitume_flow,flow.sqlite,flow_pest.sqlite,:memory:'),

    // Browser origins the sandbox API answers (CORS): the frontend dev server (5173) and the Playwright one (5174)
    'frontend_origins' => $list('FLOW_TEST_FRONTEND_ORIGINS', 'http://localhost:5173,http://127.0.0.1:5173,http://localhost:5174,http://127.0.0.1:5174'),

    // false: API rate limits never build up (the browser tests send every request from 127.0.0.1). Keep it on for
    // flow:run, whose rate-limit steps (NEG cases) need the real limits.
    'rate_limits' => filter_var(env('FLOW_TEST_RATE_LIMITS', true), FILTER_VALIDATE_BOOLEAN),

    // Key the sandbox-only HTTP simulator routes (/api/__flow/...) require in the X-Flow-Key header (empty: no key needed)
    'key' => env('FLOW_TEST_KEY', ''),

    // Day 0 of the flow timeline (the day the program owner sets up the program). The commercial steps run D-7 .. D-1.
    'd0' => env('FLOW_TEST_D0', '2027-03-01 09:00:00'),

    'fakes' => [
        'lipr' => true,       // LIPR stub server + callback simulator
        'ai' => true,         // fixture-driven fake LLM for every AI review provider
        'mail' => true,       // log mailer + recorder, test domains only
        'storage' => true,    // "s3" disk on local storage with signed temporary links
        'captcha' => true,    // captcha provider "none"
        'broadcast' => true,  // broadcasting driver "null"
        'fx' => true,         // fixed 130 KES per USD
    ],

    // What the sandbox does with an outgoing HTTP call (Laravel Http client) that is not the LIPR stub:
    // 'log' answers 503 and records it, 'throw' fails the request (strict runs)
    'stray_http' => env('FLOW_TEST_STRAY_HTTP', 'log'),

    // Queue connection in the sandbox. 'flow' (default) is a sync-driver connection under its own name: every job runs inside
    // the request and the app takes its "queue worker" path. Under the name 'sync' the app instead starts AI reviews as a
    // background `ai-reviews:work` process (BackgroundWork) that sleeps in real time: not deterministic, so not the default.
    'queue' => env('FLOW_TEST_QUEUE', 'flow'),

    'lipr_stub' => [
        'host' => env('FLOW_LIPR_STUB_HOST', '127.0.0.1'),
        'port' => (int) env('FLOW_LIPR_STUB_PORT', 8787),
    ],

    // Emails may only go to these domains in the sandbox; anything else is dropped and reported
    'mail_domains' => $list('FLOW_TEST_MAIL_DOMAINS', 'flow.test,hff.test,othercorp.test'),

    // Separate folders per sandbox (the Pest flow suite uses its own, see phpunit.flow.xml), relative to storage/ and the project
    'paths' => [
        'state' => storage_path(env('FLOW_STATE_DIR', 'flow')),
        'reports' => storage_path(env('FLOW_REPORTS_DIR', 'flow-reports')),
        'snapshots' => storage_path(env('FLOW_SNAPSHOTS_DIR', 'flow-snapshots')),
        'files' => storage_path(env('FLOW_FILES_DIR', 'app/flow-s3')),
        'refs' => base_path(env('FLOW_REFS_FILE', 'tests/Fixtures/.generated/refs.json')),
    ],

    // Binaries used for MySQL snapshots (XAMPP default paths work on Windows)
    'mysqldump' => env('FLOW_MYSQLDUMP', 'mysqldump'),
    'mysql' => env('FLOW_MYSQL', 'mysql'),
];
