<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Jobs;

use H2bit\S3Sync\Database\S3SyncSetting;
use H2bit\S3Sync\Services\SyncManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\LockProvider;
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

    public int $tries = 3;

    public int $timeout = 3600;

    public array $backoff = [60, 300];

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

        $store = $cache->getStore();
        if (!$store instanceof LockProvider) {
            $this->store($cache, ['status' => 'failed', 'message' => 'Il driver cache configurato non supporta i lock necessari al sync completo.']);
            return;
        }

        $lock = $store->lock('s3-sync.bulk.lock.' . $this->disk, 3600);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            $this->store($cache, ['status' => 'failed', 'message' => 'È già in corso una sincronizzazione completa per questo disco.']);
            return;
        }

        try {
            $globalCounts = $cache->get('s3-sync.global-counts.' . $this->disk);
            $expectedTotal = is_array($globalCounts)
                && isset($globalCounts['local'], $globalCounts['generated_at'])
                && (int) $globalCounts['generated_at'] >= now()->subMinutes(15)->timestamp
                ? (int) $globalCounts['local']
                : null;
            $state = [
                'status' => 'running',
                'total' => $expectedTotal,
                'discovered' => 0,
                'processed' => 0,
                'uploaded' => 0,
                'unchanged' => 0,
                'failed' => 0,
                'errors' => [],
            ];
            $this->store($cache, $state);
            $chunk = [];
            foreach ($sync->localDisk($settings)->getDriver()->listContents('', true) as $entry) {
                if (!$entry->isFile()) {
                    continue;
                }
                $chunk[] = $entry->path();
                $state['discovered']++;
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

            $state['total'] = $state['discovered'];
            $state['status'] = 'completed';
            $this->store($cache, $state);
        } finally {
            $lock->release();
        }
    }

    private function processChunk(SyncManager $sync, S3SyncSetting $settings, array $paths, array $state): array
    {
        try {
            $result = $sync->syncBulkChunk($settings, $paths);
        } catch (Throwable) {
            $state['failed'] += count($paths);
            $state['processed'] += count($paths);
            return $state;
        }

        $state['uploaded'] += $result['uploaded'];
        $state['unchanged'] += $result['unchanged'];
        $state['failed'] += $result['failed'];
        $state['processed'] += count($paths);
        $state['errors'] = array_merge($state['errors'] ?? [], $result['errors'] ?? []);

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