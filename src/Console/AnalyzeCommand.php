<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Console;

use H2bit\S3Sync\Database\S3SyncSetting;
use H2bit\S3Sync\Services\SyncManager;
use Illuminate\Console\Command;

class AnalyzeCommand extends Command
{
    protected $signature = 's3-sync:analyze {path? : Relative file path} {--all : Analyze the bounded local/remote inventory} {--limit=5000 : Maximum inventory entries to compare}';

    protected $description = 'Compare local and bucket files using SHA-256 without modifying either side';

    public function handle(SyncManager $sync): int
    {
        $settings = S3SyncSetting::query()->first();
        if (!$settings) {
            $this->error('Configure and save S3 Sync settings first.');
            return self::FAILURE;
        }

        if ($this->option('all')) {
            $results = $sync->analyzeInventory($settings, max(1, (int) $this->option('limit')));
        } elseif ($this->argument('path')) {
            $results = $sync->analyze($settings, [(string) $this->argument('path')]);
        } else {
            $this->error('Provide a relative path or use --all.');
            return self::FAILURE;
        }

        $this->table(['Path', 'Status', 'Local bytes', 'Bucket bytes'], array_map(
            static fn (array $file): array => [$file['path'], $file['status'], $file['local_size'] ?? '-', $file['remote_size'] ?? '-'],
            $results
        ));

        return self::SUCCESS;
    }
}
