<?php

/*
|--------------------------------------------------------------------------
| Program expansion modules (Phases 2 to 10)
|--------------------------------------------------------------------------
| Every module ships off. A module works for an organization only when:
|   1. its platform switch below is on;
|   2. the access engine is on for the organization (config/access.php): the modules' permissions live there;
|   3. a platform admin switched the module on for the organization (Admin › Access engine), or `all_organizations`.
| While off, the module's routes answer 404 and nothing else changes. See docs/program-expansion/MODULE_CONVENTIONS.md.
*/

return [
    'modules' => [
        'approvals' => (bool) env('APPROVALS_MODULE_ENABLED', false),   // Phase 2: approval templates engine
        'cohorts' => (bool) env('COHORTS_MODULE_ENABLED', false),       // Phase 3: Cohort Management
        'calendar' => (bool) env('CALENDAR_MODULE_ENABLED', false),     // Phase 4: round activities, sessions, attendance
        'trainers' => (bool) env('TRAINERS_MODULE_ENABLED', false),     // Phase 5: trainers and facilitators
        'library' => (bool) env('LIBRARY_MODULE_ENABLED', false),       // Phase 6: Program Library
        'groups' => (bool) env('GROUPS_MODULE_ENABLED', false),         // Phase 7: group messaging and files
        'surveys' => (bool) env('SURVEYS_MODULE_ENABLED', false),       // Phase 8: surveys
        'delegation' => (bool) env('DELEGATION_MODULE_ENABLED', false), // Phase 9: delegation and handover
        'governance' => (bool) env('GOVERNANCE_MODULE_ENABLED', false), // Phase 9: audit export, retention, acting-for
        'meetings' => (bool) env('MEETINGS_MODULE_ENABLED', false),     // Phase 10: meetings (length, place, links, attendance, chat card), online site visits
        'mentorship' => (bool) env('MENTORSHIP_MODULE_ENABLED', false), // Phase 10: mentorship milestones (needs meetings)
    ],

    // true: every organization with the access engine on gets every module whose platform switch is on
    'all_organizations' => (bool) env('PROGRAM_MODULES_ALL_ORGANIZATIONS', false),
];
