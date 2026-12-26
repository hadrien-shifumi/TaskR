<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Pages
    |--------------------------------------------------------------------------
    |
    | The project keeps its Inertia page components in resources/js/Pages
    | (uppercase P). The inertia-laravel default is resource_path('js/pages')
    | (lowercase), which does not resolve on case-sensitive filesystems
    | (Linux CI, production). Override the path so the testing view-finder
    | and the SSR bundle locate the actual components.
    |
    */

    'pages' => [

        'ensure_pages_exist' => false,

        'paths' => [
            resource_path('js/Pages'),
        ],

        'extensions' => [
            'js',
            'jsx',
            'svelte',
            'ts',
            'tsx',
            'vue',
        ],

    ],

    'testing' => [

        'ensure_pages_exist' => true,

    ],

];
