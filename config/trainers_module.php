<?php

/*
|--------------------------------------------------------------------------
| Trainers and facilitators (program expansion, Phase 5)
|--------------------------------------------------------------------------
| The module's switch is in config/program_modules.php (TRAINERS_MODULE_ENABLED). These are its settings.
*/

return [
    // Days an emailed trainer invitation stays open
    'invite_days' => (int) env('TRAINERS_INVITE_DAYS', 14),

    // Ratings: the average, the distribution and the comments are shown only from this many ratings up
    'rating_min_group' => (int) env('TRAINERS_RATING_MIN_GROUP', 3),

    // Days before a deliverable's due date when the trainer is reminded (once)
    'reminder_days' => (int) env('TRAINERS_REMINDER_DAYS', 2),

    // Upload limit for materials, deliverables and contract documents (also capped by config/secure_files.php)
    'max_file_kb' => (int) env('TRAINERS_MAX_FILE_KB', 20480),

    // Changes per minute per person
    'changes_per_minute' => 30,
];
