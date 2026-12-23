<?php

/*
|--------------------------------------------------------------------------
| Program Library (program expansion, Phase 6)
|--------------------------------------------------------------------------
| The module's switch is in config/program_modules.php (LIBRARY_MODULE_ENABLED). These are its limits.
*/

return [
    // File groups (Secure Files type groups, checked from the bytes) and sizes; every file is virus scanned
    'files' => [
        'document' => ['types' => ['document', 'spreadsheet', 'presentation'], 'max_kb' => (int) env('LIBRARY_DOCUMENT_MAX_KB', 20480)],
        'image' => ['types' => ['image'], 'max_kb' => (int) env('LIBRARY_IMAGE_MAX_KB', 10240)],
        'media' => ['types' => ['video', 'audio'], 'max_kb' => (int) env('LIBRARY_MEDIA_MAX_KB', 204800)],
        'training' => ['types' => ['document', 'spreadsheet', 'presentation', 'image', 'video', 'audio'], 'max_kb' => (int) env('LIBRARY_MEDIA_MAX_KB', 204800)],
    ],

    // Which file group each content type takes (link and faq take no file)
    'type_files' => [
        'document' => 'document', 'template' => 'document', 'form' => 'document', 'policy' => 'document', 'training' => 'training',
        'image' => 'image', 'video' => 'media', 'recording' => 'media',
    ],

    // Signed links to a file live this many minutes
    'link_minutes' => (int) env('LIBRARY_LINK_MINUTES', 5),

    // A person's views of one item within this many minutes count once (the page and its file, a refresh)
    'view_window_minutes' => (int) env('LIBRARY_VIEW_WINDOW_MINUTES', 5),

    // Views and downloads are kept this many months (Q-06), then deleted by library:tick
    'events_retention_months' => (int) env('LIBRARY_EVENTS_RETENTION_MONTHS', 24),

    'changes_per_minute' => (int) env('LIBRARY_CHANGES_PER_MINUTE', 30),
    'downloads_per_minute' => (int) env('LIBRARY_DOWNLOADS_PER_MINUTE', 60),

    // Publishing to more people than this sends the in-app notices in chunks (a queued job)
    'notify_chunk' => 200,
];
