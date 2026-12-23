<?php

/*
|--------------------------------------------------------------------------
| Secure files (program expansion, shared by Library and Group messaging)
|--------------------------------------------------------------------------
| App\Modules\SecureFiles. Every upload is typed from its real bytes, kept in quarantine until the virus scanner
| passes it, and opened only through an authorized controller or a short-lived signed link. Q-17: until a scanner
| is configured (FILE_SCANNER=clamd), uploads in the new modules are refused. Server setup:
| docs/program-expansion/SECURE_FILES.md.
*/

return [
    // none: uploads refused (the default) | clamd: ClamAV's daemon | fake: tests and local only (EICAR = infected)
    'scanner' => env('FILE_SCANNER', 'none'),

    'clamd' => [
        // A unix socket path wins over host and port (Ubuntu: /var/run/clamav/clamd.ctl)
        'socket' => env('CLAMD_SOCKET', ''),
        'host' => env('CLAMD_HOST', '127.0.0.1'),
        'port' => (int) env('CLAMD_PORT', 3310),
        'timeout' => (int) env('CLAMD_TIMEOUT', 30), // seconds, for connecting and for each read and write
        'chunk_bytes' => (int) env('CLAMD_CHUNK_BYTES', 65536),
        // clamd's StreamMaxLength (clamd.conf, 25M by default): a larger file cannot be scanned, so it is refused
        'max_bytes' => (int) env('CLAMD_MAX_BYTES', 26214400),
    ],

    // The app's private file store (the same disk as application files); objects are written private
    'disk' => env('SECURE_FILES_DISK', 's3'),
    'quarantine_prefix' => 'secure-files/quarantine',
    'prefix' => 'secure-files/clean',

    // Default upload limit when a module gives none
    'max_kb' => (int) env('SECURE_FILES_MAX_KB', 20480),

    // Longest life of a signed link (minutes); modules ask for less
    'signed_url_max_minutes' => 120,

    // Downloads through signed links, per minute: this many per address and file, ten times as many per address
    'downloads_per_minute' => 120,

    // Files still waiting for a scan after this many minutes are queued again (secure-files:rescan)
    'rescan_after_minutes' => 15,

    /*
     | Type groups: extension => the types its bytes may sniff as (finfo). A file is accepted only when its
     | extension and its real type agree, inside a group the module allows. The first type is the canonical one.
     */
    'types' => [
        'document' => [
            'pdf' => ['application/pdf', 'application/x-pdf'],
            'doc' => ['application/msword', 'application/vnd.ms-office', 'application/cdfv2', 'application/x-ole-storage'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'odt' => ['application/vnd.oasis.opendocument.text'],
            'rtf' => ['application/rtf', 'text/rtf'],
            'txt' => ['text/plain'],
        ],
        'image' => [
            'jpg' => ['image/jpeg', 'image/pjpeg'],
            'jpeg' => ['image/jpeg', 'image/pjpeg'],
            'png' => ['image/png'],
            'gif' => ['image/gif'],
            'webp' => ['image/webp'],
            'bmp' => ['image/bmp', 'image/x-ms-bmp'],
            'heic' => ['image/heic', 'image/heif'],
            'heif' => ['image/heif', 'image/heic'],
            // SVG: only without scripts, event handlers or embedded documents (checked on the bytes)
            'svg' => ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain'],
        ],
        'video' => [
            'mp4' => ['video/mp4', 'audio/mp4', 'application/mp4'],
            'm4v' => ['video/x-m4v', 'video/mp4'],
            'mov' => ['video/quicktime'],
            'webm' => ['video/webm', 'audio/webm'],
            'mkv' => ['video/x-matroska'],
            'avi' => ['video/x-msvideo', 'video/avi', 'video/msvideo'],
            '3gp' => ['video/3gpp', 'audio/3gpp'],
            'mpeg' => ['video/mpeg'],
            'mpg' => ['video/mpeg'],
        ],
        'audio' => [
            'mp3' => ['audio/mpeg', 'audio/mp3', 'audio/x-mpeg'],
            'wav' => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave', 'audio/wave'],
            'ogg' => ['audio/ogg', 'application/ogg', 'video/ogg'],
            'opus' => ['audio/ogg', 'audio/opus', 'application/ogg'],
            'm4a' => ['audio/mp4', 'audio/x-m4a', 'video/mp4'],
            'aac' => ['audio/aac', 'audio/x-aac', 'audio/x-hx-aac-adts'],
            'amr' => ['audio/amr'],
            'weba' => ['audio/webm', 'video/webm'],
        ],
        'spreadsheet' => [
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            'xls' => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/cdfv2', 'application/x-ole-storage'],
            'ods' => ['application/vnd.oasis.opendocument.spreadsheet'],
            'csv' => ['text/csv', 'text/plain', 'application/csv'],
        ],
        'presentation' => [
            'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'],
            'ppt' => ['application/vnd.ms-powerpoint', 'application/vnd.ms-office', 'application/cdfv2', 'application/x-ole-storage'],
            'odp' => ['application/vnd.oasis.opendocument.presentation'],
        ],
        'archive' => [
            'zip' => ['application/zip', 'application/x-zip-compressed'],
            '7z' => ['application/x-7z-compressed'],
            'rar' => ['application/vnd.rar', 'application/x-rar', 'application/x-rar-compressed'],
            'gz' => ['application/gzip', 'application/x-gzip'],
            'tar' => ['application/x-tar'],
        ],
    ],

    // Office files are zip containers: some finfo versions name them application/zip. They pass as the office type
    // only when the container really is one (OOXML: [Content_Types].xml; OpenDocument: its mimetype entry).
    'containers' => [
        'docx' => 'ooxml', 'xlsx' => 'ooxml', 'pptx' => 'ooxml',
        'odt' => 'odf', 'ods' => 'odf', 'odp' => 'odf',
    ],

    // Never accepted, as the last extension or anywhere before it ("report.php.jpg", "invoice.pdf.exe")
    'blocked_extensions' => [
        'exe', 'com', 'bat', 'cmd', 'msi', 'msp', 'msix', 'appx', 'scr', 'pif', 'cpl', 'dll', 'sys', 'drv', 'ocx',
        'vb', 'vbs', 'vbe', 'js', 'jse', 'mjs', 'cjs', 'wsf', 'wsh', 'wsc', 'ps1', 'psm1', 'psd1', 'hta', 'lnk', 'reg',
        'scf', 'url', 'inf', 'sh', 'bash', 'zsh', 'csh', 'ksh', 'command', 'php', 'php3', 'php4', 'php5', 'php7', 'php8',
        'phtml', 'phar', 'pht', 'phps', 'pl', 'py', 'pyc', 'rb', 'cgi', 'asp', 'aspx', 'ashx', 'asmx', 'jsp',
        'jspx', 'cfm', 'jar', 'war', 'class', 'apk', 'xapk', 'ipa', 'dmg', 'pkg', 'deb', 'rpm', 'run', 'elf',
        'dylib', 'html', 'htm', 'xhtml', 'shtml', 'xht', 'mht', 'mhtml', 'svgz', 'swf', 'docm', 'dotm', 'xlsm', 'xltm',
        'xlam', 'pptm', 'potm', 'ppsm', 'sldm', 'iso', 'vhd', 'vhdx', 'desktop', 'htaccess', 'gadget', 'msc', 'jnlp',
    ],
];
