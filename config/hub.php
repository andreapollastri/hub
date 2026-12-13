<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Repository storage
    |--------------------------------------------------------------------------
    |
    | Bare Git repositories live under this directory, grouped by the first
    | two characters of their storage key. It must be writable by the user
    | that runs PHP and should be included in your backups.
    |
    */

    'repositories_path' => env('HUB_REPOSITORIES_PATH', storage_path('app/repositories')),

    /*
    |--------------------------------------------------------------------------
    | Git binary
    |--------------------------------------------------------------------------
    */

    'git_binary' => env('HUB_GIT_BINARY', 'git'),

    /*
    |--------------------------------------------------------------------------
    | Largest file shown or edited in the browser, in bytes
    |--------------------------------------------------------------------------
    */

    'max_blob_bytes' => (int) env('HUB_MAX_BLOB_BYTES', 1024 * 1024),

    /*
    |--------------------------------------------------------------------------
    | Directory entries that get a "last commit" lookup in the code browser
    |--------------------------------------------------------------------------
    */

    'tree_commit_lookups' => 100,

];
