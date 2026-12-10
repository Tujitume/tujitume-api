<?php

/*
|--------------------------------------------------------------------------
| Test Mode
|--------------------------------------------------------------------------
| Test Mode helps a tester go through the whole program lifecycle by hand, fast: the frontend fills every form with
| sample data (the tester edits it and presses save/submit themselves), and a program's team can generate many
| complete applications at once. Everything else is real: the database, emails, AI reviews (real cost), M-Pesa
| (whatever config/services.php points at).
|
| Admin › Test Mode switches it on and off. It can only be switched on where TEST_MODE_ALLOWED=true, so a server
| that should never run it cannot be switched on by mistake. Switch it off (and wipe the test data) before real
| customers use the server.
*/

return [
    'allowed' => (bool) env('TEST_MODE_ALLOWED', false),

    // Applications one "generate" request may create (each goes through the real apply path, files and AI review included)
    'max_applications' => (int) env('TEST_MODE_MAX_APPLICATIONS', 50),

    // Simulate AI review: applications one run may have, and how many one request adds (each with 4-5 documents).
    // The reviews never run inside that request: a queue worker takes them, or without one (QUEUE_CONNECTION=sync) a
    // background `ai-reviews:work` process (BackgroundWork)
    'max_simulation_applications' => (int) env('TEST_MODE_MAX_SIMULATION_APPLICATIONS', 500),
    'simulation_chunk' => (int) env('TEST_MODE_SIMULATION_CHUNK', 10),

    // Pages of the generated PDFs per application size (pitch deck / business plan / answer files)
    'profiles' => [
        'small' => ['pages' => [1, 1], 'deck' => 0, 'plan' => 0, 'files_per_question' => 1, 'paragraphs' => 1],
        'medium' => ['pages' => [3, 5], 'deck' => 8, 'plan' => 6, 'files_per_question' => 2, 'paragraphs' => 2],
        'large' => ['pages' => [12, 20], 'deck' => 20, 'plan' => 30, 'files_per_question' => 5, 'paragraphs' => 4],
    ],
];
