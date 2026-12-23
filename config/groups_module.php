<?php

/*
|--------------------------------------------------------------------------
| Group messaging and file sharing (program expansion, Phase 7)
|--------------------------------------------------------------------------
| The switch is config/program_modules.php (GROUPS_MODULE_ENABLED). These are the module's limits; each organization
| chooses its retention, file size (up to max_file_mb) and file types in message_group_settings.
*/

return [
    'max_message_length' => (int) env('GROUPS_MAX_MESSAGE_LENGTH', 4000),
    'max_file_mb' => (int) env('GROUPS_MAX_FILE_MB', 50),          // the platform cap for one attachment
    'default_file_mb' => 25,                                      // an organization's limit until it chooses
    'posts_per_minute' => (int) env('GROUPS_POSTS_PER_MINUTE', 30),
    'uploads_per_minute' => (int) env('GROUPS_UPLOADS_PER_MINUTE', 10),
    'changes_per_minute' => 30,
    'retention' => ['default' => 24, 'min' => 6, 'max' => 60], // months (Q-06)
    'removed_body_days' => 30,   // a removed message keeps its body (hidden) this long, for moderation, then it is wiped
    'deleted_group_days' => 30,  // a deleted group's messages and files are purged after this
    'max_pins' => 25,
    'max_attachments' => 10,     // per message
    'max_group_size' => 2000,    // members added by hand at once / in total for a private group

    // The file families an organization can allow, as SecureFiles type groups (config/secure_files.php 'types':
    // SecureFiles checks each file's real bytes against its extension)
    'kinds' => [
        'image' => ['image'],
        'video' => ['video'],
        'document' => ['document', 'spreadsheet', 'presentation'],
    ],
];
