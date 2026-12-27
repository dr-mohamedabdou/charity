<?php

return [

    /*
    | Keys that encrypt uploaded files, each as "name:base64 of 32 random bytes". See docs/documents.md.
    | New files use the first. Previous ones, separated by commas, are only for reading. Whoever loses a key
    | loses every file encrypted with it. Never use APP_KEY: changing that one must not affect files.
    */

    'key' => env('DOCUMENTS_KEY', ''),

    'previous_keys' => env('DOCUMENTS_PREVIOUS_KEYS', ''),

];
