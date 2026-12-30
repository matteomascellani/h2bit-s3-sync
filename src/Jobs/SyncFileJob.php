<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Jobs;

use H2bit\S3Sync\Database\S3SyncSetting;
use H2bit\S3Sync\Services\SyncManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

class SyncFileJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public array $backoff = [10, 30, 60, 120];

    public function __construct(
        public readonly string $disk,
        public readonly string $path,
        public readonly string $operation
    ) {
    }

    public function handle(SyncManager $sync): void
    {
        $settings = S3SyncSetting::query()->where('source_disk', $this->disk)->first();
        if (!$settings) {
            throw new RuntimeException('S3 Sync settings are not configured for the tracked disk.');
        }

        if ($this->operation === 'upload') {
            $result = $sync->upload($settings, [$this->path], true);
            if ($result['failed'] > 0) {
                throw new RuntimeException('S3 Sync could not upload a local file.');
            }
            return;
        }

        if ($this->operation === 'delete') {
            if (!$sync->deleteRemoteAfterAuthorizedLocalDelete($settings, $this->path)) {
                throw new RuntimeException('S3 Sync could not delete the authorized remote copy.');
            }
            return;
        }

        throw new RuntimeException('Unsupported S3 Sync file operation.');
    }
}