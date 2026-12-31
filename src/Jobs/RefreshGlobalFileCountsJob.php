<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Jobs;

use H2bit\S3Sync\Database\S3SyncSetting;
use H2bit\S3Sync\Services\SyncManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

class RefreshGlobalFileCountsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 3600;

    public array $backoff = [60, 300];

    public function __construct(public readonly string $disk)
    {
    }

    public function handle(SyncManager $sync, CacheRepository $cache): void
    {
        $lockKey = $this->lockKey();

        $settings = S3SyncSetting::query()->where('source_disk', $this->disk)->first();
        if (!$settings) {
            throw new RuntimeException('S3 Sync settings are not configured for the tracked disk.');
        }

        $counts = method_exists($sync, 'globalFileCounts')
            ? $sync->globalFileCounts($settings)
            : $this->countFilesUsingDisks($sync, $settings);
        $cache->put($this->countsKey(), [...$counts, 'generated_at' => now()->timestamp], now()->addDay());
        $cache->forget($lockKey);
    }

    public function failed(Throwable $exception): void
    {
        app(CacheRepository::class)->forget($this->lockKey());
    }

    private function countsKey(): string
    {
        return 's3-sync.global-counts.' . $this->disk;
    }

    private function lockKey(): string
    {
        return 's3-sync.global-counts.refreshing.' . $this->disk;
    }

    /** @return array{local: int, bucket: int} */
    private function countFilesUsingDisks(SyncManager $sync, S3SyncSetting $settings): array
    {
        $localCount = 0;
        foreach ($sync->localDisk($settings)->getDriver()->listContents('', true) as $entry) {
            if ($entry->isFile()) {
                $localCount++;
            }
        }

        $bucketCount = 0;
        $prefix = trim((string) $settings->root, '/');
        foreach ($sync->destinationDisk($settings)->getDriver()->listContents($prefix, true) as $entry) {
            if (!$entry->isFile()) {
                continue;
            }

            $path = $entry->path();
            if ($prefix !== '' && !str_starts_with($path, $prefix . '/')) {
                continue;
            }

            $relativePath = $prefix === '' ? $path : ltrim(substr($path, strlen($prefix)), '/');
            if ($relativePath !== '' && !in_array('..', explode('/', $relativePath), true)) {
                $bucketCount++;
            }
        }

        return ['local' => $localCount, 'bucket' => $bucketCount];
    }
}
