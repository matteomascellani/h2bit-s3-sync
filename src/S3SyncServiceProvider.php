<?php

declare(strict_types=1);

namespace H2bit\S3Sync;

use Illuminate\Support\ServiceProvider;

class S3SyncServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/s3-sync.php', 's3-sync');
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/s3-sync.php' => config_path('s3-sync.php'),
        ], 's3-sync-config');
    }
}
