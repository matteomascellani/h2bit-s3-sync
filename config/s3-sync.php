<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Source media disk
    |--------------------------------------------------------------------------
    |
    | The Laravel filesystem disk containing media to consider for sync.
    | The package does not read or transfer files yet; this is the initial
    | configuration contract for the upcoming sync implementation.
    |
    */
    'source_disk' => env('S3_SYNC_SOURCE_DISK', 'public'),

    /*
    |--------------------------------------------------------------------------
    | External S3-compatible destination
    |--------------------------------------------------------------------------
    */
    'destination' => [
        'driver' => env('S3_SYNC_DRIVER', 's3'),
        'key' => env('S3_SYNC_KEY'),
        'secret' => env('S3_SYNC_SECRET'),
        'region' => env('S3_SYNC_REGION'),
        'bucket' => env('S3_SYNC_BUCKET'),
        'endpoint' => env('S3_SYNC_ENDPOINT'),
        'use_path_style_endpoint' => env('S3_SYNC_USE_PATH_STYLE_ENDPOINT', false),
        'root' => env('S3_SYNC_ROOT', ''),
    ],

    // Web configuration UI will be opt-in and gain authentication middleware.
    'dashboard' => [
        'enabled' => false,
        'path' => 's3-sync',
        'middleware' => ['web', 'auth'],
    ],
];
