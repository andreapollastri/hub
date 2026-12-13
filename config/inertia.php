<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Testing
    |--------------------------------------------------------------------------
    |
    | Tests that assert on a page component also check that its file exists
    | in resources/js/pages, so a renamed or missing page fails a test
    | instead of breaking in the browser.
    |
    */

    'testing' => [

        'ensure_pages_exist' => true,

        'page_paths' => [
            resource_path('js/pages'),
        ],

        'page_extensions' => [
            'tsx',
            'ts',
        ],

    ],

];
