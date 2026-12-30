<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Jobs;

use H2bit\S3Sync\Database\S3SyncSetting;
use H2bit\S3Sync\Services\SyncManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

class SyncUnsyncedFilesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(
        public readonly string $disk,
        public readonly string $operationId
    ) {
    }

    public function handle(SyncManager $sync, CacheRepository $cache): void
    {
        $settings = S3SyncSetting::query()->where('source_disk', $this->disk)->first();
        if (!$settings) {
            throw new RuntimeException('S3 Sync settings are not configured for the tracked disk.');
        }

        $lock = $cache->lock('s3-sync.bulk.lock.' . $this->disk, 3600);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            $this->store($cache, ['status' => 'failed', 'message' => 'È già in corso una sincronizzazione completa per questo disco.']);
            return;
        }

        try {
            $state = ['status' => 'running', 'total' => 0, 'processed' => 0, 'uploaded' => 0, 'unchanged' => 0, 'failed' => 0];
            $this->store($cache, $state);
            $chunk = [];
            foreach ($sync->localDisk($settings)->getDriver()->listContents('', true) as $entry) {
                if (!$entry->isFile()) {
                    continue;
                }
                $chunk[] = $entry->path();
                $state['total']++;
                if (count($chunk) < 25) {
                    continue;
                }

                $state = $this->processChunk($sync, $settings, $chunk, $state);
                $chunk = [];
                $this->store($cache, $state);
            }
            if ($chunk !== []) {
                $state = $this->processChunk($sync, $settings, $chunk, $state);
                $this->store($cache, $state);
            }

            $state['status'] = 'completed';
            $this->store($cache, $state);
        } finally {
            $lock->release();
        }
    }

    private function processChunk(SyncManager $sync, S3SyncSetting $settings, array $paths, array $state): array
    {
        try {
            $analysis = $sync->analyze($settings, $paths);
        } catch (Throwable) {
            $state['failed'] += count($paths);
            $state['processed'] += count($paths);
            return $state;
        }
        $needsUpload = [];

        foreach ($analysis as $item) {
            if ($item['status'] === 'synced') {
                $state['unchanged']++;
                $state['processed']++;
                continue;
            }
            if (in_array($item['status'], ['local_only', 'local_changed', 'remote_changed', 'different'], true)) {
                $needsUpload[] = $item['path'];
                continue;
            }
            $state['failed']++;
            $state['processed']++;
        }

        if ($needsUpload !== []) {
            $result = $sync->upload($settings, $needsUpload, true);
            $state['uploaded'] += $result['uploaded'];
            $state['unchanged'] += $result['unchanged'];
            $state['failed'] += $result['failed'];
            $state['processed'] += count($needsUpload);
        }

        return $state;
    }

    public function failed(Throwable $exception): void
    {
        app(CacheRepository::class)->put('s3-sync.bulk.' . $this->operationId, [
            'status' => 'failed',
            'message' => 'Sync non completato; controlla la coda e riprova.',
        ], now()->addDay());
    }

    private function store(CacheRepository $cache, array $state): void
    {
        $cache->put('s3-sync.bulk.' . $this->operationId, $state, now()->addDay());
    }
}