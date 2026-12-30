<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Source media disk
    |--------------------------------------------------------------------------
    |
    | The Laravel filesystem disk containing media to consider for sync.
    | The inventory command only lists paths and sizes; it never writes files.
    |
    */
    'tracked_disk' => env('S3_SYNC_SOURCE_DISK', env('S3_SYNC_LOCAL_DISK', 'public')),
    'source_disk' => env('S3_SYNC_SOURCE_DISK', env('S3_SYNC_LOCAL_DISK', 'public')),
    'local_disk' => env('S3_SYNC_LOCAL_DISK', 'public'),

    'inventory' => [
        'max_files' => (int) env('S3_SYNC_INVENTORY_MAX_FILES', 100),
    ],

    'settings' => [
        'path' => env('S3_SYNC_SETTINGS_PATH', 's3-sync/settings'),
    ],

    'ui' => [
        'layout' => env('S3_SYNC_LAYOUT'),
        'content_section' => env('S3_SYNC_CONTENT_SECTION', 'content'),
        'styles_section' => env('S3_SYNC_STYLES_SECTION', 'styles'),
    ],

    'filament' => [
        'enabled' => env('S3_SYNC_FILAMENT_ENABLED', true),
        'navigation_group' => env('S3_SYNC_FILAMENT_NAVIGATION_GROUP', 'Settings'),
    ],

    'sync' => [
        'max_listed_files' => (int) env('S3_SYNC_MAX_LISTED_FILES', 5000),
        'max_files_per_run' => (int) env('S3_SYNC_MAX_FILES_PER_RUN', 25),
    ],

    'authorization' => [
        'role' => env('S3_SYNC_ROLE'),
    ],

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
        'enabled' => true,
        'middleware' => ['web', 'auth'],
    ],
];
