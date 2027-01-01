<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Tests;

use H2bit\S3Sync\S3SyncServiceProvider;
use Orchestra\Testbench\TestCase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Queue;
use H2bit\S3Sync\Database\S3SyncSetting;
use H2bit\S3Sync\Database\S3SyncFile;
use H2bit\S3Sync\Services\SyncManager;
use H2bit\S3Sync\Jobs\RefreshGlobalFileCountsJob;
use H2bit\S3Sync\Jobs\SyncUnsyncedFilesJob;

class S3SyncServiceProviderTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [S3SyncServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('app.key', 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
    }

    public function test_it_registers_default_package_configuration(): void
    {
        self::assertSame('public', config('s3-sync.source_disk'));
        self::assertSame('s3', config('s3-sync.destination.driver'));
        self::assertTrue(config('s3-sync.dashboard.enabled'));
    }

    public function test_settings_routes_require_authentication_and_package_authorization(): void
    {
        $route = app('router')->getRoutes()->getByName('s3-sync.settings.index');

        self::assertNotNull($route);
        self::assertContains('auth', $route->gatherMiddleware());
        self::assertContains(\H2bit\S3Sync\Http\Middleware\AuthorizeSettingsAccess::class, $route->gatherMiddleware());
    }

    public function test_inventory_command_lists_source_files_without_modifying_them(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('newsletter/header.jpg', 'image-content');
        Storage::disk('public')->put('newsletter/footer.png', 'footer-content');

        $this->artisan('s3-sync:inventory', ['--limit' => 1])
            ->expectsOutput('Source disk: public')
            ->expectsOutput('Files found: 2; showing: 1')
            ->expectsOutputToContain('newsletter/footer.png')
            ->expectsOutputToContain('Dry run only: no files were copied, changed, or deleted.')
            ->assertExitCode(0);

        self::assertSame('image-content', Storage::disk('public')->get('newsletter/header.jpg'));
        self::assertSame('footer-content', Storage::disk('public')->get('newsletter/footer.png'));
    }

    public function test_upload_and_restore_preserve_local_files_and_skip_restore_conflicts(): void
    {
        $this->configureFakeSyncDisks();

        $settings = new S3SyncSetting([
            'source_disk' => 'local-source',
            'driver' => 's3',
            'key' => 'fake-key',
            'secret' => 'fake-secret',
            'region' => 'test-region',
            'bucket' => 'test-bucket',
            'endpoint' => null,
            'root' => '',
        ]);

        Storage::disk('local-source')->put('media/a.jpg', 'local-original');
        $manager = app(SyncManager::class);
        $upload = $manager->upload($settings, ['media/a.jpg']);

        self::assertSame(1, $upload['uploaded']);
        self::assertSame('local-original', Storage::disk('local-source')->get('media/a.jpg'));
        self::assertSame('local-original', Storage::disk('s3')->get('media/a.jpg'));

        Storage::disk('local-source')->put('media/a.jpg', 'new-local-version');
        $restore = $manager->restore($settings, ['media/a.jpg'], false);

        self::assertSame(1, $restore['skipped']);
        self::assertSame('new-local-version', Storage::disk('local-source')->get('media/a.jpg'));
    }

    public function test_package_wraps_the_existing_public_disk_name(): void
    {
        $disk = Storage::disk('public');
        $disk->put('tracked-wrapper/probe.txt', 'local-content');

        self::assertSame('s3-sync-local', config('filesystems.disks.public.driver'));
        self::assertSame('public', config('filesystems.disks.public.local_disk'));
        self::assertSame('local-content', $disk->get('tracked-wrapper/probe.txt'));

        $disk->delete('tracked-wrapper/probe.txt');
    }

    public function test_local_inventory_stops_at_the_requested_limit(): void
    {
        $disk = Storage::disk('public');
        $disk->put('inventory/a.txt', 'a');
        $disk->put('inventory/b.txt', 'b');
        $disk->put('inventory/c.txt', 'c');
        $settings = new S3SyncSetting(['source_disk' => 'public']);

        self::assertCount(1, app(SyncManager::class)->localFiles($settings, 1));

        $disk->deleteDirectory('inventory');
    }

    public function test_global_file_counts_are_not_limited_by_the_inventory_limit(): void
    {
        $this->configureFakeSyncDisks();
        $settings = new S3SyncSetting([
            'source_disk' => 'local-source',
            'driver' => 's3',
            'key' => 'fake-key',
            'secret' => 'fake-secret',
            'region' => 'test-region',
            'bucket' => 'test-bucket',
            'root' => 'backup',
        ]);
        Storage::disk('local-source')->put('one.txt', 'one');
        Storage::disk('local-source')->put('two.txt', 'two');
        Storage::disk('s3')->put('backup/one.txt', 'one');
        Storage::disk('s3')->put('backup/remote-only.txt', 'remote');
        Storage::disk('s3')->put('outside/ignored.txt', 'outside');

        self::assertSame(['local' => 2, 'bucket' => 2], app(SyncManager::class)->globalFileCounts($settings));
    }

    public function test_global_file_count_job_caches_results_and_releases_its_refresh_lock(): void
    {
        $this->configureFakeSyncDisks();
        $settings = new S3SyncSetting([
            'source_disk' => 'local-source',
            'driver' => 's3',
            'key' => 'fake-key',
            'secret' => 'fake-secret',
            'region' => 'test-region',
            'bucket' => 'test-bucket',
            'root' => 'backup',
        ]);
        $settings->save();
        Storage::disk('local-source')->put('one.txt', 'one');
        Storage::disk('s3')->put('backup/one.txt', 'one');
        cache()->put('s3-sync.global-counts.refreshing.local-source', true);

        app(RefreshGlobalFileCountsJob::class, ['disk' => 'local-source'])
            ->handle(app(SyncManager::class), app(\Illuminate\Contracts\Cache\Repository::class));

        $counts = cache()->get('s3-sync.global-counts.local-source');
        self::assertSame(1, $counts['local']);
        self::assertSame(1, $counts['bucket']);
        self::assertArrayHasKey('generated_at', $counts);
        self::assertFalse(cache()->has('s3-sync.global-counts.refreshing.local-source'));
    }

    public function test_bulk_chunk_skips_files_with_matching_local_fingerprint(): void
    {
        $this->configureFakeSyncDisks();
        $settings = new S3SyncSetting([
            'source_disk' => 'local-source',
            'driver' => 's3',
            'key' => 'fake-key',
            'secret' => 'fake-secret',
            'region' => 'test-region',
            'bucket' => 'test-bucket',
            'root' => '',
        ]);
        $settings->save();
        Storage::disk('local-source')->put('media/already-synced.txt', 'same-content');
        $manager = app(SyncManager::class);
        self::assertSame(1, $manager->upload($settings, ['media/already-synced.txt'])['uploaded']);

        $result = $manager->syncBulkChunk($settings, ['media/already-synced.txt']);

        self::assertSame(['uploaded' => 0, 'unchanged' => 1, 'failed' => 0], $result);
        self::assertSame('same-content', Storage::disk('s3')->get('media/already-synced.txt'));
    }

    public function test_bulk_chunk_backfills_legacy_manifest_without_uploading_matching_local_file(): void
    {
        $this->configureFakeSyncDisks();
        $settings = new S3SyncSetting([
            'source_disk' => 'local-source',
            'driver' => 's3',
            'key' => 'fake-key',
            'secret' => 'fake-secret',
            'region' => 'test-region',
            'bucket' => 'test-bucket',
            'root' => '',
        ]);
        $settings->save();
        Storage::disk('local-source')->put('media/legacy.txt', 'baseline-content');
        Storage::disk('s3')->put('media/legacy.txt', 'baseline-content');
        $manifest = S3SyncFile::query()->create([
            'source_disk' => 'local-source',
            'path' => 'media/legacy.txt',
            'last_synced_hash' => hash('sha256', 'baseline-content'),
            'last_synced_at' => now(),
        ]);

        $result = app(SyncManager::class)->syncBulkChunk($settings, ['media/legacy.txt']);

        self::assertSame(['uploaded' => 0, 'unchanged' => 1, 'failed' => 0], $result);
        self::assertNotNull($manifest->fresh()->local_size);
        self::assertNotNull($manifest->fresh()->local_last_modified);
        self::assertSame('baseline-content', Storage::disk('s3')->get('media/legacy.txt'));
    }

    public function test_bulk_chunk_reuploads_synced_manifest_file_when_remote_object_is_missing(): void
    {
        $this->configureFakeSyncDisks();
        $settings = new S3SyncSetting([
            'source_disk' => 'local-source',
            'driver' => 's3',
            'key' => 'fake-key',
            'secret' => 'fake-secret',
            'region' => 'test-region',
            'bucket' => 'test-bucket',
            'root' => '',
        ]);
        $settings->save();
        Storage::disk('local-source')->put('media/missing-remote.txt', 'should-exist-remotely');
        S3SyncFile::query()->create([
            'source_disk' => 'local-source',
            'path' => 'media/missing-remote.txt',
            'last_synced_hash' => hash('sha256', 'should-exist-remotely'),
            'last_synced_at' => now(),
            'local_size' => strlen('should-exist-remotely'),
            'local_last_modified' => Storage::disk('local-source')->lastModified('media/missing-remote.txt'),
        ]);

        $result = app(SyncManager::class)->syncBulkChunk($settings, ['media/missing-remote.txt']);

        self::assertSame(['uploaded' => 1, 'unchanged' => 0, 'failed' => 0], $result);
        self::assertSame('should-exist-remotely', Storage::disk('s3')->get('media/missing-remote.txt'));
    }

    public function test_bulk_sync_uploads_local_only_files_and_does_not_remove_bucket_only_objects(): void
    {
        $this->configureFakeSyncDisks();

        $settings = new S3SyncSetting([
            'source_disk' => 'local-source',
            'driver' => 's3',
            'key' => 'fake-key',
            'secret' => 'fake-secret',
            'region' => 'test-region',
            'bucket' => 'test-bucket',
            'root' => '',
        ]);
        $settings->save();
        Storage::disk('local-source')->put('media/local.txt', 'local');
        Storage::disk('local-source')->put('media/already-synced.txt', 'new-local-content');
        Storage::disk('s3')->put('media/already-synced.txt', 'old-remote-content');
        Storage::disk('s3')->put('media/remote-only.txt', 'keep-me');
        cache()->put('s3-sync.global-counts.local-source', [
            'local' => 275,
            'bucket' => 67,
            'generated_at' => now()->subHour()->timestamp,
        ]);
        S3SyncFile::query()->create([
            'source_disk' => 'local-source',
            'path' => 'media/already-synced.txt',
            'last_synced_hash' => hash('sha256', 'old-remote-content'),
            'last_synced_at' => now(),
        ]);

        $operationId = 'c0a80101-0000-4000-8000-000000000001';
        app(SyncUnsyncedFilesJob::class, ['disk' => 'local-source', 'operationId' => $operationId])
            ->handle(app(SyncManager::class), app(\Illuminate\Contracts\Cache\Repository::class));

        self::assertSame('local', Storage::disk('s3')->get('media/local.txt'));
        self::assertSame('new-local-content', Storage::disk('s3')->get('media/already-synced.txt'));
        self::assertSame('keep-me', Storage::disk('s3')->get('media/remote-only.txt'));
        self::assertSame('completed', cache()->get('s3-sync.bulk.' . $operationId)['status']);
        self::assertSame(2, cache()->get('s3-sync.bulk.' . $operationId)['processed']);
        self::assertSame(2, cache()->get('s3-sync.bulk.' . $operationId)['uploaded']);
        self::assertSame(2, cache()->get('s3-sync.bulk.' . $operationId)['discovered']);
        self::assertSame(2, cache()->get('s3-sync.bulk.' . $operationId)['total']);
    }

    private function configureFakeSyncDisks(): void
    {
        Queue::fake();
        Storage::fake('local-source');
        Storage::fake('remote-target');
        $localRoot = storage_path('framework/testing/disks/local-source');
        config([
            's3-sync.tracked_disk' => 'local-source',
            's3-sync.local_disk' => 'local-source',
            'filesystems.disks.local-source' => [
                'driver' => 's3-sync-local',
                'local_disk' => 'local-source',
                'sync_disk' => 'local-source',
                'wrapped_local_config' => ['driver' => 'local', 'root' => $localRoot],
            ],
            'filesystems.disks.s3' => ['driver' => 's3', 'region' => 'test-region'],
        ]);
        Storage::forgetDisk('local-source');
        Storage::extend('s3', static fn ($app) => $app['filesystem']->disk('remote-target'));
    }
}
