<?php

/*
|--------------------------------------------------------------------------
| Access engine (program expansion, Phase 1)
|--------------------------------------------------------------------------
| Custom roles, module.action permissions with scopes, extra roles per member, departments, offboarding and ownership
| transfer. Off by default: with `enabled` false (or the organization not switched on) the old access code runs exactly
| as before and every new route answers 404. See docs/program-expansion/PHASE1_DESIGN.md.
*/

return [
    // The platform switch
    'enabled' => (bool) env('ACCESS_ENGINE_ENABLED', false),

    // true: every organization uses the engine; false: only organizations a platform admin switched on
    'all_organizations' => (bool) env('ACCESS_ENGINE_ALL_ORGANIZATIONS', false),

    // Role and assignment changes per person per minute
    'changes_per_minute' => (int) env('ACCESS_CHANGES_PER_MINUTE', 30),

    // Ownership transfer: minutes the emailed code lasts, wrong tries allowed, days the new owner has to accept
    'transfer' => [
        'code_minutes' => 15,
        'code_attempts' => 5,
        'accept_days' => 7,
    ],

    // Custom roles per organization
    'max_custom_roles' => 50,
];
