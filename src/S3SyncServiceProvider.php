<?php

declare(strict_types=1);

namespace H2bit\S3Sync;

use H2bit\S3Sync\Console\InstallCommand;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class S3SyncServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/s3-sync.php', 's3-sync');
    }

    public function boot(): void
    {
        $this->loadTrackedDiskSelection();
        $this->configureTrackedDisk();

        Storage::extend('s3-sync-local', function ($app, array $config) {
            $localDiskName = $config['local_disk'] ?? null;
            if (!is_string($localDiskName) || $localDiskName === '') {
                throw new \InvalidArgumentException('The s3-sync-local disk requires a local_disk setting.');
            }

            $localConfig = $config['wrapped_local_config'] ?? config('s3-sync.wrapped_local_config', []);
            if (($localConfig['driver'] ?? null) !== 'local') {
                throw new \InvalidArgumentException('The s3-sync-local disk must wrap a local filesystem disk.');
            }
            $local = Storage::build($localConfig);
            $driverConfig = ['sync_disk' => $config['sync_disk'] ?? null];

            return new Filesystem\SyncingFilesystemAdapter(
                $local->getDriver(),
                $local->getAdapter(),
                $driverConfig
            );
        });

        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 's3-sync');

        $this->registerFilamentPage();

        if (config('s3-sync.dashboard.enabled', true)) {
            Route::middleware(array_unique(array_merge(
                ['web', 'auth'],
                config('s3-sync.dashboard.middleware', []),
                [Http\Middleware\AuthorizeSettingsAccess::class]
            )))
                ->prefix(config('s3-sync.settings.path', 's3-sync/settings'))
                ->name('s3-sync.settings.')
                ->group(__DIR__ . '/../routes/web.php');
        }

        $this->publishes([
            __DIR__ . '/../config/s3-sync.php' => config_path('s3-sync.php'),
        ], 's3-sync-config');

        if (class_exists(\Filament\Panel::class)) {
            $this->loadViewsFrom(__DIR__ . '/../resources/filament/views', 's3-sync-filament');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\InventorySourceCommand::class,
                Console\UploadCommand::class,
                Console\RestoreCommand::class,
                Console\AnalyzeCommand::class,
                InstallCommand::class,
            ]);
        }

        $this->loadStoredSettings();
    }

    private function loadTrackedDiskSelection(): void
    {
        try {
            if (!Schema::hasTable('s3_sync_settings')) {
                return;
            }

            $diskName = Database\S3SyncSetting::query()->value('source_disk');
            if (!is_string($diskName) || $diskName === '') {
                return;
            }

            $diskConfig = config('filesystems.disks.' . $diskName);
            if (!is_array($diskConfig) || ($diskConfig['driver'] ?? null) !== 'local') {
                return;
            }

            config([
                's3-sync.tracked_disk' => $diskName,
                's3-sync.source_disk' => $diskName,
                's3-sync.local_disk' => $diskName,
            ]);
        } catch (\Throwable) {
            // The selection table may not exist during initial installation.
        }
    }

    private function configureTrackedDisk(): void
    {
        $diskName = (string) config('s3-sync.tracked_disk', 'public');
        $localDiskName = (string) config('s3-sync.local_disk', config('filesystems.default', 'local'));
        $disks = config('filesystems.disks', []);
        $localConfig = $disks[$localDiskName] ?? null;
        if ($diskName !== $localDiskName || !is_array($localConfig) || ($localConfig['driver'] ?? null) !== 'local') {
            return;
        }

        config([
            's3-sync.wrapped_local_config' => $localConfig,
            'filesystems.disks.' . $diskName => [
                'driver' => 's3-sync-local',
                'local_disk' => $localDiskName,
                'sync_disk' => $diskName,
                'wrapped_local_config' => $localConfig,
            ],
            's3-sync.source_disk' => $diskName,
            's3-sync.tracked_disk' => $diskName,
        ]);
        Storage::forgetDisk($diskName);
    }

    private function loadStoredSettings(): void
    {
        try {
            if (!Schema::hasTable('s3_sync_settings')) {
                return;
            }

            $settings = Database\S3SyncSetting::query()->first();
            if (!$settings) {
                return;
            }

            config([
                's3-sync.destination' => [
                    'driver' => $settings->driver,
                    'key' => $settings->key,
                    'secret' => $settings->secret,
                    'region' => $settings->region,
                    'bucket' => $settings->bucket,
                    'endpoint' => $settings->endpoint,
                    'use_path_style_endpoint' => $settings->use_path_style_endpoint,
                    'root' => $settings->root,
                ],
            ]);
        } catch (\Throwable $exception) {
            // Settings are optional until the package migrations have run.
        }
    }

    private function registerFilamentPage(): void
    {
        if (!config('s3-sync.filament.enabled', true) || !class_exists(\Filament\Panel::class)) {
            return;
        }

        \Filament\Panel::configureUsing(static function ($panel): void {
            $panel->pages([
                Filament\Pages\Settings::class,
            ]);
        });
    }
}
