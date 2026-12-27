<?php

return [

    /*
    | Keys that encrypt uploaded files, each as "name:base64 of 32 random bytes". See docs/documents.md.
    | New files use the first. Previous ones, separated by commas, are only for reading. Whoever loses a key
    | loses every file encrypted with it. Never use APP_KEY: changing that one must not affect files.
    */

    'key' => env('DOCUMENTS_KEY', ''),

    'previous_keys' => env('DOCUMENTS_PREVIOUS_KEYS', ''),

    // No uploads beyond this share of the disk, in percent.
    'max_disk_usage' => (int) env('DOCUMENTS_MAX_DISK_USAGE', 85),

    // Which files were deleted by people's decision. Outside the folder for documents, and copied off the server by itself.
    'deletion_list' => env('DOCUMENTS_DELETION_LIST') ?: storage_path('app/deleted-documents.txt'),

    // The local socket of ClamAV's daemon.
    'clamav_socket' => env('CLAMAV_SOCKET', '/var/run/clamav/clamd.ctl'),

];
