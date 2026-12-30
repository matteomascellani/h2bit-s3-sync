<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Tests;

use H2bit\S3Sync\S3SyncServiceProvider;
use Orchestra\Testbench\TestCase;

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
        self::assertFalse(config('s3-sync.dashboard.enabled'));
    }
}
