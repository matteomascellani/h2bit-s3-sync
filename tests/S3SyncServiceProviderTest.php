<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Tests;

use H2bit\S3Sync\S3SyncServiceProvider;
use Orchestra\Testbench\TestCase;
use Illuminate\Support\Facades\Storage;
use H2bit\S3Sync\Database\S3SyncSetting;
use H2bit\S3Sync\Services\SyncManager;
use H2bit\S3Sync\Jobs\SyncUnsyncedFilesJob;

class S3SyncServiceProviderTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [S3SyncServiceProvider::class];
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
        Storage::fake('local-source');
        config([
            'filesystems.disks.local-source' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/local-source')],
            'filesystems.disks.remote-target' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/remote-target')],
            'filesystems.disks.s3' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/remote-target')],
        ]);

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

    public function test_bulk_sync_uploads_local_only_files_and_does_not_remove_bucket_only_objects(): void
    {
        Storage::fake('local-source');
        config([
            'filesystems.disks.local-source' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/local-source')],
            'filesystems.disks.s3' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/remote-target')],
        ]);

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
        Storage::disk('s3')->put('media/remote-only.txt', 'keep-me');

        $operationId = 'c0a80101-0000-4000-8000-000000000001';
        app(SyncUnsyncedFilesJob::class, ['disk' => 'local-source', 'operationId' => $operationId])
            ->handle(app(SyncManager::class), app(\Illuminate\Contracts\Cache\Repository::class));

        self::assertSame('local', Storage::disk('s3')->get('media/local.txt'));
        self::assertSame('keep-me', Storage::disk('s3')->get('media/remote-only.txt'));
        self::assertSame('completed', cache()->get('s3-sync.bulk.' . $operationId)['status']);
    }
}
